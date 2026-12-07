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
