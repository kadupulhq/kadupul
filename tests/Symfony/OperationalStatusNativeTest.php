<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\OperationalStatusNative;

use Doctrine\DBAL\DriverManager;
use Kadupul\Navigation\Contract\Administration\ListFilters;
use Kadupul\Navigation\Contract\Management\CatalogPage;
use Kadupul\Navigation\Contract\Management\CatalogParentNotFound;
use Kadupul\Navigation\Contract\OperationalView;
use Kadupul\Navigation\Infrastructure\Persistence\DbalOperationalStatus;

const TABLES = ['automation_networks', 'automation_ips', 'automation_processes', 'poller', 'poller_time', 'poller_command'];

beforeEach(function (): void {
    $this->admin = null;
    $this->schema = '';
    $this->queries = 0;
    $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
    if (!$dsn) {
        $this->markTestSkipped('KADUPUL_TEST_MYSQL_DSN is required for native management contracts.');
    }
    $user = getenv('KADUPUL_TEST_MYSQL_ADMIN_USER') ?: (getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root');
    $password = getenv('KADUPUL_TEST_MYSQL_ADMIN_PASSWORD') ?: (getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: '');
    $this->admin = new \PDO($dsn, $user, $password, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    $this->schema = 'management_test_' . bin2hex(random_bytes(8));
    $this->admin->exec('CREATE DATABASE `' . $this->schema . '` CHARACTER SET utf8mb4');
    $this->admin->exec('USE `' . $this->schema . '`');
    $this->admin->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION'");
    $schema = file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
    expect($schema)->toBeString();
    foreach (TABLES as $table) {
        expect(preg_match('/CREATE TABLE `?' . $table . '`?\s*\([^;]*;/s', $schema, $match))->toBe(1, $table);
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
});

afterEach(function (): void {
    if (isset($this->database)) {
        $this->database->close();
    }
    if ($this->admin !== null && $this->schema !== '') {
        $this->admin->exec('DROP DATABASE IF EXISTS `' . $this->schema . '`');
    }
});

function seed(): void
{
    foreach ([4, 5] as $id) {
        test()->database->insert('poller', ['id' => $id, 'name' => '0', 'dbuser' => 'private-canary', 'dbpass' => 'private-canary', 'notes' => 'private-canary', 'total_time' => 12.5, 'max_time' => null, 'min_time' => 0, 'avg_time' => 7.25, 'total_polls' => 19, 'snmp' => 21, 'script' => 22, 'server' => 23, 'requires_sync' => 'on', 'sync_interval' => 7200, 'last_sync' => '2026-10-27 10:00:00']);
        test()->database->insert('automation_networks', ['id' => $id, 'name' => '0', 'poller_id' => $id, 'notification_enabled' => 'on', 'notification_email' => 'to@example.invalid', 'notification_fromname' => '<Sender>', 'notification_fromemail' => 'from@example.invalid', 'total_ips' => 100, 'up_hosts' => 8, 'snmp_hosts' => 6, 'last_runtime' => 12.5, 'last_status' => 'completed']);
        test()->database->insert('automation_ips', ['ip_address' => '192.0.2.' . $id, 'hostname' => 'scan-' . $id, 'network_id' => $id, 'pid' => 77, 'thread' => 1, 'status' => 0]);
        // Same PID in different networks is valid under the actual composite key.
        test()->database->insert('automation_processes', ['pid' => 77, 'network_id' => $id, 'poller_id' => $id, 'task' => 'scan', 'status' => 'done', 'command' => 'private-canary', 'up_hosts' => 3, 'snmp_hosts' => 2]);
        test()->database->insert('poller_time', ['id' => $id + 3, 'poller_id' => $id, 'pid' => 99, 'start_time' => '2026-10-27 10:00:00', 'end_time' => '2026-10-27 10:00:20']);
        foreach (['private-command-alpha', 'private-command-beta'] as $command) {
            test()->database->insert('poller_command', ['poller_id' => $id, 'action' => 0, 'command' => $command, 'time' => '2026-10-27 10:00:00', 'last_updated' => '2026-10-27 10:01:00']);
        }
    }
}

test('all ten views match shipped schema and sort without extra queries', function (): void {
    seed();
    expect(OperationalView::cases())->toHaveCount(10);
    foreach (OperationalView::cases() as $view) {
        foreach (array_keys($view->columns()) as $column) {
            foreach (['ASC', 'DESC'] as $direction) {
                $this->queries = 0;
                $page = read($view, ['sort_column' => $column, 'sort_direction' => $direction]);
                expect($this->queries)->toBe(2, $view->value)
                    ->and($page->parentName)->toBe('0')
                    ->and($page->records)->toHaveCount(1, $view->value)
                    ->and(array_keys($page->records[0]))->toEqualCanonicalizing(array_keys($view->columns()))
                    ->and(json_encode($page->records))->not->toContain('private-');
            }
        }
    }
    $notification = read(OperationalView::NetworkNotifications)->records[0];
    expect([$notification['email'], $notification['sender_name'], $notification['sender_email']])->toBe(['to@example.invalid', '<Sender>', 'from@example.invalid']);
    $result = read(OperationalView::NetworkResult)->records[0];
    expect(array_map('intval', [$result['total_ips'], $result['up_hosts'], $result['snmp_hosts']]))->toBe([100, 8, 6])
        ->and((float) $result['last_runtime'])->toBe(12.5);
    $stats = read(OperationalView::CollectorStats)->records[0];
    expect($stats['max_time'])->toBeNull()
        ->and((float) $stats['min_time'])->toBe(0.0)
        ->and(array_map('intval', [$stats['total_polls'], $stats['snmp'], $stats['script'], $stats['server']]))->toBe([19, 21, 22, 23]);
    $sync = read(OperationalView::CollectorSync)->records[0];
    expect($sync['requires_sync'])->toBe('on')
        ->and($sync['last_sync'])->toBe('2026-10-27 10:00:00')
        ->and((int) $sync['sync_interval'])->toBe(7200);
    $timing = read(OperationalView::CollectorTimings)->records[0];
    expect([$timing['name'], $timing['ended']])->toBe(['2026-10-27 10:00:00', '2026-10-27 10:00:20']);
});

test('queues are read only and command contents cannot influence search', function (): void {
    seed();
    $row = read(OperationalView::CollectorCommands)->records[0];
    expect((int) $row['id'])->toBe(0)
        ->and($row['name'])->toBe('0')
        ->and((int) $row['queued_rows'])->toBe(2)
        ->and($row['first_queued'])->toBe('2026-10-27 10:00:00')
        ->and($row['last_updated'])->toBe('2026-10-27 10:01:00')
        ->and(read(OperationalView::CollectorCommands, ['filter' => 'private-command'])->records)->toBe([])
        ->and(read(OperationalView::NetworkProcesses, ['filter' => 'private-canary'])->records)->toBe([])
        ->and(read(OperationalView::NetworkProcesses)->records[0]['status'])->toBe('done');
    expect($this->database->fetchOne('SELECT status FROM automation_processes WHERE network_id = 4 AND pid = 77'))->toBe('done')
        ->and((int) $this->database->fetchOne('SELECT COUNT(*) FROM poller_command'))->toBe(4)
        ->and((int) $this->database->fetchOne('SELECT COUNT(*) FROM automation_ips'))->toBe(2)
        ->and((int) $this->database->fetchOne('SELECT COUNT(*) FROM automation_processes'))->toBe(2)
        ->and($this->database->fetchOne('SELECT requires_sync FROM poller WHERE id = 4'))->toBe('on');
});

test('collector process pages retain composite pid and network identity', function (): void {
    seed();
    foreach (range(20, 144) as $network) {
        $this->database->insert('automation_processes', ['pid' => 77, 'network_id' => $network, 'poller_id' => 4, 'task' => 'scan']);
    }
    $first = read(OperationalView::CollectorDiscovery, ['rows' => '10'])->records;
    $next = read(OperationalView::CollectorDiscovery, ['rows' => '10', 'page' => '2'])->records;
    expect($first)->toHaveCount(11)
        ->and($next)->toHaveCount(11)
        ->and(array_intersect(array_column(array_slice($first, 0, 10), 'network_id'), array_column(array_slice($next, 0, 10), 'network_id')))->toBe([])
        ->and(read(OperationalView::CollectorDiscovery, ['rows' => '100'])->records)->toHaveCount(101)
        ->and(read(OperationalView::CollectorDiscovery, ['rows' => '100', 'page' => '2'])->records)->toHaveCount(26)
        ->and(read(OperationalView::CollectorDiscovery, ['page' => '99999'])->records)->toBe([]);
    $network = read(OperationalView::NetworkProcesses)->records;
    expect($network)->toHaveCount(1)
        ->and((int) $network[0]['network_id'])->toBe(4);
    $this->database->insert('automation_networks', ['id' => 19, 'name' => 'second-assigned-network', 'poller_id' => 4]);
    $this->database->insert('automation_networks', ['id' => 18, 'name' => 'other-collector-network', 'poller_id' => 5]);
    $assigned = read(OperationalView::CollectorNetworks)->records;
    expect(array_map('intval', array_column($assigned, 'id')))->toEqualCanonicalizing([4, 19]);

    $large = '18446744073709551614';
    $this->database->insert('poller_time', ['id' => $large, 'pid' => 88, 'poller_id' => 4, 'start_time' => '2026-10-28 10:00:00']);
    expect((string) read(OperationalView::CollectorTimings, ['filter' => '2026-10-28'])->records[0]['id'])->toBe($large);
});

test('nullable queue names statuses and zero times keep their stored meanings', function (): void {
    seed();
    $this->database->insert('automation_ips', ['ip_address' => '192.0.2.100', 'hostname' => null, 'network_id' => 4, 'pid' => null, 'thread' => null, 'status' => null]);
    $this->database->insert('automation_ips', ['ip_address' => '192.0.2.101', 'hostname' => '', 'network_id' => 4]);
    $rows = read(OperationalView::NetworkQueue, ['filter' => '192.0.2.10'])->records;
    expect($rows)->toHaveCount(2)
        ->and(array_column($rows, 'name'))->toBe(['192.0.2.100', '192.0.2.101'])
        ->and($rows[0]['process_id'])->toBeNull()
        ->and($rows[0]['thread_id'])->toBeNull()
        ->and($rows[0]['status'])->toBeNull()
        ->and(read(OperationalView::NetworkResult)->records[0]['last_started'])->toBe('0000-00-00 00:00:00')
        ->and(read(OperationalView::NetworkNotifications, ['filter' => 'absent'])->records)->toBe([]);
});

test('missing parent empty queue and unavailable backend remain distinct', function (): void {
    foreach (OperationalView::cases() as $view) {
        $this->queries = 0;
        try {
            read($view);
            $this->fail('Missing owner accepted');
        } catch (CatalogParentNotFound) {
            expect($this->queries)->toBe(1);
        }
    }
    seed();
    $this->database->executeStatement('DELETE FROM automation_ips WHERE network_id = 4');
    expect(read(OperationalView::NetworkQueue)->records)->toBe([]);
    $this->database->executeStatement('DROP TABLE automation_ips');
    $this->expectException(\Doctrine\DBAL\Exception::class);
    read(OperationalView::NetworkQueue);
});

function read(OperationalView $view, array $query = []): CatalogPage
{
    return test()->details->read($view, ListFilters::fromColumns($view->columns(), $query), 4);
}
