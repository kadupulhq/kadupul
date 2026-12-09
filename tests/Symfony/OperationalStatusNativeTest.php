<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Kadupul\Navigation\Contract\Administration\ListFilters;
use Kadupul\Navigation\Contract\OperationalView;
use Kadupul\Navigation\Infrastructure\Persistence\DbalOperationalStatus;
use Kadupul\Navigation\Contract\Management\CatalogPage;
use Kadupul\Navigation\Contract\Management\CatalogParentNotFound;
use Kadupul\Navigation\Contract\Management\CatalogScreen;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class OperationalStatusNativeTest extends TestCase
{
    private const array TABLES = ['automation_networks', 'automation_ips', 'automation_processes', 'poller', 'poller_time', 'poller_command'];
    private ?\PDO $admin = null;
    private string $schema = '';
    private Connection $database;
    private DbalOperationalStatus $details;
    private int $queries = 0;

    protected function setUp(): void
    {
        $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
        if (!$dsn) {
            self::markTestSkipped('KADUPUL_TEST_MYSQL_DSN is required for native management contracts.');
        }
        $user = getenv('KADUPUL_TEST_MYSQL_ADMIN_USER') ?: (getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root');
        $password = getenv('KADUPUL_TEST_MYSQL_ADMIN_PASSWORD') ?: (getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: '');
        $this->admin = new \PDO($dsn, $user, $password, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $this->schema = 'management_test_' . bin2hex(random_bytes(8));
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
        $configuration = new \Doctrine\DBAL\Configuration();
        $logger = new class (function (): void {
            $this->queries++;
        }) extends \Psr\Log\AbstractLogger {
            public function __construct(private readonly \Closure $record) {}
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                if ($level === 'debug') {
                    ($this->record)();
                }
            }
        };
        $configuration->setMiddlewares([new \Doctrine\DBAL\Logging\Middleware($logger)]);
        $this->database = DriverManager::getConnection(['driver' => 'pdo_mysql', 'host' => $options['host'] ?? '127.0.0.1', 'port' => (int) ($options['port'] ?? 3306), 'dbname' => $this->schema, 'user' => $user, 'password' => $password, 'charset' => 'utf8mb4'], $configuration);
        $this->database->executeStatement("SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION'");
        $this->details = new DbalOperationalStatus($this->database);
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

    private function seed(): void
    {
        foreach ([4, 5] as $id) {
            $this->database->insert('poller', ['id' => $id, 'name' => '0', 'dbuser' => 'private-canary', 'dbpass' => 'private-canary', 'notes' => 'private-canary', 'total_time' => 12.5, 'max_time' => null, 'min_time' => 0, 'avg_time' => 7.25, 'total_polls' => 19, 'snmp' => 21, 'script' => 22, 'server' => 23, 'requires_sync' => 'on', 'sync_interval' => 7200, 'last_sync' => '2026-10-27 10:00:00']);
            $this->database->insert('automation_networks', ['id' => $id, 'name' => '0', 'poller_id' => $id, 'notification_enabled' => 'on', 'notification_email' => 'to@example.invalid', 'notification_fromname' => '<Sender>', 'notification_fromemail' => 'from@example.invalid', 'total_ips' => 100, 'up_hosts' => 8, 'snmp_hosts' => 6, 'last_runtime' => 12.5, 'last_status' => 'completed']);
            $this->database->insert('automation_ips', ['ip_address' => '192.0.2.' . $id, 'hostname' => 'scan-' . $id, 'network_id' => $id, 'pid' => 77, 'thread' => 1, 'status' => 0]);
            // Same PID in different networks is valid under the actual composite key.
            $this->database->insert('automation_processes', ['pid' => 77, 'network_id' => $id, 'poller_id' => $id, 'task' => 'scan', 'status' => 'done', 'command' => 'private-canary', 'up_hosts' => 3, 'snmp_hosts' => 2]);
            $this->database->insert('poller_time', ['id' => $id + 3, 'poller_id' => $id, 'pid' => 99, 'start_time' => '2026-10-27 10:00:00', 'end_time' => '2026-10-27 10:00:20']);
            foreach (['private-command-alpha', 'private-command-beta'] as $command) {
                $this->database->insert('poller_command', ['poller_id' => $id, 'action' => 0, 'command' => $command, 'time' => '2026-10-27 10:00:00', 'last_updated' => '2026-10-27 10:01:00']);
            }
        }
    }

    public function testAllTenViewsMatchShippedSchemaAndSortWithoutExtraQueries(): void
    {
        $this->seed();
        self::assertCount(10, OperationalView::cases());
        foreach (OperationalView::cases() as $view) {
            foreach (array_keys($view->columns()) as $column) {
                foreach (['ASC', 'DESC'] as $direction) {
                    $this->queries = 0;
                    $page = $this->read($view, ['sort_column' => $column, 'sort_direction' => $direction]);
                    self::assertSame(2, $this->queries, $view->value);
                    self::assertSame('0', $page->parentName);
                    self::assertCount(1, $page->records, $view->value);
                    self::assertEqualsCanonicalizing(array_keys($view->columns()), array_keys($page->records[0]));
                    self::assertStringNotContainsString('private-', json_encode($page->records));
                }
            }
        }
        $notification = $this->read(OperationalView::NetworkNotifications)->records[0];
        self::assertSame(['to@example.invalid', '<Sender>', 'from@example.invalid'], [$notification['email'], $notification['sender_name'], $notification['sender_email']]);
        $result = $this->read(OperationalView::NetworkResult)->records[0];
        self::assertSame([100, 8, 6], array_map('intval', [$result['total_ips'], $result['up_hosts'], $result['snmp_hosts']]));
        self::assertSame(12.5, (float) $result['last_runtime']);
        $stats = $this->read(OperationalView::CollectorStats)->records[0];
        self::assertNull($stats['max_time']);
        self::assertSame(0.0, (float) $stats['min_time']);
        self::assertSame([19, 21, 22, 23], array_map('intval', [$stats['total_polls'], $stats['snmp'], $stats['script'], $stats['server']]));
        $sync = $this->read(OperationalView::CollectorSync)->records[0];
        self::assertSame('on', $sync['requires_sync']);
        self::assertSame('2026-10-27 10:00:00', $sync['last_sync']);
        self::assertSame(7200, (int) $sync['sync_interval']);
        $timing = $this->read(OperationalView::CollectorTimings)->records[0];
        self::assertSame(['2026-10-27 10:00:00', '2026-10-27 10:00:20'], [$timing['name'], $timing['ended']]);
    }

    public function testQueuesAreReadOnlyAndCommandContentsCannotInfluenceSearch(): void
    {
        $this->seed();
        $row = $this->read(OperationalView::CollectorCommands)->records[0];
        self::assertSame(0, (int) $row['id']);
        self::assertSame('0', $row['name']);
        self::assertSame(2, (int) $row['queued_rows']);
        self::assertSame('2026-10-27 10:00:00', $row['first_queued']);
        self::assertSame('2026-10-27 10:01:00', $row['last_updated']);
        self::assertSame([], $this->read(OperationalView::CollectorCommands, ['filter' => 'private-command'])->records);
        self::assertSame([], $this->read(OperationalView::NetworkProcesses, ['filter' => 'private-canary'])->records);
        self::assertSame('done', $this->read(OperationalView::NetworkProcesses)->records[0]['status']);
        self::assertSame('done', $this->database->fetchOne('SELECT status FROM automation_processes WHERE network_id = 4 AND pid = 77'));
        self::assertSame(4, (int) $this->database->fetchOne('SELECT COUNT(*) FROM poller_command'));
        self::assertSame(2, (int) $this->database->fetchOne('SELECT COUNT(*) FROM automation_ips'));
        self::assertSame(2, (int) $this->database->fetchOne('SELECT COUNT(*) FROM automation_processes'));
        self::assertSame('on', $this->database->fetchOne('SELECT requires_sync FROM poller WHERE id = 4'));
    }

    public function testCollectorProcessPagesRetainCompositePidAndNetworkIdentity(): void
    {
        $this->seed();
        foreach (range(20, 144) as $network) {
            $this->database->insert('automation_processes', ['pid' => 77, 'network_id' => $network, 'poller_id' => 4, 'task' => 'scan']);
        }
        $first = $this->read(OperationalView::CollectorDiscovery, ['rows' => '10'])->records;
        $next = $this->read(OperationalView::CollectorDiscovery, ['rows' => '10', 'page' => '2'])->records;
        self::assertCount(11, $first);
        self::assertCount(11, $next);
        self::assertSame([], array_intersect(array_column(array_slice($first, 0, 10), 'network_id'), array_column(array_slice($next, 0, 10), 'network_id')));
        self::assertCount(101, $this->read(OperationalView::CollectorDiscovery, ['rows' => '100'])->records);
        self::assertCount(26, $this->read(OperationalView::CollectorDiscovery, ['rows' => '100', 'page' => '2'])->records);
        self::assertSame([], $this->read(OperationalView::CollectorDiscovery, ['page' => '99999'])->records);
        $network = $this->read(OperationalView::NetworkProcesses)->records;
        self::assertCount(1, $network);
        self::assertSame(4, (int) $network[0]['network_id']);
        $this->database->insert('automation_networks', ['id' => 19, 'name' => 'second-assigned-network', 'poller_id' => 4]);
        $this->database->insert('automation_networks', ['id' => 18, 'name' => 'other-collector-network', 'poller_id' => 5]);
        $assigned = $this->read(OperationalView::CollectorNetworks)->records;
        self::assertEqualsCanonicalizing([4, 19], array_map('intval', array_column($assigned, 'id')));

        $large = '18446744073709551614';
        $this->database->insert('poller_time', ['id' => $large, 'pid' => 88, 'poller_id' => 4, 'start_time' => '2026-10-28 10:00:00']);
        self::assertSame($large, (string) $this->read(OperationalView::CollectorTimings, ['filter' => '2026-10-28'])->records[0]['id']);
    }

    public function testNullableQueueNamesStatusesAndZeroTimesKeepTheirStoredMeanings(): void
    {
        $this->seed();
        $this->database->insert('automation_ips', ['ip_address' => '192.0.2.100', 'hostname' => null, 'network_id' => 4, 'pid' => null, 'thread' => null, 'status' => null]);
        $this->database->insert('automation_ips', ['ip_address' => '192.0.2.101', 'hostname' => '', 'network_id' => 4]);
        $rows = $this->read(OperationalView::NetworkQueue, ['filter' => '192.0.2.10'])->records;
        self::assertCount(2, $rows);
        self::assertSame(['192.0.2.100', '192.0.2.101'], array_column($rows, 'name'));
        self::assertNull($rows[0]['process_id']);
        self::assertNull($rows[0]['thread_id']);
        self::assertNull($rows[0]['status']);
        self::assertSame('0000-00-00 00:00:00', $this->read(OperationalView::NetworkResult)->records[0]['last_started']);
        self::assertSame([], $this->read(OperationalView::NetworkNotifications, ['filter' => 'absent'])->records);
    }

    public function testMissingParentEmptyQueueAndUnavailableBackendRemainDistinct(): void
    {
        foreach (OperationalView::cases() as $view) {
            $this->queries = 0;
            try {
                $this->read($view);
                self::fail('Missing owner accepted');
            } catch (CatalogParentNotFound) {
                self::assertSame(1, $this->queries);
            }
        }
        $this->seed();
        $this->database->executeStatement('DELETE FROM automation_ips WHERE network_id = 4');
        self::assertSame([], $this->read(OperationalView::NetworkQueue)->records);
        $this->database->executeStatement('DROP TABLE automation_ips');
        $this->expectException(\Doctrine\DBAL\Exception::class);
        $this->read(OperationalView::NetworkQueue);
    }

    private function read(OperationalView $view, array $query = []): CatalogPage
    {
        return $this->details->read($view, ListFilters::fromColumns($view->columns(), $query), 4);
    }
}
