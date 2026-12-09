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
use Kadupul\Navigation\Contract\GraphPresentationView;
use Kadupul\Navigation\Infrastructure\Persistence\DbalGraphPresentation;
use Kadupul\Navigation\Contract\Management\CatalogPage;
use Kadupul\Navigation\Contract\Management\CatalogParentNotFound;
use PHPUnit\Framework\TestCase;

final class GraphPresentationNativeTest extends TestCase
{
    private const array TABLES = ['graph_templates', 'graph_templates_graph', 'aggregate_graph_templates', 'aggregate_graph_templates_graph'];
    private ?\PDO $admin = null;
    private string $schema = '';
    private Connection $database;
    private DbalGraphPresentation $details;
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
        $this->details = new DbalGraphPresentation($this->database);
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

    private const array VALUES = [
        'auto_scale' => 'on', 'auto_scale_opts' => 3, 'auto_scale_log' => '', 'scale_log_units' => 'on',
        'auto_scale_rigid' => 'on', 'auto_padding' => '', 'lower_limit' => '-2.5', 'upper_limit' => '1e+6',
        'unit_value' => '1:2', 'alt_y_grid' => 'on', 'no_gridfit' => '', 'right_axis' => '2:0',
        'right_axis_label' => '<right & label>', 'right_axis_format' => 99, 'right_axis_formatter' => 'duration',
        'left_axis_formatter' => 'timestamp', 'dynamic_labels' => 'on', 'force_rules_legend' => '',
        'legend_position' => 'south', 'legend_direction' => 'bottomup', 'tab_width' => '40',
        'base_value' => 1024, 'grouping' => 'on', 'unit_exponent_value' => '-6', 'unit_length' => '8',
    ];

    private function seed(): void
    {
        foreach ([4, 5] as $id) {
            $this->database->insert('graph_templates', ['id' => $id, 'name' => '0']);
            $this->database->insert('aggregate_graph_templates', ['id' => $id, 'name' => '0', 'graph_template_id' => 5,
                'gprint_prefix' => '', 'graph_type' => 1, 'total' => 0, 'total_type' => 0, 'total_prefix' => '', 'order_type' => 0, 'user_id' => 1]);
            foreach ([false, true] as $aggregate) {
                $values = self::VALUES;
                if ($id === 5) {
                    $values['right_axis_label'] = 'foreign-template-canary';
                }
                if ($aggregate) {
                    $values['base_value'] = 2048;
                    $values['lower_limit'] = '-9';
                }
                $row = $aggregate ? ['aggregate_template_id' => $id] : ['id' => $id + 3, 'graph_template_id' => $id, 'local_graph_id' => 0];
                foreach ($values as $field => $value) {
                    $row['`' . $field . '`'] = $value;
                    $row['t_' . $field] = $aggregate ? '' : 'on';
                }
                $this->database->insert($aggregate ? 'aggregate_graph_templates_graph' : 'graph_templates_graph', $row);
            }
        }
    }

    public function testEveryFieldSortAndFlagIsReadFromItsOwnDefinitionWithTwoQueries(): void
    {
        $this->seed();
        $before = [];
        foreach (self::TABLES as $table) {
            $before[$table] = $this->database->fetchAllAssociative('SELECT * FROM `' . $table . '`');
        }
        self::assertCount(10, GraphPresentationView::cases());
        foreach (GraphPresentationView::cases() as $view) {
            foreach (array_keys($view->columns()) as $sort) {
                foreach (['ASC', 'DESC'] as $direction) {
                    $this->queries = 0;
                    $page = $this->read($view, ['sort_column' => $sort, 'sort_direction' => $direction]);
                    self::assertSame(2, $this->queries);
                    self::assertSame('0', $page->parentName);
                    self::assertCount(count($view->fields()), $page->records);
                    foreach ($page->records as $row) {
                        self::assertEqualsCanonicalizing(['id', ...array_keys($view->columns())], array_keys($row));
                        $expected = self::VALUES[$row['name']];
                        if ($view->isAggregate() && $row['name'] === 'base_value') {
                            $expected = 2048;
                        }
                        if ($view->isAggregate() && $row['name'] === 'lower_limit') {
                            $expected = '-9';
                        }
                        self::assertSame((string) $expected, $row['value'], $view->value . ':' . $row['name']);
                        self::assertSame($view->isAggregate() ? '' : 'on', $row['override_flag']);
                        self::assertSame($view->isAggregate() ? 4 : 7, (int) $row['definition_id']);
                        self::assertSame(($view->isAggregate() ? '4:' : '7:') . $row['name'], $row['id']);
                    }
                    self::assertStringNotContainsString('foreign-template-canary', json_encode($page->records));
                }
            }
        }
        foreach ($before as $table => $rows) {
            self::assertSame($rows, $this->database->fetchAllAssociative('SELECT * FROM `' . $table . '`'), $table);
        }
    }

    public function testLocalGraphMetadataIsExcludedAndDuplicateMasterDefinitionsRemainDistinct(): void
    {
        $this->seed();
        $this->database->insert('graph_templates_graph', ['id' => 20, 'graph_template_id' => 4, 'local_graph_id' => 55,
            'right_axis_label' => 'instance-canary', 'auto_scale_opts' => 4]);
        $this->database->insert('graph_templates_graph', ['id' => 21, 'graph_template_id' => 4, 'local_graph_id' => 0,
            'right_axis_label' => 'second-definition', 'auto_scale_opts' => 2]);
        $rows = $this->read(GraphPresentationView::GraphAxes, ['sort_column' => 'definition_id'])->records;
        self::assertCount(10, $rows);
        self::assertStringNotContainsString('instance-canary', json_encode($rows));
        self::assertSame([7, 21], array_values(array_unique(array_map('intval', array_column($rows, 'definition_id')))));
        $scales = $this->read(GraphPresentationView::GraphScaling, ['filter' => 'auto_scale_opts', 'sort_column' => 'definition_id'])->records;
        self::assertSame(['3', '2'], array_column($scales, 'value'));
        self::assertCount(5, $this->read(GraphPresentationView::AggregateAxes)->records);
    }

    public function testNullEmptyAndZeroAndInactiveOverridesRetainTheirStoredMeaning(): void
    {
        $this->seed();
        foreach (['graph_templates_graph', 'aggregate_graph_templates_graph'] as $table) {
            $this->database->executeStatement('UPDATE `' . $table . '` SET right_axis = NULL, right_axis_format = 0, right_axis_label = ?, t_right_axis = NULL, t_right_axis_format = ? WHERE ' . ($table === 'graph_templates_graph' ? 'id = 7' : 'aggregate_template_id = 4'), ['', 'on']);
        }
        foreach ([GraphPresentationView::GraphAxes, GraphPresentationView::AggregateAxes] as $view) {
            $rows = array_column($this->read($view)->records, null, 'name');
            self::assertNull($rows['right_axis']['value']);
            self::assertNull($rows['right_axis']['override_flag']);
            self::assertSame('0', $rows['right_axis_format']['value']);
            self::assertSame('on', $rows['right_axis_format']['override_flag']);
            self::assertSame('', $rows['right_axis_label']['value']);
        }
        // A configured-but-inactive aggregate value is displayed without adopting a base value.
        $this->database->executeStatement("UPDATE aggregate_graph_templates_graph SET right_axis = '4:1', t_right_axis = '' WHERE aggregate_template_id = 4");
        $row = $this->read(GraphPresentationView::AggregateAxes, ['filter' => 'right_axis'])->records;
        $axis = array_values(array_filter($row, static fn(array $record): bool => $record['name'] === 'right_axis'))[0];
        self::assertSame('4:1', $axis['value']);
        self::assertSame('', $axis['override_flag']);
    }

    public function testMissingDefinitionDoesNotBorrowDefaultsOrOtherTemplateMetadata(): void
    {
        $this->seed();
        $this->database->executeStatement('DELETE FROM graph_templates_graph WHERE id = 7');
        $this->database->executeStatement('DELETE FROM aggregate_graph_templates_graph WHERE aggregate_template_id = 4');
        foreach (GraphPresentationView::cases() as $view) {
            self::assertSame([], $this->read($view)->records, $view->value);
        }
    }

    public function testStableCompositePaginationAndMaximumProjectionSize(): void
    {
        $this->seed();
        foreach (range(20, 39) as $id) {
            $this->database->insert('graph_templates_graph', ['id' => $id, 'graph_template_id' => 4, 'local_graph_id' => 0]);
        }
        self::assertCount(101, $this->read(GraphPresentationView::GraphScaling, ['rows' => '100'])->records);
        self::assertCount(68, $this->read(GraphPresentationView::GraphScaling, ['rows' => '100', 'page' => '2'])->records);
        $first = $this->read(GraphPresentationView::GraphScaling, ['rows' => '10'])->records;
        $second = $this->read(GraphPresentationView::GraphScaling, ['rows' => '10', 'page' => '2'])->records;
        self::assertSame([], array_intersect(array_column(array_slice($first, 0, 10), 'id'), array_column(array_slice($second, 0, 10), 'id')));
        self::assertCount(21, $this->database->fetchAllAssociative('SELECT * FROM graph_templates_graph WHERE graph_template_id = 4'));
    }

    public function testMissingParentsEmptyPagesAndUnavailableStorageAreDistinct(): void
    {
        $this->seed();
        foreach (GraphPresentationView::cases() as $view) {
            self::assertSame([], $this->read($view, ['page' => '99999'])->records);
            $this->queries = 0;
            try {
                $this->read($view, [], 99);
                self::fail('Missing parent accepted');
            } catch (CatalogParentNotFound) {
                self::assertSame(1, $this->queries);
            }
        }
        $this->database->executeStatement('DROP TABLE aggregate_graph_templates_graph');
        $this->expectException(\Doctrine\DBAL\Exception::class);
        $this->read(GraphPresentationView::AggregateAxes);
    }

    private function read(GraphPresentationView $view, array $query = [], int $id = 4): CatalogPage
    {
        return $this->details->read($view, ListFilters::fromColumns($view->columns(), $query), $id);
    }
}
