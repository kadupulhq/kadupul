<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\TemplateDependenciesNative;

use Doctrine\DBAL\DriverManager;
use Kadupul\Navigation\Contract\Administration\ListFilters;
use Kadupul\Navigation\Contract\Management\CatalogPage;
use Kadupul\Navigation\Contract\Management\CatalogParentNotFound;
use Kadupul\Navigation\Contract\TemplateDependencyView;
use Kadupul\Navigation\Infrastructure\Persistence\DbalTemplateDependencies;

const TABLES = ['host_template', 'host_template_graph', 'automation_templates', 'data_template', 'data_template_data', 'data_source_profiles', 'data_source_profiles_cf', 'data_source_profiles_rra', 'data_input', 'data_input_fields', 'data_input_data', 'data_template_rrd', 'graph_templates', 'graph_templates_item', 'graph_templates_gprint', 'snmp_query', 'snmp_query_graph', 'snmp_query_graph_sv', 'snmp_query_graph_rrd_sv'];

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
    $this->details = new DbalTemplateDependencies($this->database);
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
        $child = $id + 3;
        foreach (['host_template', 'data_template', 'graph_templates', 'snmp_query'] as $table) {
            test()->database->insert($table, ['id' => $id, 'name' => '0']);
        }
        test()->database->insert('automation_templates', ['id' => $child, 'host_template' => $id, 'availability_method' => 2, 'sysDescr' => '<description>', 'sysName' => 'selector-' . $id, 'sysOid' => '.1.3.6', 'sequence' => 3]);
        test()->database->insert('data_source_profiles', ['id' => $child, 'name' => 'profile-' . $id, 'step' => 30, 'heartbeat' => 120, 'x_files_factor' => 0.75, '`default`' => 'on']);
        test()->database->insert('data_source_profiles_cf', ['data_source_profile_id' => $child, 'consolidation_function_id' => 1]);
        test()->database->insert('data_source_profiles_rra', ['id' => $child, 'name' => 'archive-' . $id, 'data_source_profile_id' => $child, 'steps' => 12, '`rows`' => 800, 'timespan' => 86400]);
        test()->database->insert('data_input', ['id' => $child, 'name' => 'input-' . $id, 'input_string' => 'private-canary']);
        test()->database->insert('data_template_data', ['id' => $child, 'data_template_id' => $id, 'local_data_id' => 0, 'data_input_id' => $child, 'data_source_profile_id' => $child]);
        test()->database->insert('data_input_fields', ['id' => $child, 'data_input_id' => $child, 'name' => 'field-' . $id, 'data_name' => 'out', 'input_output' => 'out', 'sequence' => 2]);
        test()->database->insert('data_input_data', ['data_input_field_id' => $child, 'data_template_data_id' => $child, 'value' => 'private-canary']);
        test()->database->insert('data_template_rrd', ['id' => $child, 'data_template_id' => $id, 'data_source_name' => 'source-' . $id, 'data_input_field_id' => $child, 'data_source_type_id' => 1, 'rrd_minimum' => '-3', 'rrd_maximum' => 'U', 'rrd_heartbeat' => 600]);
        test()->database->insert('graph_templates_gprint', ['id' => $child, 'name' => 'format-' . $id, 'gprint_text' => '%6.2lf%s']);
        test()->database->insert('graph_templates_item', ['id' => $child, 'graph_template_id' => $id, 'text_format' => 'item-' . $id, 'task_item_id' => $child, 'gprint_id' => $child]);
        test()->database->insert('host_template_graph', ['host_template_id' => $id, 'graph_template_id' => $id]);
        test()->database->insert('snmp_query_graph', ['id' => $child, 'snmp_query_id' => $id, 'name' => 'mapping-' . $id, 'graph_template_id' => $id]);
        test()->database->insert('snmp_query_graph_sv', ['id' => $child, 'snmp_query_graph_id' => $child, 'sequence' => 4, 'field_name' => 'title', 'text' => '<suggestion>']);
        test()->database->insert('snmp_query_graph_rrd_sv', ['id' => $child, 'snmp_query_graph_id' => $child, 'data_template_id' => $id, 'sequence' => 5, 'field_name' => 'name', 'text' => '|host_description|']);
    }
}

test('every view projection sort and query budget against the shipped schema', function (): void {
    seed();
    expect(TemplateDependencyView::cases())->toHaveCount(10);
    foreach (TemplateDependencyView::cases() as $view) {
        foreach (array_keys($view->columns()) as $sort) {
            foreach (['ASC', 'DESC'] as $direction) {
                $this->queries = 0;
                $page = read($view, ['sort_column' => $sort, 'sort_direction' => $direction]);
                expect($this->queries)->toBe(2, $view->value)
                    ->and($page->parentName)->toBe('0')
                    ->and($page->records)->toHaveCount(1, $view->value)
                    ->and(array_keys($page->records[0]))->toEqualCanonicalizing(array_keys($view->columns()))
                    ->and(json_encode($page->records))->not->toContain('private-canary');
            }
        }
    }
    $profile = read(TemplateDependencyView::ProfileSettings)->records[0];
    expect(array_map('intval', [$profile['step'], $profile['heartbeat']]))->toBe([30, 120])
        ->and((float) $profile['x_files_factor'])->toBe(0.75)
        ->and($profile['is_default'])->toBe('on');
    $archive = read(TemplateDependencyView::ProfileRetention)->records[0];
    expect(array_map('intval', [$archive['steps'], $archive['archive_rows'], $archive['timespan']]))->toBe([12, 800, 86400])
        ->and((int) read(TemplateDependencyView::ProfileFunctions)->records[0]['function_id'])->toBe(1)
        ->and(read(TemplateDependencyView::GraphSuggestions)->records[0]['value'])->toBe('<suggestion>')
        ->and(read(TemplateDependencyView::DataSuggestions)->records[0]['value'])->toBe('|host_description|')
        ->and(read(TemplateDependencyView::DevicePrints)->records[0]['format_text'])->toBe('%6.2lf%s');
    $source = read(TemplateDependencyView::DeviceSources)->records[0];
    expect([$source['source_name'], $source['minimum'], $source['maximum']])->toBe(['source-4', '-3', 'U'])
        ->and((int) $source['heartbeat'])->toBe(600);
});

test('duplicate and local template metadata do not multiply profile definitions', function (): void {
    seed();
    $this->database->insert('data_template_data', ['id' => 20, 'data_template_id' => 4, 'data_input_id' => 7, 'data_source_profile_id' => 7]);
    $this->database->insert('data_template_data', ['id' => 21, 'data_template_id' => 4, 'local_data_id' => 99, 'data_source_profile_id' => 8]);
    expect(read(TemplateDependencyView::ProfileSettings)->records)->toHaveCount(2)
        ->and(read(TemplateDependencyView::ProfileFunctions)->records)->toHaveCount(1)
        ->and(read(TemplateDependencyView::ProfileRetention)->records)->toHaveCount(1);
    $this->database->executeStatement('DELETE FROM data_source_profiles WHERE id = 7');
    foreach ([TemplateDependencyView::ProfileSettings, TemplateDependencyView::ProfileFunctions, TemplateDependencyView::ProfileRetention] as $view) {
        $rows = read($view)->records;
        expect($rows)->not->toBeEmpty()
            ->and((int) $rows[0]['resolved'])->toBe(0);
    }
});

test('output mappings reject foreign methods input direction and local sources', function (): void {
    seed();
    $this->database->insert('data_template_rrd', ['id' => 20, 'data_template_id' => 4, 'local_data_id' => 99, 'data_source_name' => 'local-canary', 'data_input_field_id' => 7]);
    $this->database->executeStatement('UPDATE data_template_rrd SET data_input_field_id = 8 WHERE id = 7');
    $row = read(TemplateDependencyView::OutputMappings)->records[0];
    expect((int) $row['field_id'])->toBe(8)
        ->and($row['field_name'])->toBeNull()
        ->and((int) $row['resolved'])->toBe(0);
    $this->database->executeStatement("UPDATE data_input_fields SET input_output = 'in' WHERE id = 7");
    $this->database->executeStatement('UPDATE data_template_rrd SET data_input_field_id = 7 WHERE id = 7');
    expect((int) read(TemplateDependencyView::OutputMappings)->records[0]['resolved'])->toBe(0)
        ->and(read(TemplateDependencyView::OutputMappings)->records)->toHaveCount(1);
});

test('query suggestions keep their mapping and data template scope', function (): void {
    seed();
    $this->database->insert('snmp_query_graph_rrd_sv', ['id' => 20, 'snmp_query_graph_id' => 8, 'data_template_id' => 4, 'field_name' => 'cross-mapping', 'text' => 'stored']);
    $this->database->insert('snmp_query_graph_rrd_sv', ['id' => 21, 'snmp_query_graph_id' => 99, 'data_template_id' => 4, 'field_name' => 'orphan-mapping', 'text' => 'stored']);
    expect(read(TemplateDependencyView::GraphDataSuggestions)->records)->toHaveCount(1);
    $rows = read(TemplateDependencyView::DataSuggestions)->records;
    expect($rows)->toHaveCount(3);
    $orphan = array_values(array_filter($rows, static fn(array $row): bool => (int) $row['id'] === 21))[0];
    expect((int) $orphan['mapping_id'])->toBe(99)
        ->and($orphan['mapping_name'])->toBeNull()
        ->and((int) $orphan['mapping_found'])->toBe(0);
    $this->database->executeStatement('DELETE FROM snmp_query WHERE id = 4');
    expect((int) read(TemplateDependencyView::GraphSuggestions)->records[0]['resolved'])->toBe(0);
});

test('device template references remain scoped and keep missing targets', function (): void {
    seed();
    $this->database->insert('graph_templates_item', ['id' => 20, 'graph_template_id' => 4, 'local_graph_id' => 99, 'text_format' => 'local-canary']);
    $this->database->insert('host_template_graph', ['host_template_id' => 4, 'graph_template_id' => 99]);
    foreach ([TemplateDependencyView::DevicePrints, TemplateDependencyView::DeviceSources] as $view) {
        $rows = read($view)->records;
        expect($rows)->toHaveCount(2)
            ->and(array_column($rows, 'id'))->toEqualCanonicalizing(['4:7', '99:0']);
        $missing = array_values(array_filter($rows, static fn(array $row): bool => (int) $row['graph_template_id'] === 99))[0];
        expect($missing['name'])->toBeNull()
            ->and((int) $missing['graph_found'])->toBe(0);
    }
    $this->database->executeStatement('UPDATE data_template_rrd SET local_data_id = 99 WHERE id = 7');
    expect((int) read(TemplateDependencyView::DeviceSources)->records[0]['source_found'])->toBe(0);
    $this->database->executeStatement('DELETE FROM graph_templates_gprint WHERE id = 7');
    $rows = read(TemplateDependencyView::DevicePrints)->records;
    $item = array_values(array_filter($rows, static fn(array $row): bool => $row['id'] === '4:7'))[0];
    expect($item['format_text'])->toBeNull()
        ->and((int) $item['preset_found'])->toBe(0);
});

test('maximum pages missing parents and unavailable reads are distinct', function (): void {
    seed();
    foreach (range(20, 144) as $id) {
        $this->database->insert('graph_templates_item', ['id' => $id, 'graph_template_id' => 4, 'text_format' => 'same-name']);
    }
    expect(read(TemplateDependencyView::DevicePrints, ['rows' => '100'])->records)->toHaveCount(101)
        ->and(read(TemplateDependencyView::DevicePrints, ['rows' => '100', 'page' => '2'])->records)->toHaveCount(26);
    $first = read(TemplateDependencyView::DevicePrints, ['rows' => '10'])->records;
    $next = read(TemplateDependencyView::DevicePrints, ['rows' => '10', 'page' => '2'])->records;
    expect(array_intersect(array_column(array_slice($first, 0, 10), 'id'), array_column(array_slice($next, 0, 10), 'id')))->toBe([]);
    foreach (TemplateDependencyView::cases() as $view) {
        $this->queries = 0;
        try {
            read($view, [], 99);
            $this->fail('Missing owner accepted');
        } catch (CatalogParentNotFound) {
            expect($this->queries)->toBe(1);
        }
    }
    expect(read(TemplateDependencyView::DevicePrints, ['page' => '99999'])->records)->toBe([]);
    $this->database->executeStatement('DELETE FROM data_source_profiles_rra WHERE data_source_profile_id = 7');
    expect(read(TemplateDependencyView::ProfileRetention)->records)->toBe([]);
    $this->database->executeStatement('DROP TABLE data_source_profiles_rra');
    $this->expectException(\Doctrine\DBAL\Exception::class);
    read(TemplateDependencyView::ProfileRetention);
});

function read(TemplateDependencyView $view, array $query = [], int $id = 4): CatalogPage
{
    return test()->details->read($view, ListFilters::fromColumns($view->columns(), $query), $id);
}
