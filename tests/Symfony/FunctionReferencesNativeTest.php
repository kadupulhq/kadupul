<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\FunctionReferencesNative;

use Doctrine\DBAL\DriverManager;
use Kadupul\Navigation\Contract\Administration\ListFilters;
use Kadupul\Navigation\Contract\FunctionReferenceView;
use Kadupul\Navigation\Contract\Management\CatalogPage;
use Kadupul\Navigation\Contract\Management\CatalogParentNotFound;
use Kadupul\Navigation\Infrastructure\Persistence\DbalFunctionReferences;

const TABLES = ['host_template', 'host_template_graph', 'data_template', 'data_template_rrd', 'graph_templates', 'graph_templates_item', 'snmp_query', 'snmp_query_graph', 'aggregate_graph_templates', 'aggregate_graph_templates_item', 'cdef', 'vdef'];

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
    $this->details = new DbalFunctionReferences($this->database);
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
        foreach (['host_template', 'data_template', 'graph_templates', 'snmp_query'] as $table) {
            test()->database->insert($table, ['id' => $id, 'name' => '0']);
        }
        test()->database->insert('aggregate_graph_templates', ['id' => $id, 'name' => '0', 'graph_template_id' => $id,
            'gprint_prefix' => '', 'graph_type' => 1, 'total' => 0, 'total_type' => 0, 'total_prefix' => '', 'order_type' => 0, 'user_id' => 1]);
        test()->database->insert('cdef', ['id' => $id + 3, 'name' => '<cdef-' . $id . '>']);
        test()->database->insert('vdef', ['id' => $id + 3, 'name' => '<vdef-' . $id . '>']);
        test()->database->insert('data_template_rrd', ['id' => $id + 3, 'data_template_id' => $id, 'data_source_name' => 'source-' . $id]);
        test()->database->insert('graph_templates_item', ['id' => $id + 3, 'graph_template_id' => $id, 'task_item_id' => $id + 3,
            'cdef_id' => $id + 3, 'vdef_id' => $id + 3, 'text_format' => 'item-' . $id, 'sequence' => 3, 'value' => 'private-canary']);
        test()->database->insert('host_template_graph', ['host_template_id' => $id, 'graph_template_id' => $id]);
        test()->database->insert('snmp_query_graph', ['id' => $id + 3, 'snmp_query_id' => $id, 'graph_template_id' => $id, 'name' => 'mapping']);
        test()->database->insert('aggregate_graph_templates_item', ['aggregate_template_id' => $id, 'graph_templates_item_id' => $id + 3,
            'sequence' => 9, 'color_template' => 0, 'cdef_id' => $id + 3, 't_cdef_id' => '', 'item_skip' => '', 'item_total' => '']);
    }
}

test('every projection and sort uses two bounded queries', function (): void {
    seed();
    $before = $this->database->fetchAllAssociative('SELECT * FROM graph_templates_item ORDER BY id');
    $overrides = $this->database->fetchAllAssociative('SELECT * FROM aggregate_graph_templates_item ORDER BY aggregate_template_id');
    expect(FunctionReferenceView::cases())->toHaveCount(10);
    foreach (FunctionReferenceView::cases() as $view) {
        foreach (array_keys($view->columns()) as $sort) {
            foreach (['ASC', 'DESC'] as $direction) {
                $this->queries = 0;
                $page = read($view, ['sort_column' => $sort, 'sort_direction' => $direction]);
                expect($this->queries)->toBe(2)
                    ->and($page->parentName)->toBe('0')
                    ->and($page->records)->toHaveCount(1, $view->value);
                $row = $page->records[0];
                expect(array_keys($row))->toEqualCanonicalizing(array_keys($view->columns()))
                    ->and((int) $row['function_id'])->toBe(7)
                    ->and((int) $row['item_id'])->toBe(7)
                    ->and((int) $row['graph_template_id'])->toBe(4)
                    ->and((int) $row['resolved'])->toBe(1)
                    ->and($row['name'])->toBe('item-4')
                    ->and(json_encode($row))->not->toContain('private-canary');
            }
        }
    }
    expect($this->database->fetchAllAssociative('SELECT * FROM graph_templates_item ORDER BY id'))->toBe($before)
        ->and($this->database->fetchAllAssociative('SELECT * FROM aggregate_graph_templates_item ORDER BY aggregate_template_id'))->toBe($overrides)
        ->and(read(FunctionReferenceView::GraphCdefs)->records[0]['function_name'])->toBe('<cdef-4>')
        ->and(read(FunctionReferenceView::GraphVdefs)->records[0]['function_name'])->toBe('<vdef-4>')
        ->and((int) read(FunctionReferenceView::AggregateOverrides)->records[0]['sequence'])->toBe(9);
});

test('repeated query mappings do not multiply items and local instances are excluded', function (): void {
    seed();
    $this->database->insert('snmp_query_graph', ['id' => 20, 'snmp_query_id' => 4, 'graph_template_id' => 4, 'name' => 'same graph']);
    $this->database->insert('graph_templates_item', ['id' => 30, 'graph_template_id' => 4, 'local_graph_id' => 99, 'cdef_id' => 7, 'vdef_id' => 7, 'task_item_id' => 7, 'text_format' => 'local-instance']);
    foreach (FunctionReferenceView::cases() as $view) {
        expect(read($view)->records)->toHaveCount(1, $view->value);
    }
    $this->database->executeStatement('UPDATE data_template_rrd SET local_data_id = 55 WHERE id = 7');
    expect(read(FunctionReferenceView::DataCdefs)->records)->toBe([])
        ->and(read(FunctionReferenceView::DataVdefs)->records)->toBe([])
        ->and(read(FunctionReferenceView::GraphCdefs)->records)->toHaveCount(1);
});

test('missing function references remain visible and zero selections are excluded', function (): void {
    seed();
    $this->database->executeStatement('DELETE FROM cdef WHERE id = 7');
    $this->database->executeStatement('DELETE FROM vdef WHERE id = 7');
    foreach (FunctionReferenceView::cases() as $view) {
        $row = read($view)->records[0];
        expect((int) $row['function_id'])->toBe(7)
            ->and($row['function_name'])->toBeNull()
            ->and((int) $row['resolved'])->toBe(0);
    }
    $this->database->executeStatement('UPDATE graph_templates_item SET cdef_id = 0, vdef_id = 0 WHERE id = 7');
    expect(read(FunctionReferenceView::GraphCdefs)->records)->toBe([])
        ->and(read(FunctionReferenceView::GraphVdefs)->records)->toBe([]);
});

test('aggregate overrides retain inactive zero missing and foreign item selections', function (): void {
    seed();
    $before = $this->database->fetchAllAssociative('SELECT * FROM aggregate_graph_templates_item ORDER BY aggregate_template_id');
    $row = read(FunctionReferenceView::AggregateOverrides)->records[0];
    expect($row['override_flag'])->toBe('')
        ->and($row['id'])->toBe('4:7');
    $this->database->executeStatement("UPDATE aggregate_graph_templates_item SET cdef_id = 0, t_cdef_id = 'on' WHERE aggregate_template_id = 4");
    $row = read(FunctionReferenceView::AggregateOverrides)->records[0];
    expect((int) $row['function_id'])->toBe(0)
        ->and($row['override_flag'])->toBe('on')
        ->and((int) $row['resolved'])->toBe(0);
    foreach ([8, 99, 30] as $item) {
        if ($item === 30) {
            $this->database->insert('graph_templates_item', ['id' => 30, 'graph_template_id' => 4, 'local_graph_id' => 11, 'text_format' => 'instance-secret']);
        }
        $this->database->insert('aggregate_graph_templates_item', ['aggregate_template_id' => 4, 'graph_templates_item_id' => $item,
            'color_template' => 0, 'item_skip' => '', 'item_total' => '', 'cdef_id' => 7, 't_cdef_id' => 'on']);
    }
    $rows = read(FunctionReferenceView::AggregateOverrides)->records;
    expect($rows)->toHaveCount(4);
    foreach ($rows as $row) {
        if ((int) $row['item_id'] !== 7) {
            expect($row['name'])->toBeNull();
        }
    }
    expect($this->database->fetchAssociative('SELECT * FROM aggregate_graph_templates_item WHERE aggregate_template_id = 5'))->toBe($before[1])
        ->and(read(FunctionReferenceView::AggregateBase)->records)->toHaveCount(1);
});

test('stable pagination and empty and missing parents', function (): void {
    seed();
    foreach (range(20, 144) as $id) {
        $this->database->insert('graph_templates_item', ['id' => $id, 'graph_template_id' => 4, 'text_format' => 'same-name', 'cdef_id' => 7]);
    }
    expect(read(FunctionReferenceView::GraphCdefs, ['rows' => '100'])->records)->toHaveCount(101)
        ->and(read(FunctionReferenceView::GraphCdefs, ['rows' => '100', 'page' => '2'])->records)->toHaveCount(26);
    $first = read(FunctionReferenceView::GraphCdefs, ['rows' => '10'])->records;
    $second = read(FunctionReferenceView::GraphCdefs, ['rows' => '10', 'page' => '2'])->records;
    expect(array_intersect(array_column(array_slice($first, 0, 10), 'id'), array_column(array_slice($second, 0, 10), 'id')))->toBe([]);
    foreach (FunctionReferenceView::cases() as $view) {
        expect(read($view, ['page' => '99999'])->records)->toBe([]);
        $this->queries = 0;
        try {
            read($view, [], 99);
            $this->fail('Missing parent accepted');
        } catch (CatalogParentNotFound) {
            expect($this->queries)->toBe(1);
        }
    }
});

test('unavailable storage is not an empty successful result', function (): void {
    seed();
    $this->database->executeStatement('DROP TABLE cdef');
    $this->expectException(\Doctrine\DBAL\Exception::class);
    read(FunctionReferenceView::GraphCdefs);
});

function read(FunctionReferenceView $view, array $query = [], int $id = 4): CatalogPage
{
    return test()->details->read($view, ListFilters::fromColumns($view->columns(), $query), $id);
}
