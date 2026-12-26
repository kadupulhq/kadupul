<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\PaletteColorSqlFailure;

use Kadupul\Graphing\Application\Port\PaletteColorAccess;
use Kadupul\Graphing\Infrastructure\Legacy\LegacyPaletteColorAccess;
use Kadupul\Graphing\Infrastructure\Legacy\LegacyPaletteColorPreferences;
use Kadupul\Graphing\Infrastructure\Legacy\LegacyPaletteColorStore;
use Kadupul\Graphing\Infrastructure\Legacy\PaletteSql;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;

test('silent failures cannot claim success or commit partial rows', function (string $operation): void {
    $database = database();
    $audit = new class implements AuditTrail {
        public array $events = [];
        public function record(AuditEvent $event): void
        {
            $this->events[] = $event;
        }
    };
    $store = new LegacyPaletteColorStore(connection($database), access(), $audit, $this->createMock(LegacyConfiguration::class));
    $revision = $store->find(7)->revision;
    $snapshot = $store->snapshot();
    $before = $database->query('SELECT * FROM colors')->fetchAll(\PDO::FETCH_ASSOC);
    $database->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_SILENT);
    if ($operation === 'dependency-read') {
        expect($database->exec('DROP TABLE graph_templates_item'))->not->toBeFalse()
            ->and($database->exec("CREATE VIEW graph_templates_item AS SELECT json_extract('invalid-json', '$') AS color_id"))->not->toBeFalse();
        $probe = $database->prepare('SELECT color_id FROM graph_templates_item WHERE color_id IN (?)');
        expect($probe)->toBeInstanceOf(\PDOStatement::class)
            ->and($probe->execute([7]))->toBeFalse()
            ->and($probe->errorCode())->toBe('HY000');
    } else {
        $event = $operation === 'update' ? 'UPDATE' : 'INSERT';
        expect($database->exec("CREATE TRIGGER reject_palette_write BEFORE $event ON colors BEGIN SELECT RAISE(FAIL, 'Fixture rejected write'); END"))->not->toBeFalse()
            ->and((int) $database->lastInsertId())->toBe(7);
    }
    $failure = null;
    try {
        match ($operation) {
            'insert' => $store->save(9, null, 'new', 'def', null),
            'update' => $store->save(9, 7, 'changed', 'abc', $revision),
            'import' => $store->import(9, [['name' => 'changed', 'hex' => 'abc'], ['name' => 'new', 'hex' => 'def']], true, $snapshot),
            'dependency-read' => $store->delete(9, [7], [7 => $revision]),
        };
    } catch (\PDOException $error) {
        $failure = $error;
    }
    expect($failure)->toBeInstanceOf(\PDOException::class)
        ->and($failure->errorInfo[0])->not->toBe('00000')
        ->and($database->inTransaction())->toBeFalse()
        ->and($database->query('SELECT * FROM colors')->fetchAll(\PDO::FETCH_ASSOC))->toBe($before)
        ->and($audit->events[array_key_last($audit->events)]->decision)->toBe(AuditEvent::ALLOWED)
        ->and($audit->events[array_key_last($audit->events)]->outcome)->toBe(AuditEvent::FAILED);
})->with('mutations');

dataset('mutations', function (): array {
    return [['insert'], ['update'], ['import'], ['dependency-read']];
});

test('prepare failure is not an empty result', function (): void {
    $database = database();
    $store = new LegacyPaletteColorStore(connection($database), access(), $this->createMock(AuditTrail::class), $this->createMock(LegacyConfiguration::class));
    $database->exec('DROP TABLE colors');
    $database->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_SILENT);
    $this->expectException(\PDOException::class);
    $store->find(7);
});

test('late read errors do not return partial or missing results', function (string $reader): void {
    $database = database();
    $database->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_SILENT);
    $query = PaletteSql::execute($database, "SELECT 1 AS value UNION ALL SELECT json_extract('invalid-json', '$') AS value");
    if ($reader === 'one') {
        expect(PaletteSql::one($query))->toBe(['value' => 1]);
    } elseif ($reader === 'column') {
        expect(PaletteSql::column($query))->toBe(1);
    }
    $this->expectException(\PDOException::class);
    match ($reader) {
        'one' => PaletteSql::one($query),
        'column' => PaletteSql::column($query),
        'all' => PaletteSql::all($query),
    };
})->with('readers');

dataset('readers', function (): array {
    return [['one'], ['column'], ['all']];
});

test('successful empty read still returns no row', function (): void {
    $database = database();
    expect(PaletteSql::one(PaletteSql::execute($database, 'SELECT * FROM colors WHERE id=?', [99])))->toBeFalse()
        ->and(PaletteSql::column(PaletteSql::execute($database, 'SELECT id FROM colors WHERE id=?', [99])))->toBeFalse()
        ->and(PaletteSql::all(PaletteSql::execute($database, 'SELECT * FROM colors WHERE id=?', [99])))->toBe([]);
});

test('failed direct realm query cannot fall back to an enabled group', function (): void {
    $database = database();
    $database->exec("CREATE TABLE user_auth(id INT,username TEXT,enabled TEXT,locked TEXT,must_change_password TEXT);
            INSERT INTO user_auth VALUES(9,'fixture','on','','');
            INSERT INTO settings VALUES('auth_method','1'),('guest_user','0');
            CREATE VIEW user_auth_realm AS SELECT CAST(9 AS INTEGER) AS user_id,json_extract('invalid-json', '$') AS realm_id;
            CREATE TABLE user_auth_group(id INT,enabled TEXT); INSERT INTO user_auth_group VALUES(1,'on');
            CREATE TABLE user_auth_group_realm(group_id INT,realm_id INT); INSERT INTO user_auth_group_realm VALUES(1,5);
            CREATE TABLE user_auth_group_members(group_id INT,user_id INT); INSERT INTO user_auth_group_members VALUES(1,9);");
    $console = $this->createMock(ConsoleAccess::class);
    $console->method('consoleActor')->willReturn(new Actor(9, 'fixture'));
    $access = new LegacyPaletteColorAccess($console, connection($database));
    $database->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_SILENT);
    $probe = $database->prepare('SELECT realm_id FROM user_auth_realm WHERE user_id = ? AND realm_id = ?');
    expect($probe)->toBeInstanceOf(\PDOStatement::class)
        ->and($probe->execute([9, 5]))->toBeFalse()
        ->and($probe->errorCode())->toBe('HY000');
    $this->expectException(\PDOException::class);
    $access->authorize();
});

test('silent preference write is refused and original value survives', function (): void {
    $database = database();
    $database->exec("CREATE TABLE settings_user(user_id INT,name TEXT,value TEXT,PRIMARY KEY(user_id,name));
            INSERT INTO settings_user VALUES(9,'palette_colors_filters','{\"filter\":\"before\"}');
            CREATE TRIGGER reject_preference BEFORE INSERT ON settings_user BEGIN SELECT RAISE(FAIL,'Fixture rejected preference'); END");
    $preferences = new LegacyPaletteColorPreferences(access(), connection($database), configuration());
    $database->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_SILENT);
    $failed = false;
    try {
        $preferences->save(['filter' => 'after']);
    } catch (\PDOException) {
        $failed = true;
    }
    expect($failed)->toBeTrue()
        ->and($database->inTransaction())->toBeFalse()
        ->and($database->query('SELECT value FROM settings_user')->fetchColumn())->toBe('{"filter":"before"}');
});

test('silent preference read failure is not an absent preference', function (): void {
    $database = database();
    $database->exec("CREATE VIEW settings_user AS SELECT CAST(9 AS INTEGER) AS user_id,'palette_colors_filters' AS name,json_extract('invalid-json', '$') AS value");
    $preferences = new LegacyPaletteColorPreferences(access(), connection($database), configuration());
    $database->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_SILENT);
    $this->expectException(\PDOException::class);
    $preferences->load();
});

test('silent duplicate retains native identity after confirmed rollback', function (): void {
    $database = database();
    $store = new LegacyPaletteColorStore(connection($database), access(), $this->createMock(AuditTrail::class), $this->createMock(LegacyConfiguration::class));
    $database->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_SILENT);
    expect(fn() => $store->save(9, null, 'duplicate', 'ABC', null))->toThrow(function (\InvalidArgumentException $error): void {
        expect($error->getMessage())->toBe('A Color with this hex value already exists.')
            ->and($error->getPrevious())->toBeInstanceOf(\PDOException::class)
            ->and($error->getPrevious()->errorInfo)->toBe(['23000', 19, 'UNIQUE constraint failed: colors.hex']);
    }, message: 'Duplicate was accepted.');
    expect($database->inTransaction())->toBeFalse()
        ->and((int) $database->query('SELECT COUNT(*) FROM colors')->fetchColumn())->toBe(1);
});

test('preference uncertain outcome does not claim success', function (string $failure): void {
    $database = new class ('sqlite::memory:') extends \PDO {
        public string $failure = '';
        public function commit(): bool
        {
            return $this->failure === 'commit' ? false : parent::commit();
        }
        public function rollBack(): bool
        {
            if ($this->failure === 'rollback-throw') {
                throw new \PDOException('Fixture rejected rollback.');
            }
            return $this->failure === 'rollback-false' ? false : parent::rollBack();
        }
    };
    $database->exec("CREATE TABLE settings_user(user_id INT,name TEXT,value TEXT,PRIMARY KEY(user_id,name));
            INSERT INTO settings_user VALUES(9,'palette_colors_filters','before')");
    if ($failure !== 'commit') {
        $database->exec("CREATE TRIGGER reject_preference BEFORE INSERT ON settings_user BEGIN SELECT RAISE(FAIL,'Fixture rejected preference'); END");
    }
    $database->failure = $failure;
    $database->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_SILENT);
    $preferences = new LegacyPaletteColorPreferences(access(), connection($database), configuration());
    try {
        $preferences->save(['filter' => 'after']);
        $this->fail('Unconfirmed preference operation succeeded.');
    } catch (\RuntimeException $error) {
        expect($error->getMessage())->toBe($failure === 'commit' ? 'Filter preference commit was not confirmed.' : 'Filter preference rollback was not confirmed.')
            ->and($database->inTransaction())->toBe($failure !== 'commit')
            ->and($database->query('SELECT value FROM settings_user')->fetchColumn())->toBe('before');
    } finally {
        if ($database->inTransaction()) {
            $database->exec('ROLLBACK');
        }
    }
})->with('uncertain preferences');

dataset('uncertain preferences', function (): array {
    return [['commit'], ['rollback-false'], ['rollback-throw']];
});

test('delete selection boundary uses actual rows and preserves rejected selection', function (int $count): void {
    $database = database();
    $store = new LegacyPaletteColorStore(connection($database), access(), $this->createMock(AuditTrail::class), $this->createMock(LegacyConfiguration::class));
    $ids = [];
    for ($index = 0; $index < $count; $index++) {
        PaletteSql::execute($database, "INSERT INTO colors(name,hex,read_only) VALUES(?,?,'')", ['selection-' . $index, sprintf('%06x', $index)]);
        $ids[] = (int) $database->lastInsertId();
    }
    $revisions = [];
    foreach ($store->findMany($ids) as $color) {
        $revisions[$color->id] = $color->revision;
    }
    $before = $database->query('SELECT * FROM colors ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
    if ($count === 101) {
        expect(fn() => $store->delete(9, $ids, $revisions))->toThrow(function (\InvalidArgumentException $error): void {
            expect($error->getMessage())->toBe('Invalid color selection.');
        }, message: 'Oversized selection was deleted.');
        expect($database->query('SELECT * FROM colors ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC))->toBe($before);
    } else {
        $store->delete(9, array_reverse($ids), $revisions);
        expect($database->query('SELECT * FROM colors')->fetchAll(\PDO::FETCH_ASSOC))->toBe([['id' => 7, 'name' => 'original', 'hex' => 'abc', 'read_only' => '']]);
    }
    expect($database->inTransaction())->toBeFalse();
})->with('selection sizes');

dataset('selection sizes', function (): array {
    return [[100], [101]];
});

function configuration(): LegacyConfiguration
{
    $configuration = test()->createMock(LegacyConfiguration::class);
    $configuration->method('values')->willReturn(['collector_id' => 1]);
    return $configuration;
}

function database(): \PDO
{
    $database = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    $database->exec("CREATE TABLE colors(id INTEGER PRIMARY KEY AUTOINCREMENT,name TEXT,hex TEXT COLLATE NOCASE UNIQUE,read_only TEXT);
            CREATE TABLE graph_templates_item(id INTEGER PRIMARY KEY,color_id INT,graph_template_id INT,local_graph_id INT);
            CREATE TABLE color_template_items(color_id INT); CREATE TABLE settings(name TEXT,value TEXT);
            INSERT INTO colors(id,name,hex,read_only) VALUES(7,'original','abc','');");
    return $database;
}

function connection(\PDO $database): DatabaseConnection
{
    return new class ($database) implements DatabaseConnection {
        public function __construct(private \PDO $database) {}
        public function get(): \PDO
        {
            return $this->database;
        }
    };
}

function access(): PaletteColorAccess
{
    $access = test()->createMock(PaletteColorAccess::class);
    $access->method('authorize')->willReturn(new Actor(9, 'fixture'));
    return $access;
}
