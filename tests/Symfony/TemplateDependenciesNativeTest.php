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
use Kadupul\Navigation\Contract\TemplateDependencyView;
use Kadupul\Navigation\Infrastructure\Persistence\DbalTemplateDependencies;
use Kadupul\Navigation\Contract\Management\CatalogPage;
use Kadupul\Navigation\Contract\Management\CatalogParentNotFound;
use Kadupul\Navigation\Contract\Management\CatalogScreen;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class TemplateDependenciesNativeTest extends TestCase
{
    private const array TABLES = ['host_template', 'host_template_graph', 'automation_templates', 'data_template', 'data_template_data', 'data_source_profiles', 'data_source_profiles_cf', 'data_source_profiles_rra', 'data_input', 'data_input_fields', 'data_input_data', 'data_template_rrd', 'graph_templates', 'graph_templates_item', 'graph_templates_gprint', 'snmp_query', 'snmp_query_graph', 'snmp_query_graph_sv', 'snmp_query_graph_rrd_sv'];
    private ?\PDO $admin = null;
    private string $schema = '';
    private Connection $database;
    private DbalTemplateDependencies $details;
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
        $this->details = new DbalTemplateDependencies($this->database);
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
            $child = $id + 3;
            foreach (['host_template', 'data_template', 'graph_templates', 'snmp_query'] as $table) {
                $this->database->insert($table, ['id' => $id, 'name' => '0']);
            }
            $this->database->insert('automation_templates', ['id' => $child, 'host_template' => $id, 'availability_method' => 2, 'sysDescr' => '<description>', 'sysName' => 'selector-' . $id, 'sysOid' => '.1.3.6', 'sequence' => 3]);
            $this->database->insert('data_source_profiles', ['id' => $child, 'name' => 'profile-' . $id, 'step' => 30, 'heartbeat' => 120, 'x_files_factor' => 0.75, '`default`' => 'on']);
            $this->database->insert('data_source_profiles_cf', ['data_source_profile_id' => $child, 'consolidation_function_id' => 1]);
            $this->database->insert('data_source_profiles_rra', ['id' => $child, 'name' => 'archive-' . $id, 'data_source_profile_id' => $child, 'steps' => 12, '`rows`' => 800, 'timespan' => 86400]);
            $this->database->insert('data_input', ['id' => $child, 'name' => 'input-' . $id, 'input_string' => 'private-canary']);
            $this->database->insert('data_template_data', ['id' => $child, 'data_template_id' => $id, 'local_data_id' => 0, 'data_input_id' => $child, 'data_source_profile_id' => $child]);
            $this->database->insert('data_input_fields', ['id' => $child, 'data_input_id' => $child, 'name' => 'field-' . $id, 'data_name' => 'out', 'input_output' => 'out', 'sequence' => 2]);
            $this->database->insert('data_input_data', ['data_input_field_id' => $child, 'data_template_data_id' => $child, 'value' => 'private-canary']);
            $this->database->insert('data_template_rrd', ['id' => $child, 'data_template_id' => $id, 'data_source_name' => 'source-' . $id, 'data_input_field_id' => $child, 'data_source_type_id' => 1, 'rrd_minimum' => '-3', 'rrd_maximum' => 'U', 'rrd_heartbeat' => 600]);
            $this->database->insert('graph_templates_gprint', ['id' => $child, 'name' => 'format-' . $id, 'gprint_text' => '%6.2lf%s']);
            $this->database->insert('graph_templates_item', ['id' => $child, 'graph_template_id' => $id, 'text_format' => 'item-' . $id, 'task_item_id' => $child, 'gprint_id' => $child]);
            $this->database->insert('host_template_graph', ['host_template_id' => $id, 'graph_template_id' => $id]);
            $this->database->insert('snmp_query_graph', ['id' => $child, 'snmp_query_id' => $id, 'name' => 'mapping-' . $id, 'graph_template_id' => $id]);
            $this->database->insert('snmp_query_graph_sv', ['id' => $child, 'snmp_query_graph_id' => $child, 'sequence' => 4, 'field_name' => 'title', 'text' => '<suggestion>']);
            $this->database->insert('snmp_query_graph_rrd_sv', ['id' => $child, 'snmp_query_graph_id' => $child, 'data_template_id' => $id, 'sequence' => 5, 'field_name' => 'name', 'text' => '|host_description|']);
        }
    }

    public function testEveryViewProjectionSortAndQueryBudgetAgainstTheShippedSchema(): void
    {
        $this->seed();
        self::assertCount(10, TemplateDependencyView::cases());
        foreach (TemplateDependencyView::cases() as $view) {
            foreach (array_keys($view->columns()) as $sort) {
                foreach (['ASC', 'DESC'] as $direction) {
                    $this->queries = 0;
                    $page = $this->read($view, ['sort_column' => $sort, 'sort_direction' => $direction]);
                    self::assertSame(2, $this->queries, $view->value);
                    self::assertSame('0', $page->parentName);
                    self::assertCount(1, $page->records, $view->value);
                    self::assertEqualsCanonicalizing(array_keys($view->columns()), array_keys($page->records[0]));
                    self::assertStringNotContainsString('private-canary', json_encode($page->records));
                }
            }
        }
        $profile = $this->read(TemplateDependencyView::ProfileSettings)->records[0];
        self::assertSame([30, 120], array_map('intval', [$profile['step'], $profile['heartbeat']]));
        self::assertSame(0.75, (float) $profile['x_files_factor']);
        self::assertSame('on', $profile['is_default']);
        $archive = $this->read(TemplateDependencyView::ProfileRetention)->records[0];
        self::assertSame([12, 800, 86400], array_map('intval', [$archive['steps'], $archive['archive_rows'], $archive['timespan']]));
        self::assertSame(1, (int) $this->read(TemplateDependencyView::ProfileFunctions)->records[0]['function_id']);
        self::assertSame('<suggestion>', $this->read(TemplateDependencyView::GraphSuggestions)->records[0]['value']);
        self::assertSame('|host_description|', $this->read(TemplateDependencyView::DataSuggestions)->records[0]['value']);
        self::assertSame('%6.2lf%s', $this->read(TemplateDependencyView::DevicePrints)->records[0]['format_text']);
        $source = $this->read(TemplateDependencyView::DeviceSources)->records[0];
        self::assertSame(['source-4', '-3', 'U'], [$source['source_name'], $source['minimum'], $source['maximum']]);
        self::assertSame(600, (int) $source['heartbeat']);
    }

    public function testDuplicateAndLocalTemplateMetadataDoNotMultiplyProfileDefinitions(): void
    {
        $this->seed();
        $this->database->insert('data_template_data', ['id' => 20, 'data_template_id' => 4, 'data_input_id' => 7, 'data_source_profile_id' => 7]);
        $this->database->insert('data_template_data', ['id' => 21, 'data_template_id' => 4, 'local_data_id' => 99, 'data_source_profile_id' => 8]);
        self::assertCount(2, $this->read(TemplateDependencyView::ProfileSettings)->records);
        self::assertCount(1, $this->read(TemplateDependencyView::ProfileFunctions)->records);
        self::assertCount(1, $this->read(TemplateDependencyView::ProfileRetention)->records);
        $this->database->executeStatement('DELETE FROM data_source_profiles WHERE id = 7');
        foreach ([TemplateDependencyView::ProfileSettings, TemplateDependencyView::ProfileFunctions, TemplateDependencyView::ProfileRetention] as $view) {
            $rows = $this->read($view)->records;
            self::assertNotEmpty($rows);
            self::assertSame(0, (int) $rows[0]['resolved']);
        }
    }

    public function testOutputMappingsRejectForeignMethodsInputDirectionAndLocalSources(): void
    {
        $this->seed();
        $this->database->insert('data_template_rrd', ['id' => 20, 'data_template_id' => 4, 'local_data_id' => 99, 'data_source_name' => 'local-canary', 'data_input_field_id' => 7]);
        $this->database->executeStatement('UPDATE data_template_rrd SET data_input_field_id = 8 WHERE id = 7');
        $row = $this->read(TemplateDependencyView::OutputMappings)->records[0];
        self::assertSame(8, (int) $row['field_id']);
        self::assertNull($row['field_name']);
        self::assertSame(0, (int) $row['resolved']);
        $this->database->executeStatement("UPDATE data_input_fields SET input_output = 'in' WHERE id = 7");
        $this->database->executeStatement('UPDATE data_template_rrd SET data_input_field_id = 7 WHERE id = 7');
        self::assertSame(0, (int) $this->read(TemplateDependencyView::OutputMappings)->records[0]['resolved']);
        self::assertCount(1, $this->read(TemplateDependencyView::OutputMappings)->records);
    }

    public function testQuerySuggestionsKeepTheirMappingAndDataTemplateScope(): void
    {
        $this->seed();
        $this->database->insert('snmp_query_graph_rrd_sv', ['id' => 20, 'snmp_query_graph_id' => 8, 'data_template_id' => 4, 'field_name' => 'cross-mapping', 'text' => 'stored']);
        $this->database->insert('snmp_query_graph_rrd_sv', ['id' => 21, 'snmp_query_graph_id' => 99, 'data_template_id' => 4, 'field_name' => 'orphan-mapping', 'text' => 'stored']);
        self::assertCount(1, $this->read(TemplateDependencyView::GraphDataSuggestions)->records);
        $rows = $this->read(TemplateDependencyView::DataSuggestions)->records;
        self::assertCount(3, $rows);
        $orphan = array_values(array_filter($rows, static fn(array $row): bool => (int) $row['id'] === 21))[0];
        self::assertSame(99, (int) $orphan['mapping_id']);
        self::assertNull($orphan['mapping_name']);
        self::assertSame(0, (int) $orphan['mapping_found']);
        $this->database->executeStatement('DELETE FROM snmp_query WHERE id = 4');
        self::assertSame(0, (int) $this->read(TemplateDependencyView::GraphSuggestions)->records[0]['resolved']);
    }

    public function testDeviceTemplateReferencesRemainScopedAndKeepMissingTargets(): void
    {
        $this->seed();
        $this->database->insert('graph_templates_item', ['id' => 20, 'graph_template_id' => 4, 'local_graph_id' => 99, 'text_format' => 'local-canary']);
        $this->database->insert('host_template_graph', ['host_template_id' => 4, 'graph_template_id' => 99]);
        foreach ([TemplateDependencyView::DevicePrints, TemplateDependencyView::DeviceSources] as $view) {
            $rows = $this->read($view)->records;
            self::assertCount(2, $rows);
            self::assertEqualsCanonicalizing(['4:7', '99:0'], array_column($rows, 'id'));
            $missing = array_values(array_filter($rows, static fn(array $row): bool => (int) $row['graph_template_id'] === 99))[0];
            self::assertNull($missing['name']);
            self::assertSame(0, (int) $missing['graph_found']);
        }
        $this->database->executeStatement('UPDATE data_template_rrd SET local_data_id = 99 WHERE id = 7');
        self::assertSame(0, (int) $this->read(TemplateDependencyView::DeviceSources)->records[0]['source_found']);
        $this->database->executeStatement('DELETE FROM graph_templates_gprint WHERE id = 7');
        $rows = $this->read(TemplateDependencyView::DevicePrints)->records;
        $item = array_values(array_filter($rows, static fn(array $row): bool => $row['id'] === '4:7'))[0];
        self::assertNull($item['format_text']);
        self::assertSame(0, (int) $item['preset_found']);
    }

    public function testMaximumPagesMissingParentsAndUnavailableReadsAreDistinct(): void
    {
        $this->seed();
        foreach (range(20, 144) as $id) {
            $this->database->insert('graph_templates_item', ['id' => $id, 'graph_template_id' => 4, 'text_format' => 'same-name']);
        }
        self::assertCount(101, $this->read(TemplateDependencyView::DevicePrints, ['rows' => '100'])->records);
        self::assertCount(26, $this->read(TemplateDependencyView::DevicePrints, ['rows' => '100', 'page' => '2'])->records);
        $first = $this->read(TemplateDependencyView::DevicePrints, ['rows' => '10'])->records;
        $next = $this->read(TemplateDependencyView::DevicePrints, ['rows' => '10', 'page' => '2'])->records;
        self::assertSame([], array_intersect(array_column(array_slice($first, 0, 10), 'id'), array_column(array_slice($next, 0, 10), 'id')));
        foreach (TemplateDependencyView::cases() as $view) {
            $this->queries = 0;
            try {
                $this->read($view, [], 99);
                self::fail('Missing owner accepted');
            } catch (CatalogParentNotFound) {
                self::assertSame(1, $this->queries);
            }
        }
        self::assertSame([], $this->read(TemplateDependencyView::DevicePrints, ['page' => '99999'])->records);
        $this->database->executeStatement('DELETE FROM data_source_profiles_rra WHERE data_source_profile_id = 7');
        self::assertSame([], $this->read(TemplateDependencyView::ProfileRetention)->records);
        $this->database->executeStatement('DROP TABLE data_source_profiles_rra');
        $this->expectException(\Doctrine\DBAL\Exception::class);
        $this->read(TemplateDependencyView::ProfileRetention);
    }

    private function read(TemplateDependencyView $view, array $query = [], int $id = 4): CatalogPage
    {
        return $this->details->read($view, ListFilters::fromColumns($view->columns(), $query), $id);
    }
}
