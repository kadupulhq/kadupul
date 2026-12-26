<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\TemplateDetailsNative;

use Doctrine\DBAL\DriverManager;
use Kadupul\Graphing\Infrastructure\Persistence\DbalTemplateDetails;
use Kadupul\Navigation\Contract\Administration\ListFilters;
use Kadupul\Navigation\Contract\Management\CatalogPage;
use Kadupul\Navigation\Contract\Management\CatalogParentNotFound;
use Kadupul\Navigation\Contract\TemplateView;

const TABLES = ['data_template', 'data_template_data', 'data_template_rrd', 'data_input', 'data_input_fields', 'data_source_profiles', 'graph_templates', 'graph_templates_graph', 'graph_templates_item', 'snmp_query', 'snmp_query_graph', 'snmp_query_graph_rrd', 'aggregate_graph_templates', 'aggregate_graph_templates_graph'];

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
    $this->details = new DbalTemplateDetails($this->database);
});

afterEach(function (): void {
    if (isset($this->database)) {
        $this->database->close();
    }
    if ($this->admin !== null && $this->schema !== '') {
        $this->admin->exec('DROP DATABASE IF EXISTS `' . $this->schema . '`');
    }
});

test('all ten views read the shipped schema with every sort and two queries', function (): void {
    seed();
    expect(TemplateView::cases())->toHaveCount(10);
    foreach (TemplateView::cases() as $view) {
        foreach (array_keys($view->columns()) as $column) {
            foreach (['ASC', 'DESC'] as $direction) {
                $this->queries = 0;
                $page = read($view, ['sort_column' => $column, 'sort_direction' => $direction]);
                expect($page->records)->toHaveCount(1, $view->value)
                    ->and($page->parentName)->toBe('0')
                    ->and($this->queries)->toBe(2)
                    ->and(array_keys($page->records[0]))->toEqualCanonicalizing(array_keys($view->columns()))
                    ->and(json_encode($page->records))->not->toContain('private-canary');
            }
        }
        expect(read($view, ['filter' => "' OR 1=1 --"])->records)->toBe([]);
        if (!in_array($view, [TemplateView::AggregateSettings, TemplateView::GraphAggregates], true)) {
            expect(read($view, parent: 5)->records)->toBe([]);
        }
        try {
            read($view, parent: 999);
            $this->fail('Missing parent must fail.');
        } catch (CatalogParentNotFound) {
            expect(true)->toBeTrue();
        }
    }
    expect(read(TemplateView::GraphSettings)->records[0]['name'])->toBe('|host_description|')
        ->and(read(TemplateView::DataSettings)->records[0]['t_name'])->toBeNull()
        ->and(read(TemplateView::AggregateGraph)->records[0]['t_height'])->toBe('on');
});

test('local and foreign records cannot become template metadata', function (): void {
    seed();
    $this->database->insert('graph_templates_item', ['id' => 8, 'graph_template_id' => 4, 'local_graph_id' => 9, 'task_item_id' => 7, 'text_format' => 'private-canary']);
    $this->database->insert('graph_templates_graph', ['id' => 8, 'graph_template_id' => 4, 'local_graph_id' => 9, 'title' => 'private-canary']);
    $this->database->insert('data_template_data', ['id' => 8, 'data_template_id' => 4, 'local_data_id' => 9, 'name' => 'private-canary', 'data_input_id' => 8]);
    $this->database->insert('data_input_fields', ['id' => 8, 'data_input_id' => 8, 'input_output' => 'in', 'name' => 'private-canary']);
    foreach ([TemplateView::DataGraphs, TemplateView::GraphSources, TemplateView::GraphSettings, TemplateView::DataSettings, TemplateView::DataFields] as $view) {
        expect(read($view)->records)->toHaveCount(1)
            ->and(json_encode(read($view)->records))->not->toContain('private-canary');
    }
    $this->database->update('data_template_rrd', ['local_data_id' => 1, 'data_source_name' => 'private-canary'], ['id' => 7]);
    expect(read(TemplateView::DataGraphs)->records)->toBe([]);
    $record = read(TemplateView::GraphSources)->records[0];
    expect((int) $record['source_id'])->toBe(7)
        ->and($record['source'])->toBeNull()
        ->and($record['template'])->toBeNull()
        ->and($record['template_id'])->toBeNull();
});

test('composite query mappings have stable pagination and preserve orphans', function (): void {
    seed();
    for ($id = 8; $id <= 31; ++$id) {
        $this->database->insert('snmp_query_graph_rrd', ['snmp_query_graph_id' => 7, 'data_template_id' => 4, 'data_template_rrd_id' => $id, 'snmp_field_name' => 'field']);
    }
    $ids = [];
    foreach (['1', '2', '3'] as $page) {
        $records = read(TemplateView::DataQueries, ['rows' => '10', 'page' => $page])->records;
        expect(count($records))->toBeLessThanOrEqual(11);
        $ids = [...$ids, ...array_map('intval', array_column(array_slice($records, 0, 10), 'source_id'))];
    }
    expect($ids)->toBe(range(7, 31));
    $this->database->delete('snmp_query_graph', ['id' => 7]);
    expect(read(TemplateView::DataQueries)->records)->toHaveCount(25)
        ->and(read(TemplateView::DataQueries)->records[0]['name'])->toBeNull();
});

test('database failure is not an empty successful list', function (): void {
    seed();
    $this->database->executeStatement('DROP TABLE data_input_fields');
    $this->expectException(\Doctrine\DBAL\Exception::class);
    read(TemplateView::DataFields);
});

function read(TemplateView $view, array $query = [], int $parent = 4): CatalogPage
{
    return test()->details->read($view, ListFilters::fromColumns($view->columns(), $query), $parent);
}

function seed(): void
{
    foreach ([4, 5] as $id) {
        test()->database->insert('data_template', ['id' => $id, 'name' => '0']);
        test()->database->insert('graph_templates', ['id' => $id, 'name' => '0']);
        test()->database->insert('aggregate_graph_templates', ['id' => $id, 'name' => '0', 'graph_template_id' => $id === 4 ? 4 : 5, 'gprint_prefix' => '|host_description|', 'graph_type' => 1, 'total' => 0, 'total_type' => 0, 'total_prefix' => '', 'order_type' => 1, 'user_id' => 1]);
    }
    test()->database->insert('data_input', ['id' => 7, 'name' => 'input', 'input_string' => 'private-canary']);
    test()->database->insert('data_template_data', ['id' => 7, 'data_template_id' => 4, 'name' => '|host_description|', 'data_input_id' => 7]);
    test()->database->insert('data_input_fields', ['id' => 7, 'name' => 'field', 'data_input_id' => 7, 'data_name' => 'token', 'input_output' => 'in']);
    test()->database->insert('data_template_rrd', ['id' => 7, 'data_template_id' => 4, 'data_source_name' => 'source']);
    test()->database->insert('graph_templates_item', ['id' => 7, 'graph_template_id' => 4, 'task_item_id' => 7, 'text_format' => 'item']);
    test()->database->insert('graph_templates_graph', ['id' => 7, 'graph_template_id' => 4, 'title' => '|host_description|']);
    test()->database->insert('snmp_query', ['id' => 7, 'name' => 'query']);
    test()->database->insert('snmp_query_graph', ['id' => 7, 'name' => 'mapping', 'snmp_query_id' => 7, 'graph_template_id' => 4]);
    test()->database->insert('snmp_query_graph_rrd', ['snmp_query_graph_id' => 7, 'data_template_id' => 4, 'data_template_rrd_id' => 7, 'snmp_field_name' => 'field']);
    test()->database->insert('aggregate_graph_templates_graph', ['aggregate_template_id' => 4, 't_height' => 'on']);
}
