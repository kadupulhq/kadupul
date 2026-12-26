<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\GraphPresentationNative;

use Doctrine\DBAL\DriverManager;
use Kadupul\Navigation\Contract\Administration\ListFilters;
use Kadupul\Navigation\Contract\GraphPresentationView;
use Kadupul\Navigation\Contract\Management\CatalogPage;
use Kadupul\Navigation\Contract\Management\CatalogParentNotFound;
use Kadupul\Navigation\Infrastructure\Persistence\DbalGraphPresentation;

const TABLES = ['graph_templates', 'graph_templates_graph', 'aggregate_graph_templates', 'aggregate_graph_templates_graph'];
const VALUES = [
    'auto_scale' => 'on', 'auto_scale_opts' => 3, 'auto_scale_log' => '', 'scale_log_units' => 'on',
    'auto_scale_rigid' => 'on', 'auto_padding' => '', 'lower_limit' => '-2.5', 'upper_limit' => '1e+6',
    'unit_value' => '1:2', 'alt_y_grid' => 'on', 'no_gridfit' => '', 'right_axis' => '2:0',
    'right_axis_label' => '<right & label>', 'right_axis_format' => 99, 'right_axis_formatter' => 'duration',
    'left_axis_formatter' => 'timestamp', 'dynamic_labels' => 'on', 'force_rules_legend' => '',
    'legend_position' => 'south', 'legend_direction' => 'bottomup', 'tab_width' => '40',
    'base_value' => 1024, 'grouping' => 'on', 'unit_exponent_value' => '-6', 'unit_length' => '8',
];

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
    $this->details = new DbalGraphPresentation($this->database);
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
        test()->database->insert('graph_templates', ['id' => $id, 'name' => '0']);
        test()->database->insert('aggregate_graph_templates', ['id' => $id, 'name' => '0', 'graph_template_id' => 5,
            'gprint_prefix' => '', 'graph_type' => 1, 'total' => 0, 'total_type' => 0, 'total_prefix' => '', 'order_type' => 0, 'user_id' => 1]);
        foreach ([false, true] as $aggregate) {
            $values = VALUES;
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
            test()->database->insert($aggregate ? 'aggregate_graph_templates_graph' : 'graph_templates_graph', $row);
        }
    }
}

test('every field sort and flag is read from its own definition with two queries', function (): void {
    seed();
    $before = [];
    foreach (TABLES as $table) {
        $before[$table] = $this->database->fetchAllAssociative('SELECT * FROM `' . $table . '`');
    }
    expect(GraphPresentationView::cases())->toHaveCount(10);
    foreach (GraphPresentationView::cases() as $view) {
        foreach (array_keys($view->columns()) as $sort) {
            foreach (['ASC', 'DESC'] as $direction) {
                $this->queries = 0;
                $page = read($view, ['sort_column' => $sort, 'sort_direction' => $direction]);
                expect($this->queries)->toBe(2)
                    ->and($page->parentName)->toBe('0')
                    ->and($page->records)->toHaveCount(count($view->fields()));
                foreach ($page->records as $row) {
                    expect(array_keys($row))->toEqualCanonicalizing(['id', ...array_keys($view->columns())]);
                    $expected = VALUES[$row['name']];
                    if ($view->isAggregate() && $row['name'] === 'base_value') {
                        $expected = 2048;
                    }
                    if ($view->isAggregate() && $row['name'] === 'lower_limit') {
                        $expected = '-9';
                    }
                    expect($row['value'])->toBe((string) $expected, $view->value . ':' . $row['name'])
                        ->and($row['override_flag'])->toBe($view->isAggregate() ? '' : 'on')
                        ->and((int) $row['definition_id'])->toBe($view->isAggregate() ? 4 : 7)
                        ->and($row['id'])->toBe(($view->isAggregate() ? '4:' : '7:') . $row['name']);
                }
                expect(json_encode($page->records))->not->toContain('foreign-template-canary');
            }
        }
    }
    foreach ($before as $table => $rows) {
        expect($this->database->fetchAllAssociative('SELECT * FROM `' . $table . '`'))->toBe($rows, $table);
    }
});

test('local graph metadata is excluded and duplicate master definitions remain distinct', function (): void {
    seed();
    $this->database->insert('graph_templates_graph', ['id' => 20, 'graph_template_id' => 4, 'local_graph_id' => 55,
        'right_axis_label' => 'instance-canary', 'auto_scale_opts' => 4]);
    $this->database->insert('graph_templates_graph', ['id' => 21, 'graph_template_id' => 4, 'local_graph_id' => 0,
        'right_axis_label' => 'second-definition', 'auto_scale_opts' => 2]);
    $rows = read(GraphPresentationView::GraphAxes, ['sort_column' => 'definition_id'])->records;
    expect($rows)->toHaveCount(10)
        ->and(json_encode($rows))->not->toContain('instance-canary')
        ->and(array_values(array_unique(array_map('intval', array_column($rows, 'definition_id')))))->toBe([7, 21]);
    $scales = read(GraphPresentationView::GraphScaling, ['filter' => 'auto_scale_opts', 'sort_column' => 'definition_id'])->records;
    expect(array_column($scales, 'value'))->toBe(['3', '2'])
        ->and(read(GraphPresentationView::AggregateAxes)->records)->toHaveCount(5);
});

test('null empty and zero and inactive overrides retain their stored meaning', function (): void {
    seed();
    foreach (['graph_templates_graph', 'aggregate_graph_templates_graph'] as $table) {
        $this->database->executeStatement('UPDATE `' . $table . '` SET right_axis = NULL, right_axis_format = 0, right_axis_label = ?, t_right_axis = NULL, t_right_axis_format = ? WHERE ' . ($table === 'graph_templates_graph' ? 'id = 7' : 'aggregate_template_id = 4'), ['', 'on']);
    }
    foreach ([GraphPresentationView::GraphAxes, GraphPresentationView::AggregateAxes] as $view) {
        $rows = array_column(read($view)->records, null, 'name');
        expect($rows['right_axis']['value'])->toBeNull()
            ->and($rows['right_axis']['override_flag'])->toBeNull()
            ->and($rows['right_axis_format']['value'])->toBe('0')
            ->and($rows['right_axis_format']['override_flag'])->toBe('on')
            ->and($rows['right_axis_label']['value'])->toBe('');
    }
    // A configured-but-inactive aggregate value is displayed without adopting a base value.
    $this->database->executeStatement("UPDATE aggregate_graph_templates_graph SET right_axis = '4:1', t_right_axis = '' WHERE aggregate_template_id = 4");
    $row = read(GraphPresentationView::AggregateAxes, ['filter' => 'right_axis'])->records;
    $axis = array_values(array_filter($row, static fn(array $record): bool => $record['name'] === 'right_axis'))[0];
    expect($axis['value'])->toBe('4:1')
        ->and($axis['override_flag'])->toBe('');
});

test('missing definition does not borrow defaults or other template metadata', function (): void {
    seed();
    $this->database->executeStatement('DELETE FROM graph_templates_graph WHERE id = 7');
    $this->database->executeStatement('DELETE FROM aggregate_graph_templates_graph WHERE aggregate_template_id = 4');
    foreach (GraphPresentationView::cases() as $view) {
        expect(read($view)->records)->toBe([], $view->value);
    }
});

test('stable composite pagination and maximum projection size', function (): void {
    seed();
    foreach (range(20, 39) as $id) {
        $this->database->insert('graph_templates_graph', ['id' => $id, 'graph_template_id' => 4, 'local_graph_id' => 0]);
    }
    expect(read(GraphPresentationView::GraphScaling, ['rows' => '100'])->records)->toHaveCount(101)
        ->and(read(GraphPresentationView::GraphScaling, ['rows' => '100', 'page' => '2'])->records)->toHaveCount(68);
    $first = read(GraphPresentationView::GraphScaling, ['rows' => '10'])->records;
    $second = read(GraphPresentationView::GraphScaling, ['rows' => '10', 'page' => '2'])->records;
    expect(array_intersect(array_column(array_slice($first, 0, 10), 'id'), array_column(array_slice($second, 0, 10), 'id')))->toBe([])
        ->and($this->database->fetchAllAssociative('SELECT * FROM graph_templates_graph WHERE graph_template_id = 4'))->toHaveCount(21);
});

test('missing parents empty pages and unavailable storage are distinct', function (): void {
    seed();
    foreach (GraphPresentationView::cases() as $view) {
        expect(read($view, ['page' => '99999'])->records)->toBe([]);
        $this->queries = 0;
        try {
            read($view, [], 99);
            $this->fail('Missing parent accepted');
        } catch (CatalogParentNotFound) {
            expect($this->queries)->toBe(1);
        }
    }
    $this->database->executeStatement('DROP TABLE aggregate_graph_templates_graph');
    $this->expectException(\Doctrine\DBAL\Exception::class);
    read(GraphPresentationView::AggregateAxes);
});

function read(GraphPresentationView $view, array $query = [], int $id = 4): CatalogPage
{
    return test()->details->read($view, ListFilters::fromColumns($view->columns(), $query), $id);
}
