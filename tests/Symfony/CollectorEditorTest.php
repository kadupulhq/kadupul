<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\CollectorEditor;

use Doctrine\DBAL\DriverManager;
use Kadupul\Collection\Application\Port\CollectorAccess;
use Kadupul\Collection\Application\Query\CollectorAccessDenied;
use Kadupul\Collection\Application\Query\CollectorRefused;
use Kadupul\Collection\Domain\CollectorAddresses;
use Kadupul\Collection\Domain\CollectorChange;
use Kadupul\Collection\Domain\CollectorRecord;
use Kadupul\Collection\Infrastructure\Persistence\DbalCollectorEditor;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Contract\OperatorLog;

// The pollers.php writes through DbalCollectorEditor against an SQLite copy of the tables.

const KEY = 'test-revision-key';

beforeEach(function (): void {
    $this->revoked = false;
    $this->logFails = false;
    $this->logged = [];
    $this->statements = [];
    $this->database = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    foreach ([
        "CREATE TABLE poller (id INTEGER PRIMARY KEY, disabled TEXT NOT NULL DEFAULT '', name TEXT NOT NULL DEFAULT '', hostname TEXT NOT NULL DEFAULT '',
                timezone TEXT NOT NULL DEFAULT '', notes TEXT, processes INT NOT NULL DEFAULT 1, threads INT NOT NULL DEFAULT 1, sync_interval INT NOT NULL DEFAULT 7200,
                dbdefault TEXT NOT NULL DEFAULT 'cacti', dbhost TEXT NOT NULL DEFAULT '', dbuser TEXT NOT NULL DEFAULT '', dbpass TEXT NOT NULL DEFAULT '', dbport INT NOT NULL DEFAULT 3306,
                dbretries INT NOT NULL DEFAULT 2, dbssl TEXT NOT NULL DEFAULT '', dbsslkey TEXT NOT NULL DEFAULT '', dbsslcert TEXT NOT NULL DEFAULT '', dbsslca TEXT NOT NULL DEFAULT '',
                total_time REAL DEFAULT 0, max_time REAL DEFAULT 0, min_time REAL DEFAULT 9999999, avg_time REAL DEFAULT 0, total_polls INT DEFAULT 0)",
        "CREATE TABLE host (id INTEGER PRIMARY KEY, poller_id INT NOT NULL, deleted TEXT NOT NULL DEFAULT '')",
        'CREATE TABLE automation_networks (id INTEGER PRIMARY KEY, poller_id INT NOT NULL)',
        'CREATE TABLE automation_processes (pid INTEGER, poller_id INT NOT NULL)',
        'CREATE TABLE poller_command (poller_id INT NOT NULL)',
        'CREATE TABLE poller_item (poller_id INT NOT NULL)',
        'CREATE TABLE poller_output_realtime (poller_id INT NOT NULL)',
        'CREATE TABLE poller_time (poller_id INT NOT NULL)',
        'CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)',
        "INSERT INTO poller (id, name, hostname, dbhost) VALUES (1, 'Main', 'main.example.net', ''), (2, 'Edge', 'fe80::1%eth0', '192.0.2.9'), (3, 'Branch', 'branch.example.net', 'db.branch.example.net')",
        "INSERT INTO host (id, poller_id, deleted) VALUES (10, 3, ''), (11, 3, 'on'), (12, 2, '')",
        'INSERT INTO automation_networks (id, poller_id) VALUES (5, 3)',
        'INSERT INTO automation_processes (pid, poller_id) VALUES (77, 3)',
        'INSERT INTO poller_item (poller_id) VALUES (3)',
    ] as $statement) {
        $this->database->executeStatement($statement);
    }
    $this->database->getConfiguration()->setMiddlewares([]);
    $access = $this->createMock(CollectorAccess::class);
    $access->method('assertCurrent')->willReturnCallback(function (): void {
        if ($this->revoked) {
            throw new CollectorAccessDenied(false);
        }
    });
    $configuration = $this->createMock(LegacyConfiguration::class);
    $configuration->method('values')->willReturn(['collector_id' => 1]);
    $log = $this->createMock(OperatorLog::class);
    $log->method('record')->willReturnCallback(function (string $environ, string $message): void {
        if ($this->logFails) {
            throw new \RuntimeException('log unavailable');
        }
        $this->logged[] = $environ . ' ' . $message;
    });
    $this->editor = new DbalCollectorEditor($this->database, $access, $this->createMock(AuditTrail::class), $configuration, $log, KEY);
});

dataset('duplicates', function (): iterable {
    yield 'zoned IPv6 hostname' => ['fe80::1%eth0', 'You have already used this hostname \'%hostname%\'. Please enter a non-duplicate hostname.'];
    yield 'name of another collector' => ['branch.example.net', 'You have already used this hostname \'%hostname%\'. Please enter a non-duplicate hostname.'];
});

test('an address or name another collector uses is refused with nothing written', function (string $hostname, string $reason): void {
    $before = $this->database->fetchAllAssociative('SELECT * FROM poller ORDER BY id');
    expect(fn() => save(1, ['hostname' => $hostname], null))->toThrow(function (CollectorRefused $refused) use (&$reason): void {
        expect($refused->reasons[0][0])->toBe($reason);
    }, message: 'A duplicate hostname was saved.');
    expect($this->database->fetchAllAssociative('SELECT * FROM poller ORDER BY id'))->toBe($before);
})->with('duplicates');

test('address text is bound so it matches only itself', function (): void {
    // Text after an IPv6 zone separator still passes the address check; it must reach SQL as a value.
    $hostname = "fe80::2%x') OR 1=1 OR ('";
    expect(CollectorAddresses::isAddress($hostname))->toBeTrue();
    save(1, ['hostname' => $hostname], null);
    expect($this->database->fetchOne('SELECT hostname FROM poller WHERE id = 1'))->toBe($hostname)
        ->and((int) $this->database->fetchOne('SELECT COUNT(*) FROM poller'))->toBe(3);
});

test('database host text is bound so it matches only itself', function (): void {
    foreach (["db.example.net' OR '1'='1", 'db"x', "fe80::3%x') OR 1=1 OR ('", 'db!%', "db\\'"] as $dbhost) {
        save(2, ['dbhost' => $dbhost], null);
        expect($this->database->fetchOne('SELECT dbhost FROM poller WHERE id = 2'))->toBe($dbhost, $dbhost);
    }
    expect($this->database->fetchFirstColumn('SELECT dbhost FROM poller WHERE id != 2 ORDER BY id'))->toBe(['', 'db.branch.example.net']);
    // A stored hostile host is a duplicate only of itself.
    expect(fn() => save(3, ['dbhost' => "db\\'"], null))->toThrow(function (CollectorRefused $refused): void {
        expect($refused->reasons[0][0])->toBe('You have already used this database hostname \'%hostname%\'. Please enter a non-duplicate database hostname.');
    }, message: 'A duplicate database host was accepted.');
});

test('an unused address saves and keeps the stored password when blank', function (): void {
    $this->database->executeStatement("UPDATE poller SET dbpass = 'stored-secret' WHERE id = 2");
    save(2, ['hostname' => '192.0.2.10', 'dbhost' => '198.51.100.4'], null);
    expect(array_values($this->database->fetchNumeric('SELECT hostname, dbhost, dbpass FROM poller WHERE id = 2') ?: []))->toBe(['192.0.2.10', '198.51.100.4', 'stored-secret'])
        ->and($this->editor->find(2)?->settings['dbpass'] ?? false)->toBeFalse('The password must never be read back.')
        ->and($this->editor->find(2)?->hasPassword)->toBeTrue();

    save(2, ['hostname' => '192.0.2.10', 'dbhost' => '198.51.100.4'], 'new-secret');
    expect($this->database->fetchOne('SELECT dbpass FROM poller WHERE id = 2'))->toBe('new-secret');
});

test('a remote save writes every column the editor owns', function (): void {
    $settings = ['name' => 'Edge 2', 'hostname' => '192.0.2.20', 'timezone' => 'UTC', 'notes' => 'rack 4', 'processes' => 3, 'threads' => 5,
        'sync_interval' => 3600, 'dbdefault' => 'kadupul', 'dbhost' => '198.51.100.20', 'dbuser' => 'remote', 'dbport' => 3307, 'dbretries' => 4,
        'dbssl' => 'on', 'dbsslkey' => '/k.pem', 'dbsslcert' => '/c.pem', 'dbsslca' => '/ca.pem'];
    expect(array_keys($settings))->toEqualCanonicalizing([...CollectorChange::COMMON, ...CollectorChange::REMOTE]);
    $this->editor->save(7, 2, new CollectorChange($settings, 'new-secret'), revision(2), addresses('192.0.2.20'), addresses('198.51.100.20'));
    $row = $this->database->fetchAssociative('SELECT * FROM poller WHERE id = 2') ?: [];
    $written = array_intersect_key($row, $settings + ['dbpass' => true]);
    ksort($written);
    $expected = $settings + ['dbpass' => 'new-secret'];
    ksort($expected);
    expect(array_map('strval', $written))->toBe(array_map('strval', $expected));
});

test('database host rules match the legacy messages', function (): void {
    foreach ([
        'localhost' => 'Your Remote Database Hostname must be something other than \'localhost\' for each Remote Data Collector.',
        'db.branch' => 'When saving a Remote Data Collector, the Database Hostname must be unique from all others.',
        // A LIKE wildcard in the submitted host matches only itself.
        'd_' => null,
    ] as $dbhost => $reason) {
        try {
            save(2, ['dbhost' => $dbhost], null);
            expect($reason)->toBeNull($dbhost . ' was accepted');
        } catch (CollectorRefused $refused) {
            expect($refused->reasons[array_key_last($refused->reasons)][0])->toBe($reason, $dbhost);
        }
    }
});

test('a stale revision or revoked access writes nothing', function (): void {
    $collector = $this->editor->find(1);
    expect($collector)->not->toBeNull();
    $this->database->executeStatement("UPDATE poller SET notes = 'changed' WHERE id = 1");
    expect(fn() => $this->editor->save(7, 1, change(1, []), $collector->revision, addresses('fresh.example.net'), null))->toThrow(function (\InvalidArgumentException $error): void {
        expect($error->getMessage())->toBe(DbalCollectorEditor::STALE);
    }, message: 'A stale revision was saved.');
    $this->revoked = true;
    $this->expectException(CollectorAccessDenied::class);
    save(1, ['hostname' => 'fresh.example.net'], null);
});

test('delete reassigns devices and work to the main collector and logs it', function (): void {
    expect($this->editor->apply(7, 'delete', [3], [3 => revision(3)]))->toBeTrue()
        ->and($this->database->fetchOne('SELECT id FROM poller WHERE id = 3'))->toBeFalse()
        ->and(array_map(static fn(array $row): array => array_map('intval', $row), $this->database->fetchAllNumeric('SELECT id, poller_id FROM host ORDER BY id')))->toBe([[10, 1], [11, 3], [12, 2]])
        ->and((int) $this->database->fetchOne('SELECT poller_id FROM automation_networks'))->toBe(1)
        ->and((int) $this->database->fetchOne('SELECT poller_id FROM poller_item'))->toBe(1)
        ->and((int) $this->database->fetchOne('SELECT poller_id FROM automation_processes'))->toBe(1)
        ->and($this->logged)->toBe(['WEBUI NOTE: The poller(s) with the id(s): 3 deleted by user 7']);
});

test('a failed follow up after the commit is reported without undoing the delete', function (): void {
    $this->logFails = true;
    $this->database->executeStatement('DROP TABLE automation_processes');
    expect($this->editor->apply(7, 'delete', [3], [3 => revision(3)]))->toBeFalse()
        ->and($this->database->fetchOne('SELECT id FROM poller WHERE id = 3'))->toBeFalse()
        ->and((int) $this->database->fetchOne('SELECT poller_id FROM host WHERE id = 10'))->toBe(1);
});

test('the main collector cannot be deleted or disabled but can be enabled', function (): void {
    foreach (['delete', 'disable'] as $operation) {
        expect(fn() => $this->editor->apply(7, $operation, [1], [1 => revision(1)]))->toThrow(\InvalidArgumentException::class, message: 'The main collector was ' . $operation . 'd.');
    }
    expect($this->database->fetchOne("SELECT name FROM poller WHERE id = 1 AND disabled = ''"))->toBe('Main');
    $this->editor->apply(7, 'disable', [2, 3], [2 => revision(2), 3 => revision(3)]);
    expect((int) $this->database->fetchOne("SELECT COUNT(*) FROM poller WHERE disabled = 'on'"))->toBe(2);
    $this->editor->apply(7, 'clear-statistics', [1], [1 => revision(1)]);
    expect((float) $this->database->fetchOne('SELECT min_time FROM poller WHERE id = 1'))->toBe(9999999.0);
});

test('a changed selection is refused', function (): void {
    $revision = revision(2);
    $this->database->executeStatement("UPDATE poller SET name = 'Renamed' WHERE id = 2");
    $this->expectExceptionMessage(DbalCollectorEditor::SELECTION_CHANGED);
    $this->editor->apply(7, 'enable', [2], [2 => $revision]);
});

test('an unconfigured revision key is refused', function (): void {
    $this->expectExceptionObject(new \LogicException('The Data Collector revision key is not configured.'));
    new DbalCollectorEditor($this->database, $this->createMock(CollectorAccess::class), $this->createMock(AuditTrail::class), $this->createMock(LegacyConfiguration::class), $this->createMock(OperatorLog::class), '');
});

test('a selection is read by id without the password', function (): void {
    $this->database->executeStatement("UPDATE poller SET dbpass = 'stored-secret', disabled = 'on' WHERE id = 3");
    $selected = $this->editor->findSelection([3, 1, 9]);
    expect(array_keys($selected))->toBe([1, 3])
        ->and([$selected[1]->name(), $selected[3]->name()])->toBe(['Main', 'Branch'])
        ->and([$selected[1]->disabled, $selected[3]->disabled, $selected[3]->hasPassword])->toBe([false, true, true]);
    \PHPUnit\Framework\Assert::assertArrayNotHasKey('dbhost', $selected[1]->settings);
    expect($selected[3]->settings['dbhost'])->toBe('db.branch.example.net');
    \PHPUnit\Framework\Assert::assertArrayNotHasKey('dbpass', $selected[3]->settings);
    expect($selected[3]->revision)->toBe(revision(3));
});

test('the stored password is read only for the connection test', function (): void {
    $this->database->executeStatement("UPDATE poller SET dbpass = 'stored-secret' WHERE id = 2");
    expect($this->editor->storedPassword(2))->toBe('stored-secret')
        ->and($this->editor->storedPassword(1))->toBe('')
        ->and($this->editor->storedPassword(9))->toBeNull();
});

test('a missing collector or settings of the wrong kind are refused with nothing written', function (): void {
    $before = $this->database->fetchAllAssociative('SELECT * FROM poller ORDER BY id');
    $main = change(1, []);
    $remote = change(2, []);
    foreach ([
        'missing' => [9, $main, revision(1), null, 'Data Collector not found.'],
        'remote fields for the main collector' => [1, $remote, revision(1), addresses('db.example.net'), 'Invalid Data Collector settings.'],
        'main fields for a remote collector' => [2, $main, revision(2), null, 'Invalid Data Collector settings.'],
        'no database host for a remote collector' => [2, $remote, revision(2), null, 'Invalid Data Collector settings.'],
    ] as $case => [$id, $change, $revision, $databaseHost, $message]) {
        expect(fn() => $this->editor->save(7, $id, $change, $revision, addresses('fresh.example.net'), $databaseHost))->toThrow(function (\InvalidArgumentException $error) use (&$message, &$case): void {
            expect($error->getMessage())->toBe($message, $case);
        }, message: $case . ' was saved.');
    }
    expect($this->database->fetchAllAssociative('SELECT * FROM poller ORDER BY id'))->toBe($before);
});

test('no candidate addresses match no other collector', function (): void {
    $change = change(1, ['hostname' => 'main.example.net']);
    $this->editor->save(7, 1, $change, revision(1), new CollectorAddresses([], []), null);
    expect($this->database->fetchOne('SELECT hostname FROM poller WHERE id = 1'))->toBe('main.example.net');
});

test('an unknown operation or a vanished collector changes nothing', function (): void {
    $before = $this->database->fetchAllAssociative('SELECT * FROM poller ORDER BY id');
    foreach ([['rename', [2], [2 => revision(2)], DbalCollectorEditor::INVALID], ['delete', [2, 9], [2 => revision(2), 9 => revision(2)], DbalCollectorEditor::MISSING]] as [$operation, $ids, $revisions, $message]) {
        expect(fn() => $this->editor->apply(7, $operation, $ids, $revisions))->toThrow(function (\InvalidArgumentException $error) use (&$message): void {
            expect($error->getMessage())->toBe($message);
        }, message: $operation . ' was applied.');
    }
    expect($this->database->fetchAllAssociative('SELECT * FROM poller ORDER BY id'))->toBe($before)
        ->and($this->logged)->toBe([]);
});

test('time zones match the term up to the autocomplete row count', function (): void {
    $this->database->executeStatement("ATTACH DATABASE ':memory:' AS mysql");
    $this->database->executeStatement('CREATE TABLE mysql.time_zone_name (Name TEXT PRIMARY KEY, Time_zone_id INT)');
    $this->database->executeStatement("INSERT INTO mysql.time_zone_name VALUES ('Europe/Paris', 1), ('Europe/Berlin', 2), ('America/New_York', 3), ('Europe/Rome', 4)");
    // autocomplete_rows unset: up to 30 names.
    expect($this->editor->timezones('Europe'))->toBe(['Europe/Berlin', 'Europe/Paris', 'Europe/Rome']);
    $this->database->executeStatement("INSERT INTO settings (name, value) VALUES ('autocomplete_rows', '2')");
    expect($this->editor->timezones('Europe'))->toBe(['Europe/Berlin', 'Europe/Paris']);
    // The editor's own list asks for its limit, capped at TIMEZONE_LIMIT.
    expect($this->editor->timezones('', 5000))->toBe(['America/New_York', 'Europe/Berlin', 'Europe/Paris', 'Europe/Rome'])
        ->and($this->editor->timezones('', 0))->toBe(['America/New_York'])
        ->and($this->editor->timezones('Asia'))->toBe([]);
});

test('a change must name exactly the columns its collector saves', function (): void {
    $common = ['name' => 'Edge', 'hostname' => 'edge.example.net', 'timezone' => '', 'notes' => '', 'processes' => 1, 'threads' => 1];
    foreach ([
        'a common column missing' => [array_diff_key($common, ['notes' => 1]), null],
        'an unknown column' => [$common + ['disabled' => 'on'], null],
        'a password longer than poller.dbpass' => [$common, str_repeat('p', CollectorChange::PASSWORD_LENGTH + 1)],
    ] as $case => [$settings, $password]) {
        expect(fn() => new CollectorChange($settings, $password))->toThrow(function (\InvalidArgumentException $error) use (&$case): void {
            expect($error->getMessage())->toBe('Invalid Data Collector settings.', $case);
        }, message: $case . ' was accepted.');
    }
    $longest = new CollectorChange($common + ['dbhost' => 'db.example.net'], str_repeat('p', CollectorChange::PASSWORD_LENGTH));
    expect($longest->columns()['dbpass'])->toBe(str_repeat('p', CollectorChange::PASSWORD_LENGTH));
});

test('a revision covers only scalar columns', function (): void {
    $row = $this->database->fetchAssociative('SELECT * FROM poller WHERE id = 2') ?: [];
    expect(CollectorRecord::revisionOf($row, KEY))->toBe(revision(2));
    $this->expectExceptionObject(new \UnexpectedValueException('The Data Collector row is incomplete.'));
    CollectorRecord::revisionOf(['notes' => ['not', 'scalar']] + $row, KEY);
});

test('a non numeric column is an error not a zero', function (): void {
    $this->database->executeStatement("UPDATE poller SET processes = 'many' WHERE id = 2");
    $this->expectExceptionObject(new \UnexpectedValueException('The poller table returned an unexpected row.'));
    $this->editor->find(2);
});

/** @param array<string, string> $settings */
function save(int $id, array $settings, ?string $password): void
{
    $change = change($id, $settings, $password);
    $dbhost = $change->isRemote() ? addresses((string) $change->settings['dbhost']) : null;
    test()->editor->save(7, $id, $change, revision($id), addresses((string) $change->settings['hostname']), $dbhost);
}

/** @param array<string, string> $settings */
function change(int $id, array $settings, ?string $password = null): CollectorChange
{
    $row = test()->database->fetchAssociative('SELECT * FROM poller WHERE id = ?', [$id]) ?: [];
    $columns = $id === 1 ? CollectorChange::COMMON : [...CollectorChange::COMMON, ...CollectorChange::REMOTE];
    $current = [];
    foreach ($columns as $column) {
        $current[$column] = is_int($row[$column]) ? $row[$column] : (string) $row[$column];
    }
    return new CollectorChange($settings + $current, $password);
}

function addresses(string $host): CollectorAddresses
{
    // No resolver: names stay unresolved, as on a host without DNS.
    return CollectorAddresses::of($host, static fn(string $name): string => $name, static fn(string $name): string => $name, static fn(): array => []);
}

function revision(int $id): string
{
    return CollectorRecord::revisionOf(test()->database->fetchAssociative('SELECT id, disabled, name, hostname, timezone, notes, processes, threads, sync_interval, dbdefault, dbhost, dbuser, dbpass, dbport, dbretries, dbssl, dbsslkey, dbsslcert, dbsslca FROM poller WHERE id = ?', [$id]) ?: [], KEY);
}
