<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\LegacyLinkStore;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Infrastructure\Persistence\InstallationRealmGrantManager;
use Kadupul\Navigation\Application\Port\LinkAccess;
use Kadupul\Navigation\Domain\ExternalLink;
use Kadupul\Navigation\Domain\LinkConflict;
use Kadupul\Navigation\Infrastructure\Legacy\LegacyLinkStore;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Contract\PlatformConfiguration;
use Kadupul\Tests\ExternalLinkFixture;

beforeEach(function (): void {
    $this->db = new \PDO('sqlite::memory:', options: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    $this->db->exec("CREATE TABLE user_auth(id INTEGER PRIMARY KEY, reset_perms INTEGER NOT NULL DEFAULT 0 CHECK(reset_perms BETWEEN 0 AND 4294967295)); INSERT INTO user_auth(id) VALUES(1);
            CREATE TABLE external_links (id INTEGER PRIMARY KEY AUTOINCREMENT, sortorder INTEGER, title TEXT, contentfile TEXT, style TEXT, extendedstyle TEXT, enabled TEXT, refresh INTEGER);
            CREATE TABLE user_auth_realm (user_id INTEGER, realm_id INTEGER, PRIMARY KEY(user_id,realm_id)); CREATE TABLE user_auth_group_realm (group_id INTEGER, realm_id INTEGER); CREATE TABLE user_auth_group_members (group_id INTEGER, user_id INTEGER);
            CREATE TABLE settings (name TEXT, value TEXT); INSERT INTO settings VALUES ('num_rows_table','25');");
    $database = new readonly class ($this->db) implements DatabaseConnection {
        public function __construct(private \PDO $db) {} public function get(): \PDO
        {
            return $this->db;
        }
    };
    $this->access = $this->createMock(LinkAccess::class);
    $this->access->method('authorize')->willReturn(new Actor(1, 'admin'));
    $configuration = $this->createMock(LegacyConfiguration::class);
    $configuration->method('values')->willReturn(['collector_id' => 1]);
    $this->store = new LegacyLinkStore($database, $this->access, $this->createMock(AuditTrail::class), $configuration, PlatformConfiguration::fromBootstrap(dirname(__DIR__, 2) . '/include', 1, '/', PHP_OS), new InstallationRealmGrantManager($database));
});

function create(string $title = 'A'): int
{
    $fields = ExternalLinkFixture::fields();
    $fields['title'] = $title;
    return test()->store->save(1, null, $fields, test()->store->snapshot()['revision']);
}

test('installed hidden file remains selectable and editable', function (): void {
    $directory = sys_get_temp_dir() . '/link-content-' . bin2hex(random_bytes(8));
    mkdir($directory . '/include/content', 0700, true);
    $content = $directory . '/include/content';
    file_put_contents($content . '/.status', 'installed status');
    file_put_contents($content . '/status.html', 'ordinary status');
    file_put_contents($content . '/README', 'excluded');
    file_put_contents($content . '/index.php', 'excluded');
    file_put_contents($content . '/bad name.html', 'excluded');
    symlink($content . '/.status', $content . '/.linked');
    mkdir($content . '/.directory');
    $database = new readonly class ($this->db) implements DatabaseConnection {
        public function __construct(private \PDO $db) {}
        public function get(): \PDO
        {
            return $this->db;
        }
    };
    $configuration = $this->createMock(LegacyConfiguration::class);
    $configuration->method('values')->willReturn(['collector_id' => 1]);
    $store = new LegacyLinkStore($database, $this->access, $this->createMock(AuditTrail::class), $configuration, PlatformConfiguration::fromBootstrap($directory . '/include', 1, '/', PHP_OS), new InstallationRealmGrantManager($database));
    try {
        expect($store->files())->toBe(['.status', 'status.html']);
        $fields = array_replace(ExternalLinkFixture::fields(), ['filename' => '.status', 'fileurl' => '']);
        $id = $store->save(1, null, $fields, $store->snapshot()['revision']);
        $store->save(1, $id, $fields, $store->snapshot()['revision']);
        expect($store->snapshot()['links'][0]->contentfile)->toBe('.status');
    } finally {
        foreach (['.status', 'status.html', 'README', 'index.php', 'bad name.html', '.linked'] as $file) {
            unlink($content . '/' . $file);
        }
        rmdir($content . '/.directory');
        rmdir($content);
        rmdir($directory . '/include');
        rmdir($directory);
    }
});

test('save preserves bytes appends and grants actor', function (): void {
    $a = create('A');
    $b = create('B');
    $snapshot = $this->store->snapshot();
    $fields = ExternalLinkFixture::fields();
    $this->store->save(1, $a, $fields, $snapshot['revision']);
    expect($this->db->query("SELECT CAST(sortorder AS TEXT) FROM external_links WHERE id=$a")->fetchColumn())->toBe('3')
        ->and($this->db->query("SELECT title FROM external_links WHERE id=$a")->fetchColumn())->toBe('A <tag> 東京')
        ->and((int) $this->db->query('SELECT COUNT(*) FROM user_auth_realm')->fetchColumn())->toBe(2)
        ->and(array_map(static fn($link) => $link->id, $this->store->snapshot()['links']))->toBe([$a,$b]);
});

test('literal old sentinel section can be created and edited without replacement', function (): void {
    expect(mb_strlen(ExternalLink::NEW_SECTION_SELECTION))->toBeGreaterThan(50);
    $fields = array_replace(ExternalLinkFixture::fields(), ['style' => 'CONSOLE', 'consolesection' => ExternalLink::NEW_SECTION_SELECTION, 'consolenewsection' => '__NEW__']);
    $id = $this->store->save(1, null, $fields, $this->store->snapshot()['revision']);
    $snapshot = $this->store->snapshot();
    expect($snapshot['links'][0]->extendedstyle)->toBe('__NEW__');
    $fields = $snapshot['links'][0]->fields([]);
    $this->store->save(1, $id, $fields, $snapshot['revision']);
    expect($this->store->snapshot()['links'][0]->extendedstyle)->toBe('__NEW__');
});

test('stale save and actions do not change rows', function (): void {
    $a = create();
    $stale = $this->store->snapshot()['revision'];
    create('B');
    $before = $this->store->snapshot();
    foreach (['save','delete'] as $operation) {
        try {
            if ($operation === 'save') {
                $this->store->save(1, $a, ExternalLinkFixture::fields(), $stale);
            } else {
                $this->store->mutate(1, [$a], 'delete', $stale);
            }$this->fail('Expected conflict');
        } catch (LinkConflict) {
            expect($this->store->snapshot()['revision'])->toBe($before['revision']);
        }
    }
});

test('delete cleans direct and group grants and preserves bulk gaps', function (): void {
    $a = create();
    $b = create('B');
    $this->db->exec('INSERT INTO user_auth_group_realm VALUES (4,' . ($a + 10000) . ')');
    $this->db->exec('INSERT INTO user_auth(id) VALUES (2), (3); INSERT INTO user_auth_group_members VALUES (4, 2), (5, 3)');
    $this->store->mutate(1, [$a], 'delete', $this->store->snapshot()['revision']);
    expect((int) $this->db->query('SELECT COUNT(*) FROM user_auth_group_realm')->fetchColumn())->toBe(0)
        ->and((int) $this->db->query('SELECT COUNT(*) FROM user_auth_realm')->fetchColumn())->toBe(1);
    // The direct and group holders' cached realm answers expire; user 3 held nothing.
    expect(array_map('intval', $this->db->query('SELECT id, reset_perms FROM user_auth ORDER BY id')->fetchAll(\PDO::FETCH_KEY_PAIR)))->toBe([1 => 3, 2 => 1, 3 => 0])
        ->and($this->store->snapshot()['links'][0]->sortorder)->toBe(2);
});

test('moves repair gap and stale reorder fails', function (): void {
    $a = create();
    $b = create('B');
    $this->db->exec("UPDATE external_links SET sortorder=8 WHERE id=$b");
    $revision = $this->store->snapshot()['revision'];
    $this->store->mutate(1, [$b], 'up', $revision);
    expect(array_map('intval', $this->db->query('SELECT id FROM external_links ORDER BY sortorder')->fetchAll(\PDO::FETCH_COLUMN)))->toBe([$b,$a]);
    $this->expectException(LinkConflict::class);
    $this->store->mutate(1, [$a], 'up', $revision);
});

test('atomic delete rollback includes grants', function (): void {
    $a = create();
    $b = create('B');
    $this->db->exec("CREATE TRIGGER stop_delete BEFORE DELETE ON external_links WHEN OLD.id=$b BEGIN SELECT RAISE(ABORT,'blocked'); END");
    $before = $this->store->snapshot()['revision'];
    expect(fn() => $this->store->mutate(1, [$a,$b], 'delete', $before))->toThrow(\PDOException::class, message: 'Expected failure');
    expect($this->store->snapshot()['revision'])->toBe($before)
        ->and((int) $this->db->query('SELECT COUNT(*) FROM user_auth_realm')->fetchColumn())->toBe(2)
        ->and((int) $this->db->query('SELECT reset_perms FROM user_auth WHERE id = 1')->fetchColumn())->toBe(2);
});

test('caller transaction is never rolled back', function (): void {
    $this->db->beginTransaction();
    $this->db->exec("INSERT INTO settings VALUES ('caller','before')");
    expect(fn() => $this->store->save(1, null, ExternalLinkFixture::fields(), $this->store->snapshot()['revision']))->toThrow(\RuntimeException::class, message: 'Expected failure');
    expect($this->db->inTransaction())->toBeTrue()
        ->and($this->db->query("SELECT value FROM settings WHERE name='caller'")->fetchColumn())->toBe('before');
    $this->db->rollBack();
});

test('list uses prepared legacy wildcard search and bound pagination', function (): void {
    create('First');
    create('Last');
    $filters = \Kadupul\Navigation\Infrastructure\Symfony\LinkListParameters::parse(['filter' => 'F%st', 'rows' => '10']);
    $page = $this->store->list($filters);
    expect($page['total'])->toBe(1)
        ->and($page['links'][0]->title)->toBe('First');
    $filters['filter'] = "' OR 1=1 --";
    expect($this->store->list($filters)['total'])->toBe(0);
});

test('enable disable and rejected authority', function (): void {
    $a = create();
    $this->store->mutate(1, [$a], 'disable', $this->store->snapshot()['revision']);
    expect($this->store->snapshot()['links'][0]->enabled)->toBeFalse();
    $this->store->mutate(1, [$a], 'enable', $this->store->snapshot()['revision']);
    expect($this->store->snapshot()['links'][0]->enabled)->toBeTrue();
    $this->access->method('assertCurrent')->willThrowException(new \RuntimeException('denied'));
    $before = $this->store->snapshot()['revision'];
    expect(fn() => $this->store->mutate(1, [$a], 'delete', $before))->toThrow(\RuntimeException::class, message: 'Expected denial');
    expect($this->store->snapshot()['revision'])->toBe($before);
});

dataset('malformed selections', function (): array {
    return [
        'a text id' => ['delete', ['1']],
        'an id below one' => ['disable', [0]],
        'an id past the column' => ['delete', [16767216]],
        'the same link twice' => ['delete', [1, 1]],
        'two links moved at once' => ['up', [1, 2]],
    ];
});

test('a malformed selection is refused and nothing changes', function (string $operation, array $ids): void {
    create();
    create('B');
    $before = $this->store->snapshot();
    expect(fn() => $this->store->mutate(1, $ids, $operation, $before['revision']))->toThrow(function (\InvalidArgumentException $error): void {
        expect($error->getMessage())->toBe('Invalid link selection.');
    }, message: 'A malformed selection was accepted.');
    expect($this->store->snapshot()['revision'])->toBe($before['revision']);
})->with('malformed selections');

test('moving the last link down leaves the order alone', function (): void {
    create();
    $b = create('B');
    $before = $this->store->snapshot()['revision'];
    $this->store->mutate(1, [$b], 'down', $before);
    expect($this->store->snapshot()['revision'])->toBe($before);
});

test('unreadable link rows are not reported as an empty list', function (): void {
    // Silent mode makes query() return false for the missing table.
    $this->db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_SILENT);
    $this->db->exec('DROP TABLE external_links');
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('Link rows could not be read.');
    $this->store->snapshot();
});
