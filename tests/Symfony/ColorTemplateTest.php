<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\ColorTemplate;

use Kadupul\Graphing\Application\Port\ColorTemplateAccess;
use Kadupul\Graphing\Application\Query\ColorTemplateAccessDenied;
use Kadupul\Graphing\Domain\ColorTemplateFilters;
use Kadupul\Graphing\Domain\ColorTemplateItem;
use Kadupul\Graphing\Infrastructure\Legacy\LegacyColorTemplateAccess;
use Kadupul\Graphing\Infrastructure\Legacy\LegacyColorTemplateStore;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;

beforeEach(function (): void {
    $this->db = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    $this->db->exec("CREATE TABLE color_templates (color_template_id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL DEFAULT '');
            CREATE TABLE color_template_items (color_template_item_id INTEGER PRIMARY KEY AUTOINCREMENT, color_template_id INT NOT NULL DEFAULT 0, color_id INT NOT NULL DEFAULT 0, sequence INT NOT NULL DEFAULT 0);
            CREATE TABLE colors (id INTEGER PRIMARY KEY, name TEXT, hex TEXT);
            CREATE TABLE aggregate_graphs_graph_item (aggregate_graph_id INT, graph_templates_item_id INT, color_template INT);
            CREATE TABLE aggregate_graph_templates_item (aggregate_template_id INT, graph_templates_item_id INT, color_template INT);
            CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT);
            INSERT INTO colors VALUES (1, 'Red', 'FF0000'), (2, '', '00FF00'), (3, 'Blue', '0000FF')");
    $database = new class ($this->db) implements DatabaseConnection {
        public function __construct(private \PDO $db) {}

        public function get(): \PDO
        {
            return $this->db;
        }
    };
    $this->store = new LegacyColorTemplateStore($database, $this->createMock(ColorTemplateAccess::class), $this->createMock(AuditTrail::class), $this->createMock(LegacyConfiguration::class));
});

test('names are stored raw and edits require the current revision', function (): void {
    $id = $this->store->save(1, null, '<b>Exact & "raw"</b>', null);
    $template = $this->store->find($id);
    expect($template->name)->toBe('<b>Exact & "raw"</b>');

    $this->store->save(1, $id, 'Fresh', $template->revision);
    foreach ([$template->revision, null] as $stale) {
        expect(fn() => $this->store->save(1, $id, 'Stale', $stale))->toThrow(function (\InvalidArgumentException $error): void {
            expect($error->getMessage())->toContain('changed since');
        }, message: 'A stale color template edit was accepted.');
    }
    expect($this->store->find($id)->name)->toBe('Fresh');
});

test('names and searches count characters not bytes', function (): void {
    expect($this->store->save(1, null, str_repeat('é', 255), null))->toBeGreaterThan(0);
    foreach (['', str_repeat('é', 256), "bad\0", "\xff"] as $name) {
        try {
            $this->store->save(1, null, $name, null);
            $this->fail('An invalid color template name was accepted.');
        } catch (\InvalidArgumentException) {
            expect((int) $this->db->query('SELECT COUNT(*) FROM color_templates')->fetchColumn())->toBe(1);
        }
    }
    expect(ColorTemplateFilters::fromQuery(['filter' => str_repeat('界', 200)], 25)->filter)->toBe(str_repeat('界', 200));
    $this->expectException(\InvalidArgumentException::class);
    ColorTemplateFilters::fromQuery(['filter' => str_repeat('界', 201)], 25);
});

test('items keep their sequence and refuse stale forms', function (): void {
    $id = $this->store->save(1, null, 'Template', null);
    $first = $this->store->saveItem(1, $id, null, 1, null);
    $second = $this->store->saveItem(1, $id, null, 2, null);
    $third = $this->store->saveItem(1, $id, null, 3, null);
    $items = $this->store->items($id);
    expect(array_map(static fn(ColorTemplateItem $item): array => [$item->id, $item->sequence, $item->hex], $items))->toBe([[$first, 1, 'FF0000'], [$second, 2, '00FF00'], [$third, 3, '0000FF']]);

    $this->store->saveItem(1, $id, $second, 3, $items[1]->revision);
    try {
        $this->store->saveItem(1, $id, $second, 1, $items[1]->revision);
        $this->fail('A stale color item edit was accepted.');
    } catch (\InvalidArgumentException $error) {
        expect($error->getMessage())->toContain('changed since');
    }
    try {
        $this->store->saveItem(1, $id, null, 99, null);
        $this->fail('A missing palette color was accepted.');
    } catch (\InvalidArgumentException $error) {
        expect($error->getMessage())->toBe('Select a valid color.');
    }

    $revision = ColorTemplateItem::orderRevision($this->store->items($id));
    $this->store->reorder(1, $id, [$third, $first, $second], $revision);
    expect(array_map(static fn(ColorTemplateItem $item): int => $item->id, $this->store->items($id)))->toBe([$third, $first, $second]);
    foreach ([[$third, $first, $second], [$third, $first]] as $order) {
        expect(fn() => $this->store->reorder(1, $id, $order, $revision))->toThrow(function (\InvalidArgumentException $error): void {
            expect($error->getMessage())->toContain('order changed');
        }, message: 'A stale or partial color item order was accepted.');
    }

    $current = $this->store->items($id)[0];
    $this->store->removeItem(1, $id, $current->id, $current->revision);
    expect(array_map(static fn(ColorTemplateItem $item): int => $item->id, $this->store->items($id)))->toBe([$first, $second]);
    $this->expectException(\InvalidArgumentException::class);
    $this->store->removeItem(1, $id, $current->id, $current->revision);
});

test('a referenced template keeps its last color', function (): void {
    foreach (['aggregate_graphs_graph_item', 'aggregate_graph_templates_item'] as $table) {
        $id = $this->store->save(1, null, 'Used by ' . $table, null);
        $this->store->saveItem(1, $id, null, 1, null);
        $this->store->saveItem(1, $id, null, 2, null);
        $this->db->exec("INSERT INTO $table VALUES (7, 1, $id)");
        $first = $this->store->items($id)[0];
        $this->store->removeItem(1, $id, $first->id, $first->revision);
        $last = $this->store->items($id)[0];
        expect(fn() => $this->store->removeItem(1, $id, $last->id, $last->revision))->toThrow(function (\InvalidArgumentException $error): void {
            expect($error->getMessage())->toBe(LegacyColorTemplateStore::LAST_COLOR);
        }, message: 'The last color of a referenced template was removed.');
        expect($this->store->items($id))->toHaveCount(1);
    }
    $free = $this->store->save(1, null, 'Unused', null);
    $this->store->saveItem(1, $free, null, 1, null);
    $item = $this->store->items($free)[0];
    $this->store->removeItem(1, $free, $item->id, $item->revision);
    expect($this->store->items($free))->toBe([]);
});

test('deletion refuses aggregate graph and template references', function (): void {
    $free = $this->store->save(1, null, 'Free', null);
    $graph = $this->store->save(1, null, 'Graph', null);
    $template = $this->store->save(1, null, 'Template', null);
    $this->store->saveItem(1, $free, null, 1, null);
    $this->db->exec("INSERT INTO aggregate_graphs_graph_item VALUES (7, 1, $graph); INSERT INTO aggregate_graph_templates_item VALUES (8, 1, $template)");
    expect($this->store->find($free)->isDeletable())->toBeTrue();
    foreach ([$graph, $template] as $used) {
        expect($this->store->find($used)->isDeletable())->toBeFalse();
        try {
            $this->store->delete(1, [$free, $used], $this->store->selectionRevisions([$free, $used]));
            $this->fail('A referenced color template was deleted.');
        } catch (\InvalidArgumentException $error) {
            expect($error->getMessage())->toContain('aggregate graph or aggregate template');
        }
    }
    expect((int) $this->db->query('SELECT COUNT(*) FROM color_templates')->fetchColumn())->toBe(3);

    $revisions = $this->store->selectionRevisions([$free]);
    $this->db->exec("UPDATE color_template_items SET color_id = 2 WHERE color_template_id = $free");
    expect(fn() => $this->store->delete(1, [$free], $revisions))->toThrow(function (\InvalidArgumentException $error): void {
        expect($error->getMessage())->toBe(LegacyColorTemplateStore::CHANGED);
    }, message: 'A color template changed after confirmation was deleted.');
    $this->store->delete(1, [$free], $this->store->selectionRevisions([$free]));
    expect($this->store->find($free))->toBeNull()
        ->and((int) $this->db->query("SELECT COUNT(*) FROM color_template_items WHERE color_template_id = $free")->fetchColumn())->toBe(0);
});

test('duplication copies items and applies the title format', function (): void {
    $id = $this->store->save(1, null, 'Reds', null);
    $this->store->saveItem(1, $id, null, 3, null);
    $this->store->saveItem(1, $id, null, 1, null);
    $revisions = $this->store->selectionRevisions([$id]);
    $this->store->duplicate(1, [$id], '<template_title> (1)', $revisions);
    $copy = (int) $this->db->query("SELECT color_template_id FROM color_templates WHERE name = 'Reds (1)'")->fetchColumn();
    expect($copy)->toBeGreaterThan($id)
        ->and(array_map(static fn(ColorTemplateItem $item): array => [$item->colorId, $item->sequence], $this->store->items($copy)))->toBe([[3, 1], [1, 2]]);

    $this->store->save(1, $id, 'Renamed', $this->store->find($id)->revision);
    expect(fn() => $this->store->duplicate(1, [$id], 'Copy of <template_title>', $revisions))->toThrow(function (\InvalidArgumentException $error): void {
        expect($error->getMessage())->toBe(LegacyColorTemplateStore::CHANGED);
    }, message: 'A renamed color template was duplicated under its confirmed name.');
    $this->expectException(\InvalidArgumentException::class);
    $this->store->duplicate(1, [$id], str_repeat('x', 256), $this->store->selectionRevisions([$id]));
});

test('list counts references and filters templates in use', function (): void {
    $used = $this->store->save(1, null, 'Alpha used', null);
    $this->store->save(1, null, 'Beta unused', null);
    $this->db->exec("INSERT INTO aggregate_graphs_graph_item VALUES (7, 1, $used), (7, 2, $used); INSERT INTO aggregate_graph_templates_item VALUES (8, 1, $used)");
    $page = $this->store->list(ColorTemplateFilters::fromQuery(['sort_column' => 'graphs', 'sort_direction' => 'DESC'], 25));
    expect(array_map(static fn($template): string => $template->name, $page->templates))->toBe(['Alpha used', 'Beta unused'])
        ->and([$page->templates[0]->graphs, $page->templates[0]->templates])->toBe([2, 1]);
    $page = $this->store->list(ColorTemplateFilters::fromQuery(['has_graphs' => 'true'], 25));
    expect($page->total)->toBe(1);
    $page = $this->store->list(ColorTemplateFilters::fromQuery(['filter' => 'Beta'], 25));
    expect(array_map(static fn($template): string => $template->name, $page->templates))->toBe(['Beta unused']);
});

test('access needs the templates realm and rechecks both realms for writes', function (): void {
    $this->db->exec("CREATE TABLE user_auth (id INT PRIMARY KEY, username TEXT, enabled TEXT, locked TEXT, must_change_password TEXT);
            CREATE TABLE user_auth_realm (user_id INT, realm_id INT);
            CREATE TABLE user_auth_group (id INT, enabled TEXT);
            CREATE TABLE user_auth_group_members (group_id INT, user_id INT);
            CREATE TABLE user_auth_group_realm (group_id INT, realm_id INT);
            INSERT INTO settings VALUES ('auth_method', '1'), ('guest_user', 'guest');
            INSERT INTO user_auth VALUES (9, 'operator', 'on', '', ''), (10, 'guest', 'on', '', '');
            INSERT INTO user_auth_realm VALUES (9, 8), (10, 8), (10, 5)");
    $console = $this->createMock(ConsoleAccess::class);
    $actor = new Actor(9, 'operator');
    $console->method('consoleActor')->willReturnCallback(static function () use (&$actor): Actor {
        return $actor;
    });
    $database = $this->createMock(DatabaseConnection::class);
    $database->method('get')->willReturn($this->db);
    $access = new LegacyColorTemplateAccess($console, $database);
    $denied = static function (callable $check): bool {
        try {
            $check();
        } catch (ColorTemplateAccessDenied) {
            return true;
        }
        return false;
    };
    expect($denied(static fn() => $access->authorize()))->toBeTrue();
    $this->db->exec('INSERT INTO user_auth_group VALUES (3, \'on\'); INSERT INTO user_auth_group_members VALUES (3, 9); INSERT INTO user_auth_group_realm VALUES (3, 5)');
    expect($access->authorize()->id)->toBe(9);

    $this->db->beginTransaction();
    $access->assertCurrent(9);
    expect($denied(static fn() => $access->assertCurrent(10)))->toBeTrue();
    $this->db->exec('DELETE FROM user_auth_realm WHERE user_id = 9 AND realm_id = 8');
    expect($denied(fn() => LegacyColorTemplateAccess::assertGranted($this->db, 9)))->toBeTrue();
    $this->db->rollBack();

    $actor = new Actor(10, 'guest');
    expect($denied(static fn() => $access->authorize()))->toBeTrue();
    $this->expectException(\LogicException::class);
    LegacyColorTemplateAccess::assertGranted($this->db, 9);
});

dataset('malformed selections', function (): array {
    return [
        'an order with a text id' => ['reorder', ['1', 2], 'Invalid color item order.'],
        'an order with an id below one' => ['reorder', [0, 2], 'Invalid color item order.'],
        'an order naming an item twice' => ['reorder', [1, 1], 'Invalid color item order.'],
        'a deletion with a text id' => ['delete', ['1'], 'Invalid color template selection.'],
    ];
});

test('a malformed selection is refused and nothing changes', function (string $operation, array $ids, string $message): void {
    $id = $this->store->save(1, null, 'Kept', null);
    $this->store->saveItem(1, $id, null, 1, null);
    $this->store->saveItem(1, $id, null, 2, null);
    $stored = fn(): array => [
        $this->db->query('SELECT * FROM color_templates')->fetchAll(\PDO::FETCH_ASSOC),
        $this->db->query('SELECT * FROM color_template_items ORDER BY color_template_item_id')->fetchAll(\PDO::FETCH_ASSOC),
    ];
    $before = $stored();
    expect(fn() => $operation === 'reorder'
            ? $this->store->reorder(1, $id, $ids, $this->store->find($id)->revision)
            : $this->store->delete(1, $ids, []))->toThrow(function (\InvalidArgumentException $error) use (&$message): void {
                expect($error->getMessage())->toBe($message);
            }, message: 'A malformed selection was accepted.');
    expect($stored())->toBe($before);
})->with('malformed selections');
