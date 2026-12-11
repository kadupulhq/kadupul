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
use Kadupul\Navigation\Contract\FunctionReferenceView;
use Kadupul\Navigation\Infrastructure\Persistence\DbalFunctionReferences;
use Kadupul\Navigation\Contract\Management\CatalogPage;
use Kadupul\Navigation\Contract\Management\CatalogParentNotFound;
use Kadupul\Navigation\Contract\Management\CatalogScreen;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class FunctionReferencesNativeTest extends TestCase
{
    private const array TABLES = ['host_template', 'host_template_graph', 'data_template', 'data_template_rrd', 'graph_templates', 'graph_templates_item', 'snmp_query', 'snmp_query_graph', 'aggregate_graph_templates', 'aggregate_graph_templates_item', 'cdef', 'vdef'];
    private ?\PDO $admin = null;
    private string $schema = '';
    private Connection $database;
    private DbalFunctionReferences $details;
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
        $this->details = new DbalFunctionReferences($this->database);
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
            foreach (['host_template', 'data_template', 'graph_templates', 'snmp_query'] as $table) {
                $this->database->insert($table, ['id' => $id, 'name' => '0']);
            }
            $this->database->insert('aggregate_graph_templates', ['id' => $id, 'name' => '0', 'graph_template_id' => $id,
                'gprint_prefix' => '', 'graph_type' => 1, 'total' => 0, 'total_type' => 0, 'total_prefix' => '', 'order_type' => 0, 'user_id' => 1]);
            $this->database->insert('cdef', ['id' => $id + 3, 'name' => '<cdef-' . $id . '>']);
            $this->database->insert('vdef', ['id' => $id + 3, 'name' => '<vdef-' . $id . '>']);
            $this->database->insert('data_template_rrd', ['id' => $id + 3, 'data_template_id' => $id, 'data_source_name' => 'source-' . $id]);
            $this->database->insert('graph_templates_item', ['id' => $id + 3, 'graph_template_id' => $id, 'task_item_id' => $id + 3,
                'cdef_id' => $id + 3, 'vdef_id' => $id + 3, 'text_format' => 'item-' . $id, 'sequence' => 3, 'value' => 'private-canary']);
            $this->database->insert('host_template_graph', ['host_template_id' => $id, 'graph_template_id' => $id]);
            $this->database->insert('snmp_query_graph', ['id' => $id + 3, 'snmp_query_id' => $id, 'graph_template_id' => $id, 'name' => 'mapping']);
            $this->database->insert('aggregate_graph_templates_item', ['aggregate_template_id' => $id, 'graph_templates_item_id' => $id + 3,
                'sequence' => 9, 'color_template' => 0, 'cdef_id' => $id + 3, 't_cdef_id' => '', 'item_skip' => '', 'item_total' => '']);
        }
    }

    public function testEveryProjectionAndSortUsesTwoBoundedQueries(): void
    {
        $this->seed();
        $before = $this->database->fetchAllAssociative('SELECT * FROM graph_templates_item ORDER BY id');
        $overrides = $this->database->fetchAllAssociative('SELECT * FROM aggregate_graph_templates_item ORDER BY aggregate_template_id');
        self::assertCount(10, FunctionReferenceView::cases());
        foreach (FunctionReferenceView::cases() as $view) {
            foreach (array_keys($view->columns()) as $sort) {
                foreach (['ASC', 'DESC'] as $direction) {
                    $this->queries = 0;
                    $page = $this->read($view, ['sort_column' => $sort, 'sort_direction' => $direction]);
                    self::assertSame(2, $this->queries);
                    self::assertSame('0', $page->parentName);
                    self::assertCount(1, $page->records, $view->value);
                    $row = $page->records[0];
                    self::assertEqualsCanonicalizing(array_keys($view->columns()), array_keys($row));
                    self::assertSame(7, (int) $row['function_id']);
                    self::assertSame(7, (int) $row['item_id']);
                    self::assertSame(4, (int) $row['graph_template_id']);
                    self::assertSame(1, (int) $row['resolved']);
                    self::assertSame('item-4', $row['name']);
                    self::assertStringNotContainsString('private-canary', json_encode($row));
                }
            }
        }
        self::assertSame($before, $this->database->fetchAllAssociative('SELECT * FROM graph_templates_item ORDER BY id'));
        self::assertSame($overrides, $this->database->fetchAllAssociative('SELECT * FROM aggregate_graph_templates_item ORDER BY aggregate_template_id'));
        self::assertSame('<cdef-4>', $this->read(FunctionReferenceView::GraphCdefs)->records[0]['function_name']);
        self::assertSame('<vdef-4>', $this->read(FunctionReferenceView::GraphVdefs)->records[0]['function_name']);
        self::assertSame(9, (int) $this->read(FunctionReferenceView::AggregateOverrides)->records[0]['sequence']);
    }

    public function testRepeatedQueryMappingsDoNotMultiplyItemsAndLocalInstancesAreExcluded(): void
    {
        $this->seed();
        $this->database->insert('snmp_query_graph', ['id' => 20, 'snmp_query_id' => 4, 'graph_template_id' => 4, 'name' => 'same graph']);
        $this->database->insert('graph_templates_item', ['id' => 30, 'graph_template_id' => 4, 'local_graph_id' => 99, 'cdef_id' => 7, 'vdef_id' => 7, 'task_item_id' => 7, 'text_format' => 'local-instance']);
        foreach (FunctionReferenceView::cases() as $view) {
            self::assertCount(1, $this->read($view)->records, $view->value);
        }
        $this->database->executeStatement('UPDATE data_template_rrd SET local_data_id = 55 WHERE id = 7');
        self::assertSame([], $this->read(FunctionReferenceView::DataCdefs)->records);
        self::assertSame([], $this->read(FunctionReferenceView::DataVdefs)->records);
        self::assertCount(1, $this->read(FunctionReferenceView::GraphCdefs)->records);
    }

    public function testMissingFunctionReferencesRemainVisibleAndZeroSelectionsAreExcluded(): void
    {
        $this->seed();
        $this->database->executeStatement('DELETE FROM cdef WHERE id = 7');
        $this->database->executeStatement('DELETE FROM vdef WHERE id = 7');
        foreach (FunctionReferenceView::cases() as $view) {
            $row = $this->read($view)->records[0];
            self::assertSame(7, (int) $row['function_id']);
            self::assertNull($row['function_name']);
            self::assertSame(0, (int) $row['resolved']);
        }
        $this->database->executeStatement('UPDATE graph_templates_item SET cdef_id = 0, vdef_id = 0 WHERE id = 7');
        self::assertSame([], $this->read(FunctionReferenceView::GraphCdefs)->records);
        self::assertSame([], $this->read(FunctionReferenceView::GraphVdefs)->records);
    }

    public function testAggregateOverridesRetainInactiveZeroMissingAndForeignItemSelections(): void
    {
        $this->seed();
        $before = $this->database->fetchAllAssociative('SELECT * FROM aggregate_graph_templates_item ORDER BY aggregate_template_id');
        $row = $this->read(FunctionReferenceView::AggregateOverrides)->records[0];
        self::assertSame('', $row['override_flag']);
        self::assertSame('4:7', $row['id']);
        $this->database->executeStatement("UPDATE aggregate_graph_templates_item SET cdef_id = 0, t_cdef_id = 'on' WHERE aggregate_template_id = 4");
        $row = $this->read(FunctionReferenceView::AggregateOverrides)->records[0];
        self::assertSame(0, (int) $row['function_id']);
        self::assertSame('on', $row['override_flag']);
        self::assertSame(0, (int) $row['resolved']);
        foreach ([8, 99, 30] as $item) {
            if ($item === 30) {
                $this->database->insert('graph_templates_item', ['id' => 30, 'graph_template_id' => 4, 'local_graph_id' => 11, 'text_format' => 'instance-secret']);
            }
            $this->database->insert('aggregate_graph_templates_item', ['aggregate_template_id' => 4, 'graph_templates_item_id' => $item,
                'color_template' => 0, 'item_skip' => '', 'item_total' => '', 'cdef_id' => 7, 't_cdef_id' => 'on']);
        }
        $rows = $this->read(FunctionReferenceView::AggregateOverrides)->records;
        self::assertCount(4, $rows);
        foreach ($rows as $row) {
            if ((int) $row['item_id'] !== 7) {
                self::assertNull($row['name']);
            }
        }
        self::assertSame($before[1], $this->database->fetchAssociative('SELECT * FROM aggregate_graph_templates_item WHERE aggregate_template_id = 5'));
        self::assertCount(1, $this->read(FunctionReferenceView::AggregateBase)->records);
    }

    public function testStablePaginationAndEmptyAndMissingParents(): void
    {
        $this->seed();
        foreach (range(20, 144) as $id) {
            $this->database->insert('graph_templates_item', ['id' => $id, 'graph_template_id' => 4, 'text_format' => 'same-name', 'cdef_id' => 7]);
        }
        self::assertCount(101, $this->read(FunctionReferenceView::GraphCdefs, ['rows' => '100'])->records);
        self::assertCount(26, $this->read(FunctionReferenceView::GraphCdefs, ['rows' => '100', 'page' => '2'])->records);
        $first = $this->read(FunctionReferenceView::GraphCdefs, ['rows' => '10'])->records;
        $second = $this->read(FunctionReferenceView::GraphCdefs, ['rows' => '10', 'page' => '2'])->records;
        self::assertSame([], array_intersect(array_column(array_slice($first, 0, 10), 'id'), array_column(array_slice($second, 0, 10), 'id')));
        foreach (FunctionReferenceView::cases() as $view) {
            self::assertSame([], $this->read($view, ['page' => '99999'])->records);
            $this->queries = 0;
            try {
                $this->read($view, [], 99);
                self::fail('Missing parent accepted');
            } catch (CatalogParentNotFound) {
                self::assertSame(1, $this->queries);
            }
        }
    }

    public function testUnavailableStorageIsNotAnEmptySuccessfulResult(): void
    {
        $this->seed();
        $this->database->executeStatement('DROP TABLE cdef');
        $this->expectException(\Doctrine\DBAL\Exception::class);
        $this->read(FunctionReferenceView::GraphCdefs);
    }

    private function read(FunctionReferenceView $view, array $query = [], int $id = 4): CatalogPage
    {
        return $this->details->read($view, ListFilters::fromColumns($view->columns(), $query), $id);
    }
}
