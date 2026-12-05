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
use Kadupul\Navigation\Contract\CollectionView;
use Kadupul\Navigation\Infrastructure\Persistence\DbalCollectionDetails;
use Kadupul\Navigation\Contract\Management\CatalogPage;
use Kadupul\Navigation\Contract\Management\CatalogParentNotFound;
use PHPUnit\Framework\TestCase;

final class CollectionDetailsNativeTest extends TestCase
{
    private const array TABLES = ['poller', 'host', 'sites', 'host_template', 'host_snmp_query', 'data_local', 'data_template', 'graph_local', 'graph_templates', 'snmp_query', 'poller_reindex', 'graph_tree', 'graph_tree_items', 'automation_tree_rules', 'automation_graph_rules', 'snmp_query_graph'];
    private ?\PDO $admin = null;
    private string $schema = '';
    private Connection $database;
    private DbalCollectionDetails $details;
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
        $this->details = new DbalCollectionDetails($this->database);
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
            foreach (['poller', 'sites', 'host_template', 'data_template', 'graph_templates', 'snmp_query', 'graph_tree'] as $table) {
                $this->database->insert($table, ['id' => $id, 'name' => '0']);
            }
            $this->database->insert('host', ['id' => $id, 'poller_id' => $id, 'site_id' => $id, 'host_template_id' => $id,
                'description' => '<device-' . $id . '>', 'hostname' => 'fixture-' . $id, 'disabled' => 'on', 'snmp_community' => 'private-canary']);
            $this->database->insert('host_snmp_query', ['host_id' => $id, 'snmp_query_id' => $id, 'reindex_method' => 2]);
            $this->database->insert('data_local', ['id' => $id, 'host_id' => $id, 'data_template_id' => $id]);
            $this->database->insert('graph_local', ['id' => $id, 'host_id' => $id, 'graph_template_id' => $id]);
            $this->database->insert('poller_reindex', ['host_id' => $id, 'data_query_id' => $id, 'action' => 1, 'present' => 1,
                'arg1' => 'private-canary-one', 'assert_value' => 'private-canary-assertion']);
            $this->database->insert('poller_reindex', ['host_id' => $id, 'data_query_id' => $id, 'action' => 2, 'present' => 0, 'arg1' => 'private-canary-two']);
            $this->database->insert('graph_tree_items', ['id' => $id + 3, 'graph_tree_id' => $id, 'title' => '<branch-' . $id . '>']);
            $this->database->insert('automation_tree_rules', ['id' => $id + 3, 'tree_id' => $id, 'tree_item_id' => $id + 3,
                'name' => 'tree-rule-' . $id, 'enabled' => '', 'leaf_type' => 3, 'host_grouping_type' => 1]);
            $this->database->insert('snmp_query_graph', ['id' => $id + 3, 'snmp_query_id' => $id, 'graph_template_id' => $id, 'name' => 'mapping-' . $id]);
            $this->database->insert('automation_graph_rules', ['id' => $id + 3, 'snmp_query_id' => $id, 'graph_type_id' => $id + 3,
                'name' => 'graph-rule-' . $id, 'enabled' => 'on']);
        }
    }

    public function testEveryProjectionSortAndQueryBudgetAgainstShippedSchema(): void
    {
        $this->seed();
        $before = [];
        foreach (self::TABLES as $table) {
            $before[$table] = $this->database->fetchAllAssociative('SELECT * FROM `' . $table . '`');
        }
        self::assertCount(10, CollectionView::cases());
        foreach (CollectionView::cases() as $view) {
            foreach (array_keys($view->columns()) as $sort) {
                foreach (['ASC', 'DESC'] as $direction) {
                    $this->queries = 0;
                    $page = $this->read($view, ['sort_column' => $sort, 'sort_direction' => $direction]);
                    self::assertSame(2, $this->queries);
                    self::assertSame('0', $page->parentName);
                    self::assertCount(1, $page->records, $view->value);
                    self::assertEqualsCanonicalizing(array_keys($view->columns()), array_keys($page->records[0]));
                    self::assertStringNotContainsString('private-canary', json_encode($page->records));
                }
            }
        }
        foreach ($before as $table => $rows) {
            self::assertSame($rows, $this->database->fetchAllAssociative('SELECT * FROM `' . $table . '`'), $table);
        }
        $site = $this->read(CollectionView::CollectorSites)->records[0];
        self::assertSame([4, 1, 1], array_map('intval', [$site['id'], $site['device_count'], $site['disabled_count']]));
        self::assertSame(2, (int) $this->read(CollectionView::CollectorQueries)->records[0]['reindex_method']);
        foreach ([CollectionView::CollectorReindex, CollectionView::QueryReindex] as $view) {
            $row = $this->read($view)->records[0];
            self::assertSame('4:4', $row['id']);
            self::assertSame([2, 1, 2], array_map('intval', [$row['record_count'], $row['present_count'], $row['action_count']]));
        }
        self::assertSame('<branch-4>', $this->read(CollectionView::TreeRules)->records[0]['branch_name']);
        self::assertSame('mapping-4', $this->read(CollectionView::QueryRules)->records[0]['mapping_name']);
    }

    public function testSummariesCountStoredDevicesAndInstancesWithoutMetadataMultiplication(): void
    {
        $this->seed();
        $this->database->insert('host', ['id' => 9, 'poller_id' => 4, 'site_id' => 4, 'host_template_id' => 4, 'description' => 'second']);
        $this->database->insert('data_local', ['id' => 9, 'host_id' => 9, 'data_template_id' => 4]);
        $this->database->insert('graph_local', ['id' => 9, 'host_id' => 9, 'graph_template_id' => 4]);
        // Neither non-device instances nor missing devices can be attributed to this collector.
        foreach ([0, 99] as $host) {
            $this->database->insert('data_local', ['id' => $host + 20, 'host_id' => $host, 'data_template_id' => 4]);
            $this->database->insert('graph_local', ['id' => $host + 20, 'host_id' => $host, 'graph_template_id' => 4]);
        }
        foreach ([CollectionView::CollectorSites, CollectionView::CollectorTemplates] as $view) {
            $row = $this->read($view)->records[0];
            self::assertSame(2, (int) $row['device_count']);
            self::assertSame(1, (int) $row['disabled_count']);
        }
        foreach ([CollectionView::CollectorData, CollectionView::CollectorGraphs] as $view) {
            self::assertSame(2, (int) $this->read($view)->records[0]['instance_count']);
        }
        $this->database->executeStatement('UPDATE host SET site_id = 0, host_template_id = 0 WHERE id = 9');
        foreach ([CollectionView::CollectorSites, CollectionView::CollectorTemplates] as $view) {
            $zero = array_values(array_filter($this->read($view)->records, static fn(array $row): bool => (int) $row['id'] === 0))[0];
            self::assertSame(0, (int) $zero['resolved']);
            self::assertSame(1, (int) $zero['device_count']);
        }
    }

    public function testDanglingReferencesAndUnknownCollectorsAreNotSilentlyReassigned(): void
    {
        $this->seed();
        foreach (['sites', 'host_template', 'data_template', 'graph_templates'] as $table) {
            $this->database->executeStatement('DELETE FROM `' . $table . '` WHERE id = 4');
        }
        foreach ([CollectionView::CollectorSites, CollectionView::CollectorTemplates, CollectionView::CollectorData, CollectionView::CollectorGraphs] as $view) {
            $row = $this->read($view)->records[0];
            self::assertNull($row['name']);
            self::assertSame(4, (int) $row['id']);
            self::assertSame(0, (int) $row['resolved']);
        }
        $this->database->executeStatement('DELETE FROM host WHERE id = 4');
        self::assertSame([], $this->read(CollectionView::CollectorQueries)->records);
        self::assertSame([], $this->read(CollectionView::CollectorReindex)->records);
        $row = $this->read(CollectionView::QueryReindex)->records[0];
        self::assertSame('4:4', $row['id']);
        self::assertNull($row['collector_id']);
        self::assertNull($row['name']);
        self::assertSame(0, (int) $row['device_found']);
        self::assertSame(2, (int) $row['record_count']);
    }

    public function testRuleMappingOwnershipAndTreeBranchScopeMatchTheirConsumers(): void
    {
        $this->seed();
        // A mapping from another query is not the recorded query's graph type.
        $this->database->insert('automation_graph_rules', ['id' => 20, 'name' => 'wrong-query', 'snmp_query_id' => 4, 'graph_type_id' => 8]);
        $this->database->insert('automation_graph_rules', ['id' => 21, 'name' => 'missing-map', 'snmp_query_id' => 4, 'graph_type_id' => 99]);
        self::assertCount(1, $this->read(CollectionView::GraphRules)->records);
        $rows = $this->read(CollectionView::QueryRules)->records;
        self::assertCount(3, $rows);
        foreach ($rows as $row) {
            if ((int) $row['id'] !== 7) {
                self::assertNull($row['mapping_name']);
                self::assertNull($row['graph_name']);
                self::assertSame(0, (int) $row['mapping_found']);
            }
        }
        $this->database->executeStatement('UPDATE automation_tree_rules SET tree_item_id = 8 WHERE id = 7');
        $row = $this->read(CollectionView::TreeRules)->records[0];
        self::assertNull($row['branch_name']);
        self::assertSame(0, (int) $row['branch_found']);
        $this->database->executeStatement('UPDATE automation_tree_rules SET tree_item_id = 0 WHERE id = 7');
        self::assertSame(1, (int) $this->read(CollectionView::TreeRules)->records[0]['branch_found']);
        $this->database->executeStatement('DELETE FROM graph_templates WHERE id = 4');
        $row = $this->read(CollectionView::QueryRules)->records;
        $valid = array_values(array_filter($row, static fn(array $record): bool => (int) $record['id'] === 7))[0];
        self::assertNull($valid['graph_name']);
        self::assertSame(0, (int) $valid['graph_found']);
    }

    public function testCompositeAssignmentsStablePaginationAndMaximumPageSize(): void
    {
        $this->seed();
        foreach (range(20, 144) as $id) {
            $this->database->insert('host_snmp_query', ['host_id' => 4, 'snmp_query_id' => $id]);
        }
        self::assertCount(101, $this->read(CollectionView::CollectorQueries, ['rows' => '100'])->records);
        self::assertCount(26, $this->read(CollectionView::CollectorQueries, ['rows' => '100', 'page' => '2'])->records);
        $first = $this->read(CollectionView::CollectorQueries, ['rows' => '10'])->records;
        $second = $this->read(CollectionView::CollectorQueries, ['rows' => '10', 'page' => '2'])->records;
        self::assertSame([], array_intersect(array_column(array_slice($first, 0, 10), 'id'), array_column(array_slice($second, 0, 10), 'id')));
        self::assertCount(126, $this->database->fetchAllAssociative('SELECT * FROM host_snmp_query WHERE host_id = 4'));
        $this->database->insert('poller_reindex', ['host_id' => 5, 'data_query_id' => 4, 'arg1' => 'another-collector']);
        $rows = $this->read(CollectionView::QueryReindex)->records;
        self::assertCount(2, $rows);
        self::assertEqualsCanonicalizing(['4:4', '5:4'], array_column($rows, 'id'));
        self::assertCount(1, $this->read(CollectionView::CollectorReindex)->records);
    }

    public function testEmptyMissingAndUnavailableStorageRemainDistinct(): void
    {
        $this->seed();
        foreach (CollectionView::cases() as $view) {
            self::assertSame([], $this->read($view, ['page' => '99999'])->records);
            $this->queries = 0;
            try {
                $this->read($view, [], 99);
                self::fail('Missing parent accepted');
            } catch (CatalogParentNotFound) {
                self::assertSame(1, $this->queries);
            }
        }
        $this->database->executeStatement('DROP TABLE poller_reindex');
        $this->expectException(\Doctrine\DBAL\Exception::class);
        $this->read(CollectionView::CollectorReindex);
    }

    private function read(CollectionView $view, array $query = [], int $id = 4): CatalogPage
    {
        return $this->details->read($view, ListFilters::fromColumns($view->columns(), $query), $id);
    }
}
