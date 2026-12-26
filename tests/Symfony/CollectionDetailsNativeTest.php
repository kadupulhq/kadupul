<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\CollectionDetailsNative;

use Doctrine\DBAL\DriverManager;
use Kadupul\Navigation\Contract\Administration\ListFilters;
use Kadupul\Navigation\Contract\CollectionView;
use Kadupul\Navigation\Contract\Management\CatalogPage;
use Kadupul\Navigation\Contract\Management\CatalogParentNotFound;
use Kadupul\Navigation\Infrastructure\Persistence\DbalCollectionDetails;

const TABLES = ['poller', 'host', 'sites', 'host_template', 'host_snmp_query', 'data_local', 'data_template', 'graph_local', 'graph_templates', 'snmp_query', 'poller_reindex', 'graph_tree', 'graph_tree_items', 'automation_tree_rules', 'automation_graph_rules', 'snmp_query_graph'];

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
    $this->details = new DbalCollectionDetails($this->database);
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
        foreach (['poller', 'sites', 'host_template', 'data_template', 'graph_templates', 'snmp_query', 'graph_tree'] as $table) {
            test()->database->insert($table, ['id' => $id, 'name' => '0']);
        }
        test()->database->insert('host', ['id' => $id, 'poller_id' => $id, 'site_id' => $id, 'host_template_id' => $id,
            'description' => '<device-' . $id . '>', 'hostname' => 'fixture-' . $id, 'disabled' => 'on', 'snmp_community' => 'private-canary']);
        test()->database->insert('host_snmp_query', ['host_id' => $id, 'snmp_query_id' => $id, 'reindex_method' => 2]);
        test()->database->insert('data_local', ['id' => $id, 'host_id' => $id, 'data_template_id' => $id]);
        test()->database->insert('graph_local', ['id' => $id, 'host_id' => $id, 'graph_template_id' => $id]);
        test()->database->insert('poller_reindex', ['host_id' => $id, 'data_query_id' => $id, 'action' => 1, 'present' => 1,
            'arg1' => 'private-canary-one', 'assert_value' => 'private-canary-assertion']);
        test()->database->insert('poller_reindex', ['host_id' => $id, 'data_query_id' => $id, 'action' => 2, 'present' => 0, 'arg1' => 'private-canary-two']);
        test()->database->insert('graph_tree_items', ['id' => $id + 3, 'graph_tree_id' => $id, 'title' => '<branch-' . $id . '>']);
        test()->database->insert('automation_tree_rules', ['id' => $id + 3, 'tree_id' => $id, 'tree_item_id' => $id + 3,
            'name' => 'tree-rule-' . $id, 'enabled' => '', 'leaf_type' => 3, 'host_grouping_type' => 1]);
        test()->database->insert('snmp_query_graph', ['id' => $id + 3, 'snmp_query_id' => $id, 'graph_template_id' => $id, 'name' => 'mapping-' . $id]);
        test()->database->insert('automation_graph_rules', ['id' => $id + 3, 'snmp_query_id' => $id, 'graph_type_id' => $id + 3,
            'name' => 'graph-rule-' . $id, 'enabled' => 'on']);
    }
}

test('every projection sort and query budget against shipped schema', function (): void {
    seed();
    $before = [];
    foreach (TABLES as $table) {
        $before[$table] = $this->database->fetchAllAssociative('SELECT * FROM `' . $table . '`');
    }
    expect(CollectionView::cases())->toHaveCount(10);
    foreach (CollectionView::cases() as $view) {
        foreach (array_keys($view->columns()) as $sort) {
            foreach (['ASC', 'DESC'] as $direction) {
                $this->queries = 0;
                $page = read($view, ['sort_column' => $sort, 'sort_direction' => $direction]);
                expect($this->queries)->toBe(2)
                    ->and($page->parentName)->toBe('0')
                    ->and($page->records)->toHaveCount(1, $view->value)
                    ->and(array_keys($page->records[0]))->toEqualCanonicalizing(array_keys($view->columns()))
                    ->and(json_encode($page->records))->not->toContain('private-canary');
            }
        }
    }
    foreach ($before as $table => $rows) {
        expect($this->database->fetchAllAssociative('SELECT * FROM `' . $table . '`'))->toBe($rows, $table);
    }
    $site = read(CollectionView::CollectorSites)->records[0];
    expect(array_map('intval', [$site['id'], $site['device_count'], $site['disabled_count']]))->toBe([4, 1, 1])
        ->and((int) read(CollectionView::CollectorQueries)->records[0]['reindex_method'])->toBe(2);
    foreach ([CollectionView::CollectorReindex, CollectionView::QueryReindex] as $view) {
        $row = read($view)->records[0];
        expect($row['id'])->toBe('4:4')
            ->and(array_map('intval', [$row['record_count'], $row['present_count'], $row['action_count']]))->toBe([2, 1, 2]);
    }
    expect(read(CollectionView::TreeRules)->records[0]['branch_name'])->toBe('<branch-4>')
        ->and(read(CollectionView::QueryRules)->records[0]['mapping_name'])->toBe('mapping-4');
});

test('summaries count stored devices and instances without metadata multiplication', function (): void {
    seed();
    $this->database->insert('host', ['id' => 9, 'poller_id' => 4, 'site_id' => 4, 'host_template_id' => 4, 'description' => 'second']);
    $this->database->insert('data_local', ['id' => 9, 'host_id' => 9, 'data_template_id' => 4]);
    $this->database->insert('graph_local', ['id' => 9, 'host_id' => 9, 'graph_template_id' => 4]);
    // Neither non-device instances nor missing devices can be attributed to this collector.
    foreach ([0, 99] as $host) {
        $this->database->insert('data_local', ['id' => $host + 20, 'host_id' => $host, 'data_template_id' => 4]);
        $this->database->insert('graph_local', ['id' => $host + 20, 'host_id' => $host, 'graph_template_id' => 4]);
    }
    foreach ([CollectionView::CollectorSites, CollectionView::CollectorTemplates] as $view) {
        $row = read($view)->records[0];
        expect((int) $row['device_count'])->toBe(2)
            ->and((int) $row['disabled_count'])->toBe(1);
    }
    foreach ([CollectionView::CollectorData, CollectionView::CollectorGraphs] as $view) {
        expect((int) read($view)->records[0]['instance_count'])->toBe(2);
    }
    $this->database->executeStatement('UPDATE host SET site_id = 0, host_template_id = 0 WHERE id = 9');
    foreach ([CollectionView::CollectorSites, CollectionView::CollectorTemplates] as $view) {
        $zero = array_values(array_filter(read($view)->records, static fn(array $row): bool => (int) $row['id'] === 0))[0];
        expect((int) $zero['resolved'])->toBe(0)
            ->and((int) $zero['device_count'])->toBe(1);
    }
});

test('dangling references and unknown collectors are not silently reassigned', function (): void {
    seed();
    foreach (['sites', 'host_template', 'data_template', 'graph_templates'] as $table) {
        $this->database->executeStatement('DELETE FROM `' . $table . '` WHERE id = 4');
    }
    foreach ([CollectionView::CollectorSites, CollectionView::CollectorTemplates, CollectionView::CollectorData, CollectionView::CollectorGraphs] as $view) {
        $row = read($view)->records[0];
        expect($row['name'])->toBeNull()
            ->and((int) $row['id'])->toBe(4)
            ->and((int) $row['resolved'])->toBe(0);
    }
    $this->database->executeStatement('DELETE FROM host WHERE id = 4');
    expect(read(CollectionView::CollectorQueries)->records)->toBe([])
        ->and(read(CollectionView::CollectorReindex)->records)->toBe([]);
    $row = read(CollectionView::QueryReindex)->records[0];
    expect($row['id'])->toBe('4:4')
        ->and($row['collector_id'])->toBeNull()
        ->and($row['name'])->toBeNull()
        ->and((int) $row['device_found'])->toBe(0)
        ->and((int) $row['record_count'])->toBe(2);
});

test('rule mapping ownership and tree branch scope match their consumers', function (): void {
    seed();
    // A mapping from another query is not the recorded query's graph type.
    $this->database->insert('automation_graph_rules', ['id' => 20, 'name' => 'wrong-query', 'snmp_query_id' => 4, 'graph_type_id' => 8]);
    $this->database->insert('automation_graph_rules', ['id' => 21, 'name' => 'missing-map', 'snmp_query_id' => 4, 'graph_type_id' => 99]);
    expect(read(CollectionView::GraphRules)->records)->toHaveCount(1);
    $rows = read(CollectionView::QueryRules)->records;
    expect($rows)->toHaveCount(3);
    foreach ($rows as $row) {
        if ((int) $row['id'] !== 7) {
            expect($row['mapping_name'])->toBeNull()
                ->and($row['graph_name'])->toBeNull()
                ->and((int) $row['mapping_found'])->toBe(0);
        }
    }
    $this->database->executeStatement('UPDATE automation_tree_rules SET tree_item_id = 8 WHERE id = 7');
    $row = read(CollectionView::TreeRules)->records[0];
    expect($row['branch_name'])->toBeNull()
        ->and((int) $row['branch_found'])->toBe(0);
    $this->database->executeStatement('UPDATE automation_tree_rules SET tree_item_id = 0 WHERE id = 7');
    expect((int) read(CollectionView::TreeRules)->records[0]['branch_found'])->toBe(1);
    $this->database->executeStatement('DELETE FROM graph_templates WHERE id = 4');
    $row = read(CollectionView::QueryRules)->records;
    $valid = array_values(array_filter($row, static fn(array $record): bool => (int) $record['id'] === 7))[0];
    expect($valid['graph_name'])->toBeNull()
        ->and((int) $valid['graph_found'])->toBe(0);
});

test('composite assignments stable pagination and maximum page size', function (): void {
    seed();
    foreach (range(20, 144) as $id) {
        $this->database->insert('host_snmp_query', ['host_id' => 4, 'snmp_query_id' => $id]);
    }
    expect(read(CollectionView::CollectorQueries, ['rows' => '100'])->records)->toHaveCount(101)
        ->and(read(CollectionView::CollectorQueries, ['rows' => '100', 'page' => '2'])->records)->toHaveCount(26);
    $first = read(CollectionView::CollectorQueries, ['rows' => '10'])->records;
    $second = read(CollectionView::CollectorQueries, ['rows' => '10', 'page' => '2'])->records;
    expect(array_intersect(array_column(array_slice($first, 0, 10), 'id'), array_column(array_slice($second, 0, 10), 'id')))->toBe([])
        ->and($this->database->fetchAllAssociative('SELECT * FROM host_snmp_query WHERE host_id = 4'))->toHaveCount(126);
    $this->database->insert('poller_reindex', ['host_id' => 5, 'data_query_id' => 4, 'arg1' => 'another-collector']);
    $rows = read(CollectionView::QueryReindex)->records;
    expect($rows)->toHaveCount(2)
        ->and(array_column($rows, 'id'))->toEqualCanonicalizing(['4:4', '5:4'])
        ->and(read(CollectionView::CollectorReindex)->records)->toHaveCount(1);
});

test('empty missing and unavailable storage remain distinct', function (): void {
    seed();
    foreach (CollectionView::cases() as $view) {
        expect(read($view, ['page' => '99999'])->records)->toBe([]);
        $this->queries = 0;
        try {
            read($view, [], 99);
            $this->fail('Missing parent accepted');
        } catch (CatalogParentNotFound) {
            expect($this->queries)->toBe(1);
        }
    }
    $this->database->executeStatement('DROP TABLE poller_reindex');
    $this->expectException(\Doctrine\DBAL\Exception::class);
    read(CollectionView::CollectorReindex);
});

function read(CollectionView $view, array $query = [], int $id = 4): CatalogPage
{
    return test()->details->read($view, ListFilters::fromColumns($view->columns(), $query), $id);
}
