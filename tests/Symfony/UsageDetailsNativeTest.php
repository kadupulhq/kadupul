<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\UsageDetailsNative;

use Doctrine\DBAL\DriverManager;
use Kadupul\Navigation\Contract\Administration\ListFilters;
use Kadupul\Navigation\Contract\Management\CatalogPage;
use Kadupul\Navigation\Contract\Management\CatalogParentNotFound;
use Kadupul\Navigation\Contract\UsageView;
use Kadupul\Navigation\Infrastructure\Persistence\DbalUsageDetails;

const TABLES = ['host_template', 'data_template', 'graph_templates', 'aggregate_graph_templates', 'snmp_query', 'automation_snmp', 'automation_tree_rules', 'graph_tree', 'poller', 'automation_networks', 'host', 'data_local', 'data_template_data', 'graph_local', 'graph_templates_graph', 'aggregate_graphs', 'host_snmp_query', 'graph_tree_items', 'automation_devices'];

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
    $this->details = new DbalUsageDetails($this->database);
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
        foreach (['host_template', 'data_template', 'graph_templates', 'snmp_query', 'automation_snmp', 'graph_tree', 'poller'] as $table) {
            test()->database->insert($table, ['id' => $id, 'name' => '0']);
        }
        test()->database->insert('aggregate_graph_templates', ['id' => $id, 'name' => '0', 'graph_template_id' => $id, 'gprint_prefix' => '', 'graph_type' => 1, 'total' => 0, 'total_type' => 0, 'total_prefix' => '', 'order_type' => 1, 'user_id' => 1]);
        test()->database->insert('automation_networks', ['id' => $id, 'name' => '0', 'snmp_id' => $id]);
        test()->database->insert('automation_tree_rules', ['id' => $id, 'name' => '0', 'tree_id' => $id, 'tree_item_id' => $id === 4 ? 7 : 8]);
        $child = $id === 4 ? 7 : 8;
        test()->database->insert('host', ['id' => $child, 'description' => 'child-' . $child, 'hostname' => 'host.invalid', 'host_template_id' => $id, 'poller_id' => $id, 'snmp_community' => 'private-canary', 'snmp_username' => 'private-canary', 'snmp_password' => 'private-canary', 'snmp_priv_passphrase' => 'private-canary', 'notes' => 'private-canary']);
        test()->database->insert('host_snmp_query', ['host_id' => $child, 'snmp_query_id' => $id, 'sort_field' => 'ifIndex', 'reindex_method' => 0]);
        test()->database->insert('data_local', ['id' => $child, 'data_template_id' => $id, 'host_id' => 0, 'snmp_query_id' => 0, 'snmp_index' => '0']);
        test()->database->insert('data_template_data', ['id' => $child, 'local_data_id' => $child, 'data_template_id' => $id, 'name_cache' => 'child-' . $child, 'data_source_path' => 'private-canary']);
        test()->database->insert('graph_local', ['id' => $child, 'graph_template_id' => $id, 'host_id' => 0, 'snmp_query_id' => 0, 'snmp_index' => '0']);
        test()->database->insert('graph_templates_graph', ['id' => $child, 'local_graph_id' => $child, 'graph_template_id' => $id, 'title_cache' => 'child-' . $child]);
        test()->database->insert('aggregate_graphs', ['id' => $child, 'aggregate_template_id' => $id, 'local_graph_id' => $child, 'title_format' => 'child-' . $child, 'graph_template_id' => $id, 'gprint_prefix' => '', 'gprint_format' => '', 'graph_type' => 1, 'total' => 0, 'total_type' => 0, 'total_prefix' => '', 'order_type' => 1, 'user_id' => 1]);
        test()->database->insert('graph_tree_items', ['id' => $child, 'graph_tree_id' => $id, 'title' => 'child-' . $child, 'position' => 0, 'parent' => 0, 'graph_regex' => '<script>not evaluated</script>']);
        test()->database->insert('automation_devices', ['id' => $child, 'network_id' => $id, 'hostname' => 'child-' . $child, 'ip' => '192.0.2.' . $child, 'sysName' => 'system-' . $child, 'snmp_community' => 'private-canary', 'snmp_password' => 'private-canary', 'snmp_priv_passphrase' => 'private-canary']);
    }
}

test('every view sort and projection uses the shipped schema and two queries', function (): void {
    seed();
    expect(UsageView::cases())->toHaveCount(10);
    foreach (UsageView::cases() as $view) {
        foreach (array_keys($view->columns()) as $sort) {
            foreach (['ASC', 'DESC'] as $direction) {
                $this->queries = 0;
                $page = read($view, ['sort_column' => $sort, 'sort_direction' => $direction]);
                expect($this->queries)->toBe(2, $view->value)
                    ->and($page->parentName)->toBe('0')
                    ->and($page->records)->toHaveCount(1, $view->value)
                    ->and(array_keys($page->records[0]))->toEqualCanonicalizing(array_keys($view->columns()))
                    ->and(json_encode($page->records))->not->toContain('private-canary');
                $expected = match ($view) {
                    UsageView::TreeDestination, UsageView::SnmpNetworks => 4,
                    default => 7,
                };
                expect((int) $page->records[0]['id'])->toBe($expected);
            }
        }
    }
    expect(read(UsageView::DataInstances)->records[0]['query_index'])->toBe('0')
        ->and((int) read(UsageView::DataInstances)->records[0]['device_id'])->toBe(0)
        ->and(read(UsageView::GraphInstances)->records[0]['name'])->toBe('child-7');
});

test('duplicate missing and foreign template metadata cannot multiply or remove instances', function (): void {
    seed();
    foreach ([['data_template_data', 'data_local', 'local_data_id', 'data_template_id', 'name_cache', UsageView::DataInstances],
        ['graph_templates_graph', 'graph_local', 'local_graph_id', 'graph_template_id', 'title_cache', UsageView::GraphInstances]] as [$metadata, $local, $reference, $template, $title, $view]) {
        $this->database->insert($metadata, ['id' => 20, $reference => 7, $template => 4, $title => 'z-duplicate']);
        $this->database->insert($metadata, ['id' => 21, $reference => 7, $template => 5, $title => 'foreign-canary']);
        $this->database->insert($metadata, ['id' => 22, $reference => 0, $template => 4, $title => 'template-level-canary']);
        $this->database->insert($local, ['id' => 19, $template => 4]);
        $page = read($view);
        expect($page->records)->toHaveCount(2)
            ->and(array_map('intval', array_column($page->records, 'id')))->toEqualCanonicalizing([7, 19])
            ->and(json_encode($page->records))->not->toContain('canary')
            ->and(array_column($page->records, 'name'))->toContain(null);
    }
});

test('orphan query devices and tree destinations remain visible without cross tree metadata', function (): void {
    seed();
    $this->database->insert('host_snmp_query', ['host_id' => 99, 'snmp_query_id' => 4]);
    $rows = read(UsageView::QueryDevices)->records;
    expect($rows)->toHaveCount(2);
    $orphan = array_values(array_filter($rows, static fn(array $row): bool => (int) $row['id'] === 99))[0];
    expect($orphan['name'])->toBeNull()
        ->and((int) $orphan['resolved'])->toBe(0);
    // Item 8 belongs to tree 5. Referencing it from tree 4 cannot expose its title.
    $this->database->executeStatement('UPDATE automation_tree_rules SET tree_item_id = 8 WHERE id = 4');
    $row = read(UsageView::TreeDestination)->records[0];
    expect((int) $row['branch_id'])->toBe(8)
        ->and($row['branch'])->toBeNull()
        ->and((int) $row['branch_resolved'])->toBe(0);
    $this->database->executeStatement('UPDATE automation_tree_rules SET tree_item_id = 0 WHERE id = 4');
    expect((int) read(UsageView::TreeDestination)->records[0]['branch_resolved'])->toBe(1);
    $this->database->executeStatement('DELETE FROM graph_tree WHERE id = 4');
    $row = read(UsageView::TreeDestination)->records[0];
    expect($row['name'])->toBeNull()
        ->and((int) $row['resolved'])->toBe(0);
});

test('pagination parent scope and bigint child identity stay bounded', function (): void {
    seed();
    foreach (range(20, 144) as $id) {
        $this->database->insert('host', ['id' => $id, 'description' => 'same-name', 'host_template_id' => 4, 'poller_id' => 4]);
    }
    $first = read(UsageView::CollectorDevices, ['rows' => '10']);
    $next = read(UsageView::CollectorDevices, ['rows' => '10', 'page' => '2']);
    expect(read(UsageView::CollectorDevices, ['rows' => '100'])->records)->toHaveCount(101)
        ->and(read(UsageView::CollectorDevices, ['rows' => '100', 'page' => '2'])->records)->toHaveCount(26)
        ->and($first->records)->toHaveCount(11)
        ->and($next->records)->toHaveCount(11)
        ->and(array_intersect(array_column(array_slice($first->records, 0, 10), 'id'), array_column(array_slice($next->records, 0, 10), 'id')))->toBe([])
        ->and(read(UsageView::CollectorDevices, ['page' => '99999'])->records)->toBe([])
        ->and(read(UsageView::CollectorDevices, ['filter' => 'absent-filter'])->records)->toBe([]);
    $large = '18446744073709551614';
    $this->database->insert('graph_tree_items', ['id' => $large, 'graph_tree_id' => 4, 'title' => 'bigint']);
    $rows = read(UsageView::TreeItems, ['filter' => 'bigint'])->records;
    expect($rows)->toHaveCount(1)
        ->and((string) $rows[0]['id'])->toBe($large);
    $rows = read(UsageView::SnmpNetworks)->records;
    expect($rows)->toHaveCount(1)
        ->and((int) $rows[0]['id'])->toBe(4);
});

test('missing parent empty results and failed read are different', function (): void {
    foreach (UsageView::cases() as $view) {
        $this->queries = 0;
        try {
            read($view);
            $this->fail('Missing owner accepted');
        } catch (CatalogParentNotFound) {
            expect($this->queries)->toBe(1);
        }
    }
    seed();
    $this->database->executeStatement('DELETE FROM host');
    expect(read(UsageView::DeviceTemplateDevices)->records)->toBe([]);
    $this->database->executeStatement('DROP TABLE host');
    $this->expectException(\Doctrine\DBAL\Exception::class);
    read(UsageView::DeviceTemplateDevices);
});

function read(UsageView $view, array $query = []): CatalogPage
{
    return test()->details->read($view, ListFilters::fromColumns($view->columns(), $query), 4);
}
