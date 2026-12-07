<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Kadupul\Graphing\Application\Query\DataSourceDebugAccessDenied;
use Kadupul\Graphing\Domain\DataSourceDebug\DebugFilters;
use Kadupul\Graphing\Domain\DataSourceDebug\DebugStatus;
use Kadupul\Graphing\Domain\ManagedObjectKind;
use Kadupul\Graphing\Domain\ManagedObjects;
use Kadupul\Graphing\Infrastructure\Persistence\DbalDataSourceDebugStore;
use Kadupul\Graphing\Infrastructure\Persistence\DbalManagedObjectScope;
use Kadupul\Graphing\Infrastructure\Persistence\ManagementGraphScope;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Infrastructure\Persistence\DbalManagementVisibility;
use Kadupul\Platform\Contract\LegacyConfiguration;
use PHPUnit\Framework\TestCase;

/**
 * The Troubleshooter store and the managed object scope on the cacti.sql
 * schema: the debug scope needs a permitted device, every write rechecks
 * the account and refuses a selection whole, and Purge keeps other
 * accounts' checks unless the account may manage every device.
 */
final class DataSourceDebugStoreDatabaseTest extends TestCase
{
    private const array TABLES = ['settings', 'sites', 'user_auth', 'user_auth_perms', 'user_auth_realm', 'user_auth_group', 'user_auth_group_members', 'user_auth_group_perms', 'user_auth_group_realm', 'host', 'graph_local', 'data_local', 'data_template', 'data_template_data', 'data_source_profiles', 'data_debug'];

    private ?\PDO $admin = null;
    private string $schema = '';
    private Connection $database;
    private DbalDataSourceDebugStore $store;
    private ?Actor $actor;
    private int $collector = 1;
    private ConsoleAccess $console;
    private LegacyConfiguration $configuration;
    private AuditTrail $audit;
    /** @var array<string, mixed> */
    private array $connection = [];

    /** @var list<array{string, string, string}> */
    private array $events = [];

    protected function setUp(): void
    {
        $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
        if (!$dsn) {
            self::markTestSkipped('KADUPUL_TEST_MYSQL_DSN is required for database contracts.');
        }
        $user = getenv('KADUPUL_TEST_MYSQL_ADMIN_USER') ?: (getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root');
        $password = getenv('KADUPUL_TEST_MYSQL_ADMIN_PASSWORD') ?: (getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: '');
        $this->admin = new \PDO($dsn, $user, $password, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $this->schema = 'debug_store_' . bin2hex(random_bytes(8));
        $this->admin->exec('CREATE DATABASE `' . $this->schema . '` CHARACTER SET utf8mb4');
        $this->admin->exec('USE `' . $this->schema . '`');
        $this->admin->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION'");
        $schema = file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
        self::assertIsString($schema);
        foreach (self::TABLES as $table) {
            self::assertSame(1, preg_match('/CREATE TABLE `?' . $table . '`?\s*\([^;]*;/s', $schema, $match), $table);
            $this->admin->exec($match[0]);
        }
        preg_match_all('/(\w+)=([^;]*)/', substr($dsn, 6), $pairs, PREG_SET_ORDER);
        $options = array_column($pairs, 2, 1);
        $this->connection = ['driver' => 'pdo_mysql', 'host' => $options['host'] ?? '127.0.0.1', 'port' => (int) ($options['port'] ?? 3306), 'dbname' => $this->schema, 'user' => $user, 'password' => $password, 'charset' => 'utf8mb4'];
        $this->database = DriverManager::getConnection($this->connection);
        $this->database->executeStatement("SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION'");
        $this->database->executeStatement("INSERT INTO settings (name, value) VALUES ('auth_method', '1'), ('graph_auth_method', '3'), ('num_rows_table', '25'), ('path_rrdtool', '/usr/bin/rrdtool')");
        $this->database->executeStatement("INSERT INTO sites (id, name) VALUES (1, 'Main <b>')");
        // Operator 42 may manage devices 1 and 3; 43 may manage every device.
        $this->database->executeStatement("INSERT INTO user_auth (id, username, enabled, policy_graphs, policy_hosts, policy_graph_templates) VALUES (42, 'operator', 'on', 2, 2, 2), (43, 'admin', 'on', 1, 1, 1)");
        $this->database->executeStatement('INSERT INTO user_auth_perms (user_id, item_id, type) VALUES (42, 1, 3), (42, 3, 3)');
        $this->database->executeStatement('INSERT INTO user_auth_realm (realm_id, user_id) VALUES (8, 42), (15, 42), (8, 43), (15, 43)');
        $this->database->executeStatement("INSERT INTO host (id, site_id, description, hostname) VALUES (1, 1, 'Visible', 'one.test'), (2, 0, 'Forbidden', 'two.test'), (3, 0, 'Third', 'three.test')");
        $this->database->executeStatement('INSERT INTO data_local (id, host_id, data_template_id) VALUES (1001, 1, 50), (1002, 2, 50), (1003, 3, 50), (1004, 0, 50)');
        $this->database->executeStatement("INSERT INTO data_template (id, name) VALUES (50, 'Interface')");
        $this->database->executeStatement("INSERT INTO data_template_data (local_data_id, data_template_id, name_cache, active, rrd_step, data_source_path) VALUES (0, 50, 'Template', 'on', 300, ''), (1001, 50, 'Visible traffic', 'on', 300, '<path_rra>/one_traffic_1001.rrd'), (1002, 50, 'Forbidden traffic', 'on', 300, ''), (1003, 50, 'Third load', '', 300, ''), (1004, 50, 'No device', 'on', 300, '')");
        $this->actor = new Actor(42, 'operator');
        $console = $this->createMock(ConsoleAccess::class);
        $console->method('consoleActor')->willReturnCallback(fn(): ?Actor => $this->actor);
        $configuration = $this->createMock(LegacyConfiguration::class);
        $configuration->method('values')->willReturnCallback(fn(): array => ['collector_id' => $this->collector, 'root' => '/srv/kadupul']);
        $scope = new ManagementGraphScope(new DbalManagementVisibility($this->database));
        $audit = $this->createMock(AuditTrail::class);
        $audit->method('record')->willReturnCallback(function (AuditEvent $event): void {
            $this->events[] = [$event->action, $event->targetId, $event->outcome];
        });
        [$this->console, $this->configuration, $this->audit] = [$console, $configuration, $audit];
        $this->store = new DbalDataSourceDebugStore($this->database, $scope, $console, $configuration, $audit, static fn(): string => 'www-data');
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->close();
        }
        if ($this->admin !== null && $this->schema !== '') {
            $this->admin->exec('DROP DATABASE IF EXISTS `' . $this->schema . '`');
        }
    }

    public function testTheListShowsOnlyDataSourcesOnPermittedDevicesAndBindsEveryFilter(): void
    {
        $page = $this->store->list(42, DebugFilters::fromQuery([], 25));
        self::assertSame([1003, 1001], array_map(static fn($check): int => $check->dataSourceId, $page->checks));
        self::assertSame(2, $page->total);
        self::assertSame([3 => 'Third (three.test)', 1 => 'Visible (one.test)'], $page->devices);
        self::assertSame([1 => 'Main <b>'], $page->sites);
        self::assertSame(25, $this->store->defaultRows());

        self::assertSame([], $this->ids(['rfilter' => "traffic' OR '1'='1"]));
        // As db_qstr_rlike() did, alternation and braces are removed before the pattern is bound.
        self::assertSame([1001], $this->ids(['rfilter' => 'Vis|i{b}le']));
        self::assertSame([1001], $this->ids(['rfilter' => '^1001$']));
        self::assertSame([1003], $this->ids(['status' => '2']));
        self::assertSame([1001], $this->ids(['site_id' => '1']));
        self::assertSame([1003], $this->ids(['site_id' => '0']));
        self::assertSame([], $this->ids(['host_id' => '2']));
        self::assertNull($this->store->list(42, DebugFilters::fromQuery(['host_id' => '2'], 25))->deviceName);
        self::assertSame('Visible (one.test)', $this->store->list(42, DebugFilters::fromQuery(['host_id' => '1'], 25))->deviceName);
        self::assertSame([], $this->ids(['debug' => '1']));
        self::assertSame([1001, 1003], $this->ids(['debug' => '0']));
    }

    public function testStartingAndDeletingRecheckTheWholeSelection(): void
    {
        self::assertSame(1, $this->store->start(42, [1001]));
        $row = $this->database->fetchAssociative('SELECT started, done, `user`, info, issue FROM data_debug WHERE datasource = 1001');
        self::assertIsArray($row);
        self::assertSame(['0', '42', ''], [(string) $row['done'], (string) $row['user'], (string) $row['issue']]);
        self::assertSame('www-data', unserialize((string) $row['info'], ['allowed_classes' => false])['runas_website']);
        self::assertSame([1001], $this->ids(['debug' => '1']));
        $report = $this->store->report(42, 1001);
        self::assertNotNull($report);
        self::assertSame(DebugStatus::Analysis, $report->status, "an empty issue is the legacy analysis state");
        self::assertSame('/srv/kadupul/rra/one_traffic_1001.rrd', $report->path);
        self::assertNull($this->store->report(42, 1002));
        self::assertNull($this->store->report(42, 1004));

        // One data source outside the account's devices refuses the selection whole.
        foreach ([[1001, 1002], [1001, 1004], [1001, 9999]] as $selection) {
            try {
                $this->store->start(42, $selection);
                self::fail('A selection with a forbidden data source was started.');
            } catch (DataSourceDebugAccessDenied) {
            }
        }
        self::assertSame(1, (int) $this->database->fetchOne('SELECT COUNT(*) FROM data_debug'));
        self::assertSame(1, $this->store->start(42, [1001]), 'a rerun replaces the check');
        self::assertSame(1, (int) $this->database->fetchOne('SELECT COUNT(*) FROM data_debug'));

        $this->expectException(DataSourceDebugAccessDenied::class);
        try {
            $this->store->delete(42, [1001, 1002]);
        } finally {
            self::assertSame(1, (int) $this->database->fetchOne('SELECT COUNT(*) FROM data_debug'));
            self::assertSame(1, $this->store->delete(42, [1001]));
            self::assertSame(0, (int) $this->database->fetchOne('SELECT COUNT(*) FROM data_debug'));
        }
    }

    public function testRunAllStartsOnlyTheFilteredPermittedDataSources(): void
    {
        self::assertSame(2, $this->store->startFiltered(42, DebugFilters::fromQuery([], 25)));
        self::assertSame([1001, 1003], array_map('intval', $this->database->fetchFirstColumn('SELECT datasource FROM data_debug ORDER BY datasource')));
        self::assertSame(1, $this->store->startFiltered(42, DebugFilters::fromQuery(['host_id' => '3'], 25)));
        self::assertSame(0, $this->store->startFiltered(42, DebugFilters::fromQuery(['host_id' => '2'], 25)));
    }

    public function testRunAllStartsOneCheckPerDataSourceWhenChecksRepeat(): void
    {
        $this->database->executeStatement("INSERT INTO data_debug (started, done, `user`, datasource, info, issue) VALUES (1, 1, 43, 1001, '', ''), (2, 1, 43, 1001, '', '')");
        self::assertSame(1, $this->store->startFiltered(42, DebugFilters::fromQuery(['debug' => '1'], 25)));
        self::assertSame(['1001' => 1], array_count_values(array_map('strval', $this->database->fetchFirstColumn('SELECT datasource FROM data_debug'))));
    }

    public function testRepairRunsOnlyAfterTheRecheckAndIsAudited(): void
    {
        $applied = [];
        $apply = static function (int $id) use (&$applied): bool {
            $applied[] = $id;
            return true;
        };
        self::assertTrue($this->store->repair(42, 1001, $apply));
        self::assertSame([1001], $applied);
        self::assertSame([1001], array_map('intval', $this->database->fetchFirstColumn('SELECT datasource FROM data_debug')));
        self::assertContains(['graphing.data_source_debug.repair', '1001', AuditEvent::SUCCEEDED], $this->events);

        $this->database->executeStatement('DELETE FROM data_debug');
        $this->assertDenied(fn() => $this->store->repair(42, 1002, $apply));
        $this->database->executeStatement('DELETE FROM user_auth_realm WHERE user_id = 42 AND realm_id = 15');
        $this->assertDenied(fn() => $this->store->repair(42, 1001, $apply));
        $this->database->executeStatement('INSERT INTO user_auth_realm (realm_id, user_id) VALUES (15, 42)');
        $this->collector = 2;
        try {
            $this->store->repair(42, 1001, $apply);
            self::fail('A remote collector ran a repair.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('primary collector', $error->getMessage());
        }
        self::assertSame([1001], $applied, 'A refused repair reached the RRDfile.');
        // The account passed its recheck, so a data source outside its scope is a refused write, not a denied account.
        self::assertContains(['graphing.data_source_debug.repair', '1002', AuditEvent::FAILED], $this->events);
        self::assertContains(['graphing.data_source_debug.repair', '1001', AuditEvent::DENIED], $this->events);

        $this->collector = 1;
        $failing = static fn(int $id): bool => throw new \RuntimeException('worker');
        try {
            $this->store->repair(42, 1001, $failing);
            self::fail('A failed repair was reported.');
        } catch (\RuntimeException) {
        }
        self::assertSame(0, (int) $this->database->fetchOne('SELECT COUNT(*) FROM data_debug'));
        self::assertContains(['graphing.data_source_debug.repair', '1001', AuditEvent::FAILED], $this->events);
    }

    public function testPurgeKeepsChecksOutsideARestrictedAccountsDevices(): void
    {
        $this->database->executeStatement("INSERT INTO data_debug (started, done, `user`, datasource, info, issue) VALUES (1, 1, 43, 1001, '', ''), (1, 1, 43, 1002, '', ''), (1, 1, 43, 1004, '', ''), (1, 1, 43, 7777, '', '')");
        self::assertSame(1, $this->store->purge(42));
        self::assertSame([1002, 1004, 7777], array_map('intval', $this->database->fetchFirstColumn('SELECT datasource FROM data_debug ORDER BY datasource')));
        $this->actor = new Actor(43, 'admin');
        self::assertSame(3, $this->store->purge(43));
        self::assertSame(0, (int) $this->database->fetchOne('SELECT COUNT(*) FROM data_debug'));
    }

    public function testWritesRefuseAChangedAccountARevokedRealmAndARemoteCollector(): void
    {
        $this->actor = new Actor(43, 'admin');
        $this->assertDenied(fn() => $this->store->start(42, [1001]));
        $this->actor = new Actor(42, 'operator');
        $this->database->executeStatement('DELETE FROM user_auth_realm WHERE user_id = 42 AND realm_id = 15');
        $this->assertDenied(fn() => $this->store->purge(42));
        $this->database->executeStatement('INSERT INTO user_auth_realm (realm_id, user_id) VALUES (15, 42)');
        $this->database->executeStatement("UPDATE user_auth SET enabled = '' WHERE id = 42");
        $this->assertDenied(fn() => $this->store->delete(42, [1001]));
        $this->database->executeStatement("UPDATE user_auth SET enabled = 'on' WHERE id = 42");
        $this->collector = 2;
        try {
            $this->store->start(42, [1001]);
            self::fail('A remote collector wrote Troubleshooter checks.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('primary collector', $error->getMessage());
        }
        self::assertSame(0, (int) $this->database->fetchOne('SELECT COUNT(*) FROM data_debug'));
    }

    public function testTheVoterScopeAdmitsOnlyManagedObjectsOfEachKind(): void
    {
        $scope = new DbalManagedObjectScope($this->database, new ManagementGraphScope(new DbalManagementVisibility($this->database)));
        self::assertSame([1001, 1003], $scope->permitted(42, ManagedObjects::of(ManagedObjectKind::DebugDataSource, [1001, 1002, 1003, 1004, 9999])));
        self::assertSame([1001, 1003, 1004], $scope->permitted(42, ManagedObjects::of(ManagedObjectKind::DataSource, [1001, 1002, 1003, 1004])));
        self::assertSame([1, 3], $scope->permitted(42, ManagedObjects::of(ManagedObjectKind::Device, [1, 2, 3])));
        self::assertSame([1001, 1002, 1003], $scope->permitted(43, ManagedObjects::of(ManagedObjectKind::DebugDataSource, [1001, 1002, 1003, 1004])));
    }

    public function testTheListFiltersByTemplateProfileAndIssueStatus(): void
    {
        $this->database->executeStatement("INSERT INTO data_source_profiles (id, name) VALUES (7, 'Fast')");
        $this->database->executeStatement('UPDATE data_template_data SET data_source_profile_id = 7 WHERE local_data_id = 1001');
        $this->database->executeStatement("INSERT INTO data_template (id, name) VALUES (51, 'Other')");
        $this->database->executeStatement('UPDATE data_template_data SET data_template_id = 51 WHERE local_data_id = 1003');
        $this->database->executeStatement("INSERT INTO data_debug (started, done, `user`, datasource, info, issue) VALUES (1, 1, 43, 1003, '', 'RRDfile missing')");
        self::assertSame([1001], $this->ids(['template_id' => '50']));
        self::assertSame([1003], $this->ids(['template_id' => '51']));
        self::assertSame([1001], $this->ids(['profile' => '7']));
        self::assertSame([1003], $this->ids(['status' => '0']));
        self::assertSame([1001], $this->ids(['status' => '1']));
        self::assertSame([1003], $this->ids(['status' => '2']));
    }

    public function testTheReportShowsMismatchesAndTheTuneCommandsTheRepairWouldRun(): void
    {
        $info = ['rrd_match' => 0, 'rrd_match_array' => [
            'ds' => ['traffic_in' => ['type' => 'GAUGE', 'min' => 5, 'nested' => ['x']], 'ignored' => 'text'],
            'tune' => ['--maximum traffic_in:100', 7],
        ]];
        $this->database->executeStatement("INSERT INTO data_debug (started, done, `user`, datasource, info, issue) VALUES (1, 1, 43, 1001, ?, '')", [serialize($info)]);
        $report = $this->store->report(42, 1001);
        self::assertNotNull($report);
        self::assertSame(['traffic_in' => ['type' => 'GAUGE', 'min' => '5', 'nested' => '']], $report->mismatches);
        self::assertSame(['/usr/bin/rrdtool tune --maximum traffic_in:100'], $report->tuneCommands);
        self::assertTrue($report->repairable);
        // Without a stored rrdtool path the command is looked up on the PATH.
        $this->database->executeStatement("UPDATE settings SET value = '' WHERE name = 'path_rrdtool'");
        self::assertSame(['rrdtool tune --maximum traffic_in:100'], $this->store->report(42, 1001)?->tuneCommands);
    }

    public function testAStoredResultThatIsNotAnArrayReadsAsEmpty(): void
    {
        foreach (['', 'not serialized', serialize('text')] as $stored) {
            $this->database->executeStatement('DELETE FROM data_debug');
            $this->database->executeStatement("INSERT INTO data_debug (started, done, `user`, datasource, info, issue) VALUES (1, 1, 43, 1001, ?, '')", [$stored]);
            self::assertSame([], $this->store->report(42, 1001)?->info, $stored);
        }
    }

    public function testSelectionsAreBoundedBeforeAnythingIsWritten(): void
    {
        foreach ([[], [0], [16777216], ['1001'], [1001 => 1001], range(1, 5001)] as $selection) {
            try {
                $this->store->start(42, $selection);
                self::fail('A malformed selection was started.');
            } catch (\InvalidArgumentException $error) {
                self::assertSame('Invalid Data Source selection.', $error->getMessage());
            }
        }
        self::assertSame(0, (int) $this->database->fetchOne('SELECT COUNT(*) FROM data_debug'));
    }

    public function testDriversThatReturnStringsAreAccepted(): void
    {
        $connection = DriverManager::getConnection($this->connection + ['driverOptions' => [\PDO::ATTR_STRINGIFY_FETCHES => true]]);
        try {
            $store = new DbalDataSourceDebugStore($connection, new ManagementGraphScope(new DbalManagementVisibility($connection)), $this->console, $this->configuration, $this->audit, static fn(): string => 'www-data');
            $store->start(42, [1001]);
            self::assertSame(DebugStatus::Analysis, $store->report(42, 1001)?->status);
            self::assertSame([1001, 1003], array_map(static fn($check): int => $check->dataSourceId, $store->list(42, DebugFilters::fromQuery(['sort_column' => 'local_data_id'], 25))->checks));
        } finally {
            $connection->close();
        }
    }

    public function testColumnsTheSchemaForbidsToBeEmptyAreRefusedRatherThanGuessed(): void
    {
        $this->database->executeStatement("INSERT INTO data_debug (started, done, `user`, datasource, info, issue) VALUES (1, 1, 43, 1001, '', '')");
        $this->database->executeStatement('ALTER TABLE data_debug MODIFY done int unsigned NULL');
        $this->database->executeStatement('UPDATE data_debug SET done = NULL');
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('Unexpected integer column value.');
        $this->store->report(42, 1001);
    }

    public function testATextColumnThatIsNullIsRefusedRatherThanGuessed(): void
    {
        $this->database->executeStatement('ALTER TABLE data_template_data MODIFY name_cache varchar(255) NULL');
        $this->database->executeStatement('UPDATE data_template_data SET name_cache = NULL WHERE local_data_id = 1001');
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('Unexpected text column value.');
        $this->store->report(42, 1001);
    }

    public function testTheVoterScopeRefusesAnIdTheDatabaseShouldNeverReturn(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchFirstColumn')->willReturn(['0x1']);
        $scope = new DbalManagedObjectScope($connection, new ManagementGraphScope(new DbalManagementVisibility($this->database)));
        $this->expectException(\UnexpectedValueException::class);
        $scope->permitted(42, ManagedObjects::of(ManagedObjectKind::DataSource, [1001]));
    }

    /** @param array<string, string> $query */
    private function ids(array $query): array
    {
        return array_map(static fn($check): int => $check->dataSourceId, $this->store->list(42, DebugFilters::fromQuery($query + ['sort_column' => 'local_data_id'], 25))->checks);
    }

    private function assertDenied(\Closure $write): void
    {
        try {
            $write();
            self::fail('The write was not refused.');
        } catch (DataSourceDebugAccessDenied) {
        }
        self::assertSame(0, (int) $this->database->fetchOne('SELECT COUNT(*) FROM data_debug'));
    }
}
