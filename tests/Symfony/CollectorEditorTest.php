<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Doctrine\DBAL\Connection;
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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The pollers.php writes through DbalCollectorEditor against an SQLite copy of the tables. */
final class CollectorEditorTest extends TestCase
{
    private const string KEY = 'test-revision-key';
    private Connection $database;
    private DbalCollectorEditor $editor;
    private bool $revoked = false;
    private bool $logFails = false;
    /** @var list<string> */
    private array $logged = [];
    /** @var list<string> */
    private array $statements = [];

    protected function setUp(): void
    {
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
        $this->editor = new DbalCollectorEditor($this->database, $access, $this->createMock(AuditTrail::class), $configuration, $log, self::KEY);
    }

    /** @return iterable<string, array{string, string}> */
    public static function duplicates(): iterable
    {
        yield 'zoned IPv6 hostname' => ['fe80::1%eth0', 'You have already used this hostname \'%hostname%\'. Please enter a non-duplicate hostname.'];
        yield 'name of another collector' => ['branch.example.net', 'You have already used this hostname \'%hostname%\'. Please enter a non-duplicate hostname.'];
    }

    #[DataProvider('duplicates')]
    public function testAnAddressOrNameAnotherCollectorUsesIsRefusedWithNothingWritten(string $hostname, string $reason): void
    {
        $before = $this->database->fetchAllAssociative('SELECT * FROM poller ORDER BY id');
        try {
            $this->save(1, ['hostname' => $hostname], null);
            self::fail('A duplicate hostname was saved.');
        } catch (CollectorRefused $refused) {
            self::assertSame($reason, $refused->reasons[0][0]);
        }
        self::assertSame($before, $this->database->fetchAllAssociative('SELECT * FROM poller ORDER BY id'));
    }

    public function testAddressTextIsBoundSoItMatchesOnlyItself(): void
    {
        // Text after an IPv6 zone separator still passes the address check; it must reach SQL as a value.
        $hostname = "fe80::2%x') OR 1=1 OR ('";
        self::assertTrue(CollectorAddresses::isAddress($hostname));
        $this->save(1, ['hostname' => $hostname], null);
        self::assertSame($hostname, $this->database->fetchOne('SELECT hostname FROM poller WHERE id = 1'));
        self::assertSame(3, (int) $this->database->fetchOne('SELECT COUNT(*) FROM poller'));
    }

    public function testDatabaseHostTextIsBoundSoItMatchesOnlyItself(): void
    {
        foreach (["db.example.net' OR '1'='1", 'db"x', "fe80::3%x') OR 1=1 OR ('", 'db!%', "db\\'"] as $dbhost) {
            $this->save(2, ['dbhost' => $dbhost], null);
            self::assertSame($dbhost, $this->database->fetchOne('SELECT dbhost FROM poller WHERE id = 2'), $dbhost);
        }
        self::assertSame(['', 'db.branch.example.net'], $this->database->fetchFirstColumn('SELECT dbhost FROM poller WHERE id != 2 ORDER BY id'));
        // A stored hostile host is a duplicate only of itself.
        try {
            $this->save(3, ['dbhost' => "db\\'"], null);
            self::fail('A duplicate database host was accepted.');
        } catch (CollectorRefused $refused) {
            self::assertSame('You have already used this database hostname \'%hostname%\'. Please enter a non-duplicate database hostname.', $refused->reasons[0][0]);
        }
    }

    public function testAnUnusedAddressSavesAndKeepsTheStoredPasswordWhenBlank(): void
    {
        $this->database->executeStatement("UPDATE poller SET dbpass = 'stored-secret' WHERE id = 2");
        $this->save(2, ['hostname' => '192.0.2.10', 'dbhost' => '198.51.100.4'], null);
        self::assertSame(['192.0.2.10', '198.51.100.4', 'stored-secret'], array_values($this->database->fetchNumeric('SELECT hostname, dbhost, dbpass FROM poller WHERE id = 2') ?: []));
        self::assertFalse($this->editor->find(2)?->settings['dbpass'] ?? false, 'The password must never be read back.');
        self::assertTrue($this->editor->find(2)?->hasPassword);

        $this->save(2, ['hostname' => '192.0.2.10', 'dbhost' => '198.51.100.4'], 'new-secret');
        self::assertSame('new-secret', $this->database->fetchOne('SELECT dbpass FROM poller WHERE id = 2'));
    }

    public function testARemoteSaveWritesEveryColumnTheEditorOwns(): void
    {
        $settings = ['name' => 'Edge 2', 'hostname' => '192.0.2.20', 'timezone' => 'UTC', 'notes' => 'rack 4', 'processes' => 3, 'threads' => 5,
            'sync_interval' => 3600, 'dbdefault' => 'kadupul', 'dbhost' => '198.51.100.20', 'dbuser' => 'remote', 'dbport' => 3307, 'dbretries' => 4,
            'dbssl' => 'on', 'dbsslkey' => '/k.pem', 'dbsslcert' => '/c.pem', 'dbsslca' => '/ca.pem'];
        self::assertEqualsCanonicalizing([...CollectorChange::COMMON, ...CollectorChange::REMOTE], array_keys($settings));
        $this->editor->save(7, 2, new CollectorChange($settings, 'new-secret'), $this->revision(2), $this->addresses('192.0.2.20'), $this->addresses('198.51.100.20'));
        $row = $this->database->fetchAssociative('SELECT * FROM poller WHERE id = 2') ?: [];
        $written = array_intersect_key($row, $settings + ['dbpass' => true]);
        ksort($written);
        $expected = $settings + ['dbpass' => 'new-secret'];
        ksort($expected);
        self::assertSame(array_map('strval', $expected), array_map('strval', $written));
    }

    public function testDatabaseHostRulesMatchTheLegacyMessages(): void
    {
        foreach ([
            'localhost' => 'Your Remote Database Hostname must be something other than \'localhost\' for each Remote Data Collector.',
            'db.branch' => 'When saving a Remote Data Collector, the Database Hostname must be unique from all others.',
            // A LIKE wildcard in the submitted host matches only itself.
            'd_' => null,
        ] as $dbhost => $reason) {
            try {
                $this->save(2, ['dbhost' => $dbhost], null);
                self::assertNull($reason, $dbhost . ' was accepted');
            } catch (CollectorRefused $refused) {
                self::assertSame($reason, $refused->reasons[array_key_last($refused->reasons)][0], $dbhost);
            }
        }
    }

    public function testAStaleRevisionOrRevokedAccessWritesNothing(): void
    {
        $collector = $this->editor->find(1);
        self::assertNotNull($collector);
        $this->database->executeStatement("UPDATE poller SET notes = 'changed' WHERE id = 1");
        try {
            $this->editor->save(7, 1, $this->change(1, []), $collector->revision, $this->addresses('fresh.example.net'), null);
            self::fail('A stale revision was saved.');
        } catch (\InvalidArgumentException $error) {
            self::assertSame(DbalCollectorEditor::STALE, $error->getMessage());
        }
        $this->revoked = true;
        $this->expectException(CollectorAccessDenied::class);
        $this->save(1, ['hostname' => 'fresh.example.net'], null);
    }

    public function testDeleteReassignsDevicesAndWorkToTheMainCollectorAndLogsIt(): void
    {
        self::assertTrue($this->editor->apply(7, 'delete', [3], [3 => $this->revision(3)]));
        self::assertFalse($this->database->fetchOne('SELECT id FROM poller WHERE id = 3'));
        self::assertSame([[10, 1], [11, 3], [12, 2]], array_map(static fn(array $row): array => array_map('intval', $row), $this->database->fetchAllNumeric('SELECT id, poller_id FROM host ORDER BY id')));
        self::assertSame(1, (int) $this->database->fetchOne('SELECT poller_id FROM automation_networks'));
        self::assertSame(1, (int) $this->database->fetchOne('SELECT poller_id FROM poller_item'));
        self::assertSame(1, (int) $this->database->fetchOne('SELECT poller_id FROM automation_processes'));
        self::assertSame(['WEBUI NOTE: The poller(s) with the id(s): 3 deleted by user 7'], $this->logged);
    }

    public function testAFailedFollowUpAfterTheCommitIsReportedWithoutUndoingTheDelete(): void
    {
        $this->logFails = true;
        $this->database->executeStatement('DROP TABLE automation_processes');
        self::assertFalse($this->editor->apply(7, 'delete', [3], [3 => $this->revision(3)]));
        self::assertFalse($this->database->fetchOne('SELECT id FROM poller WHERE id = 3'));
        self::assertSame(1, (int) $this->database->fetchOne('SELECT poller_id FROM host WHERE id = 10'));
    }

    public function testTheMainCollectorCannotBeDeletedOrDisabledButCanBeEnabled(): void
    {
        foreach (['delete', 'disable'] as $operation) {
            try {
                $this->editor->apply(7, $operation, [1], [1 => $this->revision(1)]);
                self::fail('The main collector was ' . $operation . 'd.');
            } catch (\InvalidArgumentException) {
            }
        }
        self::assertSame('Main', $this->database->fetchOne("SELECT name FROM poller WHERE id = 1 AND disabled = ''"));
        $this->editor->apply(7, 'disable', [2, 3], [2 => $this->revision(2), 3 => $this->revision(3)]);
        self::assertSame(2, (int) $this->database->fetchOne("SELECT COUNT(*) FROM poller WHERE disabled = 'on'"));
        $this->editor->apply(7, 'clear-statistics', [1], [1 => $this->revision(1)]);
        self::assertSame(9999999.0, (float) $this->database->fetchOne('SELECT min_time FROM poller WHERE id = 1'));
    }

    public function testAChangedSelectionIsRefused(): void
    {
        $revision = $this->revision(2);
        $this->database->executeStatement("UPDATE poller SET name = 'Renamed' WHERE id = 2");
        $this->expectExceptionMessage(DbalCollectorEditor::SELECTION_CHANGED);
        $this->editor->apply(7, 'enable', [2], [2 => $revision]);
    }

    public function testAnUnconfiguredRevisionKeyIsRefused(): void
    {
        $this->expectExceptionObject(new \LogicException('The Data Collector revision key is not configured.'));
        new DbalCollectorEditor($this->database, $this->createMock(CollectorAccess::class), $this->createMock(AuditTrail::class), $this->createMock(LegacyConfiguration::class), $this->createMock(OperatorLog::class), '');
    }

    public function testASelectionIsReadByIdWithoutThePassword(): void
    {
        $this->database->executeStatement("UPDATE poller SET dbpass = 'stored-secret', disabled = 'on' WHERE id = 3");
        $selected = $this->editor->findSelection([3, 1, 9]);
        self::assertSame([1, 3], array_keys($selected));
        self::assertSame(['Main', 'Branch'], [$selected[1]->name(), $selected[3]->name()]);
        self::assertSame([false, true, true], [$selected[1]->disabled, $selected[3]->disabled, $selected[3]->hasPassword]);
        self::assertArrayNotHasKey('dbhost', $selected[1]->settings);
        self::assertSame('db.branch.example.net', $selected[3]->settings['dbhost']);
        self::assertArrayNotHasKey('dbpass', $selected[3]->settings);
        self::assertSame($this->revision(3), $selected[3]->revision);
    }

    public function testTheStoredPasswordIsReadOnlyForTheConnectionTest(): void
    {
        $this->database->executeStatement("UPDATE poller SET dbpass = 'stored-secret' WHERE id = 2");
        self::assertSame('stored-secret', $this->editor->storedPassword(2));
        self::assertSame('', $this->editor->storedPassword(1));
        self::assertNull($this->editor->storedPassword(9));
    }

    public function testAMissingCollectorOrSettingsOfTheWrongKindAreRefusedWithNothingWritten(): void
    {
        $before = $this->database->fetchAllAssociative('SELECT * FROM poller ORDER BY id');
        $main = $this->change(1, []);
        $remote = $this->change(2, []);
        foreach ([
            'missing' => [9, $main, $this->revision(1), null, 'Data Collector not found.'],
            'remote fields for the main collector' => [1, $remote, $this->revision(1), $this->addresses('db.example.net'), 'Invalid Data Collector settings.'],
            'main fields for a remote collector' => [2, $main, $this->revision(2), null, 'Invalid Data Collector settings.'],
            'no database host for a remote collector' => [2, $remote, $this->revision(2), null, 'Invalid Data Collector settings.'],
        ] as $case => [$id, $change, $revision, $databaseHost, $message]) {
            try {
                $this->editor->save(7, $id, $change, $revision, $this->addresses('fresh.example.net'), $databaseHost);
                self::fail($case . ' was saved.');
            } catch (\InvalidArgumentException $error) {
                self::assertSame($message, $error->getMessage(), $case);
            }
        }
        self::assertSame($before, $this->database->fetchAllAssociative('SELECT * FROM poller ORDER BY id'));
    }

    public function testNoCandidateAddressesMatchNoOtherCollector(): void
    {
        $change = $this->change(1, ['hostname' => 'main.example.net']);
        $this->editor->save(7, 1, $change, $this->revision(1), new CollectorAddresses([], []), null);
        self::assertSame('main.example.net', $this->database->fetchOne('SELECT hostname FROM poller WHERE id = 1'));
    }

    public function testAnUnknownOperationOrAVanishedCollectorChangesNothing(): void
    {
        $before = $this->database->fetchAllAssociative('SELECT * FROM poller ORDER BY id');
        foreach ([['rename', [2], [2 => $this->revision(2)], DbalCollectorEditor::INVALID], ['delete', [2, 9], [2 => $this->revision(2), 9 => $this->revision(2)], DbalCollectorEditor::MISSING]] as [$operation, $ids, $revisions, $message]) {
            try {
                $this->editor->apply(7, $operation, $ids, $revisions);
                self::fail($operation . ' was applied.');
            } catch (\InvalidArgumentException $error) {
                self::assertSame($message, $error->getMessage());
            }
        }
        self::assertSame($before, $this->database->fetchAllAssociative('SELECT * FROM poller ORDER BY id'));
        self::assertSame([], $this->logged);
    }

    public function testTimeZonesMatchTheTermUpToTheAutocompleteRowCount(): void
    {
        $this->database->executeStatement("ATTACH DATABASE ':memory:' AS mysql");
        $this->database->executeStatement('CREATE TABLE mysql.time_zone_name (Name TEXT PRIMARY KEY, Time_zone_id INT)');
        $this->database->executeStatement("INSERT INTO mysql.time_zone_name VALUES ('Europe/Paris', 1), ('Europe/Berlin', 2), ('America/New_York', 3), ('Europe/Rome', 4)");
        // autocomplete_rows unset: up to 30 names.
        self::assertSame(['Europe/Berlin', 'Europe/Paris', 'Europe/Rome'], $this->editor->timezones('Europe'));
        $this->database->executeStatement("INSERT INTO settings (name, value) VALUES ('autocomplete_rows', '2')");
        self::assertSame(['Europe/Berlin', 'Europe/Paris'], $this->editor->timezones('Europe'));
        // The editor's own list asks for its limit, capped at TIMEZONE_LIMIT.
        self::assertSame(['America/New_York', 'Europe/Berlin', 'Europe/Paris', 'Europe/Rome'], $this->editor->timezones('', 5000));
        self::assertSame(['America/New_York'], $this->editor->timezones('', 0));
        self::assertSame([], $this->editor->timezones('Asia'));
    }

    public function testAChangeMustNameExactlyTheColumnsItsCollectorSaves(): void
    {
        $common = ['name' => 'Edge', 'hostname' => 'edge.example.net', 'timezone' => '', 'notes' => '', 'processes' => 1, 'threads' => 1];
        foreach ([
            'a common column missing' => [array_diff_key($common, ['notes' => 1]), null],
            'an unknown column' => [$common + ['disabled' => 'on'], null],
            'a password longer than poller.dbpass' => [$common, str_repeat('p', CollectorChange::PASSWORD_LENGTH + 1)],
        ] as $case => [$settings, $password]) {
            try {
                new CollectorChange($settings, $password);
                self::fail($case . ' was accepted.');
            } catch (\InvalidArgumentException $error) {
                self::assertSame('Invalid Data Collector settings.', $error->getMessage(), $case);
            }
        }
        $longest = new CollectorChange($common + ['dbhost' => 'db.example.net'], str_repeat('p', CollectorChange::PASSWORD_LENGTH));
        self::assertSame(str_repeat('p', CollectorChange::PASSWORD_LENGTH), $longest->columns()['dbpass']);
    }

    public function testARevisionCoversOnlyScalarColumns(): void
    {
        $row = $this->database->fetchAssociative('SELECT * FROM poller WHERE id = 2') ?: [];
        self::assertSame($this->revision(2), CollectorRecord::revisionOf($row, self::KEY));
        $this->expectExceptionObject(new \UnexpectedValueException('The Data Collector row is incomplete.'));
        CollectorRecord::revisionOf(['notes' => ['not', 'scalar']] + $row, self::KEY);
    }

    public function testANonNumericColumnIsAnErrorNotAZero(): void
    {
        $this->database->executeStatement("UPDATE poller SET processes = 'many' WHERE id = 2");
        $this->expectExceptionObject(new \UnexpectedValueException('The poller table returned an unexpected row.'));
        $this->editor->find(2);
    }

    /** @param array<string, string> $settings */
    private function save(int $id, array $settings, ?string $password): void
    {
        $change = $this->change($id, $settings, $password);
        $dbhost = $change->isRemote() ? $this->addresses((string) $change->settings['dbhost']) : null;
        $this->editor->save(7, $id, $change, $this->revision($id), $this->addresses((string) $change->settings['hostname']), $dbhost);
    }

    /** @param array<string, string> $settings */
    private function change(int $id, array $settings, ?string $password = null): CollectorChange
    {
        $row = $this->database->fetchAssociative('SELECT * FROM poller WHERE id = ?', [$id]) ?: [];
        $columns = $id === 1 ? CollectorChange::COMMON : [...CollectorChange::COMMON, ...CollectorChange::REMOTE];
        $current = [];
        foreach ($columns as $column) {
            $current[$column] = is_int($row[$column]) ? $row[$column] : (string) $row[$column];
        }
        return new CollectorChange($settings + $current, $password);
    }

    private function addresses(string $host): CollectorAddresses
    {
        // No resolver: names stay unresolved, as on a host without DNS.
        return CollectorAddresses::of($host, static fn(string $name): string => $name, static fn(string $name): string => $name, static fn(): array => []);
    }

    private function revision(int $id): string
    {
        return CollectorRecord::revisionOf($this->database->fetchAssociative('SELECT id, disabled, name, hostname, timezone, notes, processes, threads, sync_interval, dbdefault, dbhost, dbuser, dbpass, dbport, dbretries, dbssl, dbsslkey, dbsslcert, dbsslca FROM poller WHERE id = ?', [$id]) ?: [], self::KEY);
    }
}
