<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\GprintPreset;

use Kadupul\Graphing\Application\Port\GprintPresetAccess;
use Kadupul\Graphing\Application\Port\GprintPresetStore;
use Kadupul\Graphing\Application\Query\GprintPresetAccessDenied;
use Kadupul\Graphing\Domain\GprintPresetFilters;
use Kadupul\Graphing\Infrastructure\Legacy\LegacyGprintPresetAccess;
use Kadupul\Graphing\Infrastructure\Legacy\LegacyGprintPresetPreferences;
use Kadupul\Graphing\Infrastructure\Legacy\LegacyGprintPresetStore;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;

beforeEach(function (): void {
    $this->db = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    $this->db->exec('CREATE TABLE graph_templates_gprint (id INTEGER PRIMARY KEY AUTOINCREMENT, hash TEXT NOT NULL DEFAULT \'\', name TEXT NOT NULL, gprint_text TEXT);
            CREATE TABLE graph_templates_item (id INTEGER PRIMARY KEY, gprint_id INT, graph_template_id INT, local_graph_id INT);
            CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT);
            CREATE TABLE settings_user (user_id INT, name TEXT, value TEXT, PRIMARY KEY (user_id, name));
            CREATE TABLE user_auth (id INT PRIMARY KEY, username TEXT, enabled TEXT, locked TEXT, must_change_password TEXT);
            CREATE TABLE user_auth_realm (user_id INT, realm_id INT)');
    $this->store = new LegacyGprintPresetStore(connection(), $this->createMock(GprintPresetAccess::class), $this->createMock(AuditTrail::class), $this->createMock(LegacyConfiguration::class));
});

test('create stores raw text with a legacy hash and edit requires the current revision', function (): void {
    $id = $this->store->save(1, null, '<b>Exact & "raw"</b>', '%8.2lf %s', null);
    $preset = $this->store->find($id);
    expect($preset->name)->toBe('<b>Exact & "raw"</b>')
        ->and($preset->gprintText)->toBe('%8.2lf %s')
        ->and((string) $this->db->query('SELECT hash FROM graph_templates_gprint')->fetchColumn())->toMatch('/\A[a-f0-9]{32}\z/');

    $this->store->save(1, $id, 'Fresh', '%6.0lf', $preset->revision);
    foreach ([$preset->revision, null] as $stale) {
        expect(fn() => $this->store->save(1, $id, 'Stale', '%1.0lf', $stale))->toThrow(function (\InvalidArgumentException $error): void {
            expect($error->getMessage())->toContain('changed since');
        }, message: 'A stale GPRINT edit was accepted.');
    }
    expect($this->store->find($id)->name)->toBe('Fresh')
        ->and((int) $this->db->query('SELECT COUNT(*) FROM graph_templates_gprint')->fetchColumn())->toBe(1);
});

test('validation matches the legacy field limits', function (): void {
    foreach ([['', '%s'], ['name', ''], [str_repeat('n', 51), '%s'], ['name', str_repeat('x', 51)], ["bad\0", '%s'], ["\xff", '%s']] as [$name, $text]) {
        try {
            $this->store->save(1, null, $name, $text, null);
            $this->fail('Invalid GPRINT input was accepted.');
        } catch (\InvalidArgumentException) {
            expect((int) $this->db->query('SELECT COUNT(*) FROM graph_templates_gprint')->fetchColumn())->toBe(0);
        }
    }
    expect($this->store->save(1, null, str_repeat('é', 50), str_repeat('x', 50), null))->toBeGreaterThan(0);
});

test('in use or changed presets protect the whole delete selection', function (): void {
    $free = $this->store->save(1, null, 'Free', '%s', null);
    $graph = $this->store->save(1, null, 'Graph', '%s', null);
    $template = $this->store->save(1, null, 'Template', '%s', null);
    $this->db->exec("INSERT INTO graph_templates_item VALUES (1, $graph, 3, 7), (2, $template, 3, 0)");
    expect($this->store->find($free)->isDeletable())->toBeTrue()
        ->and($this->store->find($graph)->isDeletable())->toBeFalse()
        ->and($this->store->find($template)->isDeletable())->toBeFalse();
    foreach ([$graph, $template] as $used) {
        try {
            $this->store->delete(1, [$free, $used], revisions([$free, $used]));
            $this->fail('An in-use GPRINT preset was deleted.');
        } catch (\InvalidArgumentException $error) {
            expect($error->getMessage())->toBe('GPRINT Presets in use by a graph or graph template cannot be deleted.');
        }
    }
    $revisions = revisions([$free]);
    $this->store->save(1, $free, 'Renamed', '%s', $revisions[$free]);
    expect(fn() => $this->store->delete(1, [$free], $revisions))->toThrow(function (\InvalidArgumentException $error): void {
        expect($error->getMessage())->toContain('changed since');
    }, message: 'A changed GPRINT preset was deleted.');
    expect((int) $this->db->query('SELECT COUNT(*) FROM graph_templates_gprint')->fetchColumn())->toBe(3);

    $this->store->delete(1, [$free], revisions([$free]));
    expect($this->store->find($free))->toBeNull();
});

test('delete rejects missing oversized and malformed selections before writing', function (): void {
    $id = $this->store->save(1, null, 'Kept', '%s', null);
    foreach ([[], range(1, GprintPresetStore::MAX_DELETE_SELECTION + 1), [0], ['1'], [$id, $id + 1]] as $ids) {
        try {
            $this->store->delete(1, $ids, revisions([$id]));
            $this->fail('An invalid GPRINT selection was accepted.');
        } catch (\InvalidArgumentException) {
            expect($this->store->find($id))->not->toBeNull();
        }
    }
});

test('writer does not touch a caller owned transaction', function (): void {
    $this->db->beginTransaction();
    $this->db->exec("INSERT INTO graph_templates_gprint (name, gprint_text) VALUES ('caller', '%s')");
    try {
        $this->store->save(1, null, 'nested', '%s', null);
        $this->fail('A nested GPRINT write was accepted.');
    } catch (\RuntimeException $error) {
        expect($error->getMessage())->toBe('GPRINT transaction unavailable.')
            ->and($this->db->inTransaction())->toBeTrue()
            ->and((int) $this->db->query('SELECT COUNT(*) FROM graph_templates_gprint')->fetchColumn())->toBe(1);
    } finally {
        $this->db->rollBack();
    }
});

test('list filters by name and counts graphs like the legacy page', function (): void {
    $graphs = $this->store->save(1, null, 'Graphs only', '%s', null);
    $templates = $this->store->save(1, null, 'Templates only', '%s', null);
    $this->store->save(1, null, 'Unused', 'Graphs', null);
    // Two items of the same graph count once, as the legacy GROUP BY did.
    $this->db->exec("INSERT INTO graph_templates_item VALUES (1, $graphs, 3, 7), (2, $graphs, 3, 7), (3, $graphs, 3, 8), (4, $templates, 3, 0), (5, $templates, 4, 0)");

    $page = $this->store->list(GprintPresetFilters::fromQuery(['filter' => 'Graphs'], 25));
    expect($page->total)->toBe(1)
        ->and([$page->presets[0]->graphs, $page->presets[0]->templates])->toBe([2, 0]);

    $page = $this->store->list(GprintPresetFilters::fromQuery(['has_graphs' => 'true'], 25));
    expect(array_map(static fn($preset): string => $preset->name, $page->presets))->toBe(['Graphs only']);

    $page = $this->store->list(GprintPresetFilters::fromQuery(['sort_column' => 'templates', 'sort_direction' => 'DESC', 'rows' => '1', 'page' => '1'], 25));
    expect($page->total)->toBe(3)
        ->and($page->presets[0]->name)->toBe('Templates only')
        ->and($page->presets[0]->templates)->toBe(2)
        ->and($page->hasNext())->toBeTrue();
});

test('filters reject unknown nested and out of range values', function (): void {
    foreach ([['named' => 'true'], ['filter' => ['x']], ['rows' => '0'], ['rows' => '5001'], ['sort_column' => 'nosort'], ['sort_direction' => 'sideways'], ['has_graphs' => 'yes'], ['page' => '-1']] as $query) {
        expect(fn() => GprintPresetFilters::fromQuery($query, 25))->toThrow(\InvalidArgumentException::class, message: 'Invalid GPRINT filters were accepted.');
    }
    expect(GprintPresetFilters::fromQuery(['rows' => '10'], 25, true)->query())->toBe(['filter' => '', 'rows' => '10', 'page' => 1, 'sort_column' => 'name', 'sort_direction' => 'ASC', 'has_graphs' => 'true']);
});

test('preferences round trip per user and refuse secondary collectors', function (): void {
    $access = $this->createMock(GprintPresetAccess::class);
    $access->method('authorize')->willReturn(new Actor(9, 'operator'));
    foreach ([1 => true, 2 => false] as $collector => $writes) {
        $configuration = $this->createMock(LegacyConfiguration::class);
        $configuration->method('values')->willReturn(['collector_id' => $collector]);
        $preferences = new LegacyGprintPresetPreferences($access, connection(), $configuration);
        try {
            $preferences->save(['filter' => 'cpu', 'rows' => '10', 'has_graphs' => 'true']);
            expect($writes)->toBeTrue();
        } catch (\RuntimeException $error) {
            expect($writes)->toBeFalse()
                ->and($error->getMessage())->toBe('Filter preferences require the primary collector.')
                ->and($this->db->inTransaction())->toBeFalse();
        }
    }
    expect($preferences->load())->toBe(['filter' => 'cpu', 'rows' => '10', 'has_graphs' => 'true']);
    $this->db->exec("UPDATE settings_user SET value = '{\"named\":\"true\"}'");
    expect($preferences->load())->toBeNull();
    $this->expectException(\InvalidArgumentException::class);
    $preferences->save(['named' => 'true']);
});

test('access requires the gprint realm and an usable account', function (): void {
    $this->db->exec("INSERT INTO user_auth VALUES (1, 'admin', 'on', '', ''), (2, 'console-only', 'on', '', ''), (3, 'disabled', '', '', ''), (4, 'guest', 'on', '', '');
            INSERT INTO settings VALUES ('guest_user', 'guest');
            INSERT INTO user_auth_realm VALUES (1, 8), (1, 5), (2, 8), (3, 8), (3, 5), (4, 8), (4, 5)");
    foreach ([2, 3, 4] as $id) {
        expect(fn() => access($id)->authorize())->toThrow(function (GprintPresetAccessDenied $error): void {
            expect($error->unauthenticated)->toBeFalse();
        }, message: 'User ' . $id . ' was admitted to GPRINT presets.');
    }
    $access = access(1);
    expect($access->authorize()->id)->toBe(1);
    $this->db->beginTransaction();
    try {
        $access->assertCurrent(1);
        // A grant revoked after the page loaded must stop the write.
        $this->db->exec('DELETE FROM user_auth_realm WHERE user_id = 1 AND realm_id = 5');
        $this->expectException(GprintPresetAccessDenied::class);
        $access->assertCurrent(1);
    } finally {
        $this->db->rollBack();
    }
});

function access(int $id): LegacyGprintPresetAccess
{
    $console = test()->createMock(ConsoleAccess::class);
    $console->method('consoleActor')->willReturn(new Actor($id, 'user' . $id));
    return new LegacyGprintPresetAccess($console, connection());
}

function connection(): DatabaseConnection
{
    $connection = test()->createMock(DatabaseConnection::class);
    $connection->method('get')->willReturn(test()->db);
    return $connection;
}

/** @param list<int> $ids @return array<int, string> */
function revisions(array $ids): array
{
    $revisions = [];
    foreach (test()->store->findMany($ids) as $preset) {
        $revisions[$preset->id] = $preset->revision;
    }
    return $revisions;
}
