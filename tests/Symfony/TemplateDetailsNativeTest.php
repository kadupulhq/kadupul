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
use Kadupul\Navigation\Contract\TemplateView;
use Kadupul\Graphing\Infrastructure\Persistence\DbalTemplateDetails;
use Kadupul\Navigation\Contract\Management\CatalogPage;
use Kadupul\Navigation\Contract\Management\CatalogParentNotFound;
use Kadupul\Navigation\Contract\Management\CatalogScreen;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class TemplateDetailsNativeTest extends TestCase
{
    private const array TABLES = ['data_template', 'data_template_data', 'data_template_rrd', 'data_input', 'data_input_fields', 'data_source_profiles', 'graph_templates', 'graph_templates_graph', 'graph_templates_item', 'snmp_query', 'snmp_query_graph', 'snmp_query_graph_rrd', 'aggregate_graph_templates', 'aggregate_graph_templates_graph'];
    private ?\PDO $admin = null;
    private string $schema = '';
    private Connection $database;
    private DbalTemplateDetails $details;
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
        $this->details = new DbalTemplateDetails($this->database);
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

    public function testAllTenViewsReadTheShippedSchemaWithEverySortAndTwoQueries(): void
    {
        $this->seed();
        self::assertCount(10, TemplateView::cases());
        foreach (TemplateView::cases() as $view) {
            foreach (array_keys($view->columns()) as $column) {
                foreach (['ASC', 'DESC'] as $direction) {
                    $this->queries = 0;
                    $page = $this->read($view, ['sort_column' => $column, 'sort_direction' => $direction]);
                    self::assertCount(1, $page->records, $view->value);
                    self::assertSame('0', $page->parentName);
                    self::assertSame(2, $this->queries);
                    self::assertEqualsCanonicalizing(array_keys($view->columns()), array_keys($page->records[0]));
                    self::assertStringNotContainsString('private-canary', json_encode($page->records));
                }
            }
            self::assertSame([], $this->read($view, ['filter' => "' OR 1=1 --"])->records);
            if (!in_array($view, [TemplateView::AggregateSettings, TemplateView::GraphAggregates], true)) {
                self::assertSame([], $this->read($view, parent: 5)->records);
            }
            try {
                $this->read($view, parent: 999);
                self::fail('Missing parent must fail.');
            } catch (CatalogParentNotFound) {
                self::assertTrue(true);
            }
        }
        self::assertSame('|host_description|', $this->read(TemplateView::GraphSettings)->records[0]['name']);
        self::assertNull($this->read(TemplateView::DataSettings)->records[0]['t_name']);
        self::assertSame('on', $this->read(TemplateView::AggregateGraph)->records[0]['t_height']);
    }

    public function testLocalAndForeignRecordsCannotBecomeTemplateMetadata(): void
    {
        $this->seed();
        $this->database->insert('graph_templates_item', ['id' => 8, 'graph_template_id' => 4, 'local_graph_id' => 9, 'task_item_id' => 7, 'text_format' => 'private-canary']);
        $this->database->insert('graph_templates_graph', ['id' => 8, 'graph_template_id' => 4, 'local_graph_id' => 9, 'title' => 'private-canary']);
        $this->database->insert('data_template_data', ['id' => 8, 'data_template_id' => 4, 'local_data_id' => 9, 'name' => 'private-canary', 'data_input_id' => 8]);
        $this->database->insert('data_input_fields', ['id' => 8, 'data_input_id' => 8, 'input_output' => 'in', 'name' => 'private-canary']);
        foreach ([TemplateView::DataGraphs, TemplateView::GraphSources, TemplateView::GraphSettings, TemplateView::DataSettings, TemplateView::DataFields] as $view) {
            self::assertCount(1, $this->read($view)->records);
            self::assertStringNotContainsString('private-canary', json_encode($this->read($view)->records));
        }
        $this->database->update('data_template_rrd', ['local_data_id' => 1, 'data_source_name' => 'private-canary'], ['id' => 7]);
        self::assertSame([], $this->read(TemplateView::DataGraphs)->records);
        $record = $this->read(TemplateView::GraphSources)->records[0];
        self::assertSame(7, (int) $record['source_id']);
        self::assertNull($record['source']);
        self::assertNull($record['template']);
        self::assertNull($record['template_id']);
    }

    public function testCompositeQueryMappingsHaveStablePaginationAndPreserveOrphans(): void
    {
        $this->seed();
        for ($id = 8; $id <= 31; ++$id) {
            $this->database->insert('snmp_query_graph_rrd', ['snmp_query_graph_id' => 7, 'data_template_id' => 4, 'data_template_rrd_id' => $id, 'snmp_field_name' => 'field']);
        }
        $ids = [];
        foreach (['1', '2', '3'] as $page) {
            $records = $this->read(TemplateView::DataQueries, ['rows' => '10', 'page' => $page])->records;
            self::assertLessThanOrEqual(11, count($records));
            $ids = [...$ids, ...array_map('intval', array_column(array_slice($records, 0, 10), 'source_id'))];
        }
        self::assertSame(range(7, 31), $ids);
        $this->database->delete('snmp_query_graph', ['id' => 7]);
        self::assertCount(25, $this->read(TemplateView::DataQueries)->records);
        self::assertNull($this->read(TemplateView::DataQueries)->records[0]['name']);
    }

    public function testDatabaseFailureIsNotAnEmptySuccessfulList(): void
    {
        $this->seed();
        $this->database->executeStatement('DROP TABLE data_input_fields');
        $this->expectException(\Doctrine\DBAL\Exception::class);
        $this->read(TemplateView::DataFields);
    }

    private function read(TemplateView $view, array $query = [], int $parent = 4): CatalogPage
    {
        return $this->details->read($view, ListFilters::fromColumns($view->columns(), $query), $parent);
    }

    private function seed(): void
    {
        foreach ([4, 5] as $id) {
            $this->database->insert('data_template', ['id' => $id, 'name' => '0']);
            $this->database->insert('graph_templates', ['id' => $id, 'name' => '0']);
            $this->database->insert('aggregate_graph_templates', ['id' => $id, 'name' => '0', 'graph_template_id' => $id === 4 ? 4 : 5, 'gprint_prefix' => '|host_description|', 'graph_type' => 1, 'total' => 0, 'total_type' => 0, 'total_prefix' => '', 'order_type' => 1, 'user_id' => 1]);
        }
        $this->database->insert('data_input', ['id' => 7, 'name' => 'input', 'input_string' => 'private-canary']);
        $this->database->insert('data_template_data', ['id' => 7, 'data_template_id' => 4, 'name' => '|host_description|', 'data_input_id' => 7]);
        $this->database->insert('data_input_fields', ['id' => 7, 'name' => 'field', 'data_input_id' => 7, 'data_name' => 'token', 'input_output' => 'in']);
        $this->database->insert('data_template_rrd', ['id' => 7, 'data_template_id' => 4, 'data_source_name' => 'source']);
        $this->database->insert('graph_templates_item', ['id' => 7, 'graph_template_id' => 4, 'task_item_id' => 7, 'text_format' => 'item']);
        $this->database->insert('graph_templates_graph', ['id' => 7, 'graph_template_id' => 4, 'title' => '|host_description|']);
        $this->database->insert('snmp_query', ['id' => 7, 'name' => 'query']);
        $this->database->insert('snmp_query_graph', ['id' => 7, 'name' => 'mapping', 'snmp_query_id' => 7, 'graph_template_id' => 4]);
        $this->database->insert('snmp_query_graph_rrd', ['snmp_query_graph_id' => 7, 'data_template_id' => 4, 'data_template_rrd_id' => 7, 'snmp_field_name' => 'field']);
        $this->database->insert('aggregate_graph_templates_graph', ['aggregate_template_id' => 4, 't_height' => 'on']);
    }
}
