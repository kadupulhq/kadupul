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
use Kadupul\Navigation\Contract\UsageView;
use Kadupul\Navigation\Infrastructure\Persistence\DbalUsageDetails;
use Kadupul\Navigation\Contract\Management\CatalogPage;
use Kadupul\Navigation\Contract\Management\CatalogParentNotFound;
use Kadupul\Navigation\Contract\Management\CatalogScreen;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class UsageDetailsNativeTest extends TestCase
{
    private const array TABLES = ['host_template', 'data_template', 'graph_templates', 'aggregate_graph_templates', 'snmp_query', 'automation_snmp', 'automation_tree_rules', 'graph_tree', 'poller', 'automation_networks', 'host', 'data_local', 'data_template_data', 'graph_local', 'graph_templates_graph', 'aggregate_graphs', 'host_snmp_query', 'graph_tree_items', 'automation_devices'];
    private ?\PDO $admin = null;
    private string $schema = '';
    private Connection $database;
    private DbalUsageDetails $details;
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
        $this->details = new DbalUsageDetails($this->database);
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
            foreach (['host_template', 'data_template', 'graph_templates', 'snmp_query', 'automation_snmp', 'graph_tree', 'poller'] as $table) {
                $this->database->insert($table, ['id' => $id, 'name' => '0']);
            }
            $this->database->insert('aggregate_graph_templates', ['id' => $id, 'name' => '0', 'graph_template_id' => $id, 'gprint_prefix' => '', 'graph_type' => 1, 'total' => 0, 'total_type' => 0, 'total_prefix' => '', 'order_type' => 1, 'user_id' => 1]);
            $this->database->insert('automation_networks', ['id' => $id, 'name' => '0', 'snmp_id' => $id]);
            $this->database->insert('automation_tree_rules', ['id' => $id, 'name' => '0', 'tree_id' => $id, 'tree_item_id' => $id === 4 ? 7 : 8]);
            $child = $id === 4 ? 7 : 8;
            $this->database->insert('host', ['id' => $child, 'description' => 'child-' . $child, 'hostname' => 'host.invalid', 'host_template_id' => $id, 'poller_id' => $id, 'snmp_community' => 'private-canary', 'snmp_username' => 'private-canary', 'snmp_password' => 'private-canary', 'snmp_priv_passphrase' => 'private-canary', 'notes' => 'private-canary']);
            $this->database->insert('host_snmp_query', ['host_id' => $child, 'snmp_query_id' => $id, 'sort_field' => 'ifIndex', 'reindex_method' => 0]);
            $this->database->insert('data_local', ['id' => $child, 'data_template_id' => $id, 'host_id' => 0, 'snmp_query_id' => 0, 'snmp_index' => '0']);
            $this->database->insert('data_template_data', ['id' => $child, 'local_data_id' => $child, 'data_template_id' => $id, 'name_cache' => 'child-' . $child, 'data_source_path' => 'private-canary']);
            $this->database->insert('graph_local', ['id' => $child, 'graph_template_id' => $id, 'host_id' => 0, 'snmp_query_id' => 0, 'snmp_index' => '0']);
            $this->database->insert('graph_templates_graph', ['id' => $child, 'local_graph_id' => $child, 'graph_template_id' => $id, 'title_cache' => 'child-' . $child]);
            $this->database->insert('aggregate_graphs', ['id' => $child, 'aggregate_template_id' => $id, 'local_graph_id' => $child, 'title_format' => 'child-' . $child, 'graph_template_id' => $id, 'gprint_prefix' => '', 'gprint_format' => '', 'graph_type' => 1, 'total' => 0, 'total_type' => 0, 'total_prefix' => '', 'order_type' => 1, 'user_id' => 1]);
            $this->database->insert('graph_tree_items', ['id' => $child, 'graph_tree_id' => $id, 'title' => 'child-' . $child, 'position' => 0, 'parent' => 0, 'graph_regex' => '<script>not evaluated</script>']);
            $this->database->insert('automation_devices', ['id' => $child, 'network_id' => $id, 'hostname' => 'child-' . $child, 'ip' => '192.0.2.' . $child, 'sysName' => 'system-' . $child, 'snmp_community' => 'private-canary', 'snmp_password' => 'private-canary', 'snmp_priv_passphrase' => 'private-canary']);
        }
    }

    public function testEveryViewSortAndProjectionUsesTheShippedSchemaAndTwoQueries(): void
    {
        $this->seed();
        self::assertCount(10, UsageView::cases());
        foreach (UsageView::cases() as $view) {
            foreach (array_keys($view->columns()) as $sort) {
                foreach (['ASC', 'DESC'] as $direction) {
                    $this->queries = 0;
                    $page = $this->read($view, ['sort_column' => $sort, 'sort_direction' => $direction]);
                    self::assertSame(2, $this->queries, $view->value);
                    self::assertSame('0', $page->parentName);
                    self::assertCount(1, $page->records, $view->value);
                    self::assertEqualsCanonicalizing(array_keys($view->columns()), array_keys($page->records[0]));
                    self::assertStringNotContainsString('private-canary', json_encode($page->records));
                    $expected = match ($view) {
                        UsageView::TreeDestination, UsageView::SnmpNetworks => 4,
                        default => 7,
                    };
                    self::assertSame($expected, (int) $page->records[0]['id']);
                }
            }
        }
        self::assertSame('0', $this->read(UsageView::DataInstances)->records[0]['query_index']);
        self::assertSame(0, (int) $this->read(UsageView::DataInstances)->records[0]['device_id']);
        self::assertSame('child-7', $this->read(UsageView::GraphInstances)->records[0]['name']);
    }

    public function testDuplicateMissingAndForeignTemplateMetadataCannotMultiplyOrRemoveInstances(): void
    {
        $this->seed();
        foreach ([['data_template_data', 'data_local', 'local_data_id', 'data_template_id', 'name_cache', UsageView::DataInstances],
            ['graph_templates_graph', 'graph_local', 'local_graph_id', 'graph_template_id', 'title_cache', UsageView::GraphInstances]] as [$metadata, $local, $reference, $template, $title, $view]) {
            $this->database->insert($metadata, ['id' => 20, $reference => 7, $template => 4, $title => 'z-duplicate']);
            $this->database->insert($metadata, ['id' => 21, $reference => 7, $template => 5, $title => 'foreign-canary']);
            $this->database->insert($metadata, ['id' => 22, $reference => 0, $template => 4, $title => 'template-level-canary']);
            $this->database->insert($local, ['id' => 19, $template => 4]);
            $page = $this->read($view);
            self::assertCount(2, $page->records);
            self::assertEqualsCanonicalizing([7, 19], array_map('intval', array_column($page->records, 'id')));
            self::assertStringNotContainsString('canary', json_encode($page->records));
            self::assertContains(null, array_column($page->records, 'name'));
        }
    }

    public function testOrphanQueryDevicesAndTreeDestinationsRemainVisibleWithoutCrossTreeMetadata(): void
    {
        $this->seed();
        $this->database->insert('host_snmp_query', ['host_id' => 99, 'snmp_query_id' => 4]);
        $rows = $this->read(UsageView::QueryDevices)->records;
        self::assertCount(2, $rows);
        $orphan = array_values(array_filter($rows, static fn(array $row): bool => (int) $row['id'] === 99))[0];
        self::assertNull($orphan['name']);
        self::assertSame(0, (int) $orphan['resolved']);
        // Item 8 belongs to tree 5. Referencing it from tree 4 cannot expose its title.
        $this->database->executeStatement('UPDATE automation_tree_rules SET tree_item_id = 8 WHERE id = 4');
        $row = $this->read(UsageView::TreeDestination)->records[0];
        self::assertSame(8, (int) $row['branch_id']);
        self::assertNull($row['branch']);
        self::assertSame(0, (int) $row['branch_resolved']);
        $this->database->executeStatement('UPDATE automation_tree_rules SET tree_item_id = 0 WHERE id = 4');
        self::assertSame(1, (int) $this->read(UsageView::TreeDestination)->records[0]['branch_resolved']);
        $this->database->executeStatement('DELETE FROM graph_tree WHERE id = 4');
        $row = $this->read(UsageView::TreeDestination)->records[0];
        self::assertNull($row['name']);
        self::assertSame(0, (int) $row['resolved']);
    }

    public function testPaginationParentScopeAndBigintChildIdentityStayBounded(): void
    {
        $this->seed();
        foreach (range(20, 144) as $id) {
            $this->database->insert('host', ['id' => $id, 'description' => 'same-name', 'host_template_id' => 4, 'poller_id' => 4]);
        }
        $first = $this->read(UsageView::CollectorDevices, ['rows' => '10']);
        $next = $this->read(UsageView::CollectorDevices, ['rows' => '10', 'page' => '2']);
        self::assertCount(101, $this->read(UsageView::CollectorDevices, ['rows' => '100'])->records);
        self::assertCount(26, $this->read(UsageView::CollectorDevices, ['rows' => '100', 'page' => '2'])->records);
        self::assertCount(11, $first->records);
        self::assertCount(11, $next->records);
        self::assertSame([], array_intersect(array_column(array_slice($first->records, 0, 10), 'id'), array_column(array_slice($next->records, 0, 10), 'id')));
        self::assertSame([], $this->read(UsageView::CollectorDevices, ['page' => '99999'])->records);
        self::assertSame([], $this->read(UsageView::CollectorDevices, ['filter' => 'absent-filter'])->records);
        $large = '18446744073709551614';
        $this->database->insert('graph_tree_items', ['id' => $large, 'graph_tree_id' => 4, 'title' => 'bigint']);
        $rows = $this->read(UsageView::TreeItems, ['filter' => 'bigint'])->records;
        self::assertCount(1, $rows);
        self::assertSame($large, (string) $rows[0]['id']);
        $rows = $this->read(UsageView::SnmpNetworks)->records;
        self::assertCount(1, $rows);
        self::assertSame(4, (int) $rows[0]['id']);
    }

    public function testMissingParentEmptyResultsAndFailedReadAreDifferent(): void
    {
        foreach (UsageView::cases() as $view) {
            $this->queries = 0;
            try {
                $this->read($view);
                self::fail('Missing owner accepted');
            } catch (CatalogParentNotFound) {
                self::assertSame(1, $this->queries);
            }
        }
        $this->seed();
        $this->database->executeStatement('DELETE FROM host');
        self::assertSame([], $this->read(UsageView::DeviceTemplateDevices)->records);
        $this->database->executeStatement('DROP TABLE host');
        $this->expectException(\Doctrine\DBAL\Exception::class);
        $this->read(UsageView::DeviceTemplateDevices);
    }

    private function read(UsageView $view, array $query = []): CatalogPage
    {
        return $this->details->read($view, ListFilters::fromColumns($view->columns(), $query), 4);
    }
}
