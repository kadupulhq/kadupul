<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

namespace Kadupul\Tests\MappingMetadataNative;

use Doctrine\DBAL\DriverManager;
use Kadupul\Navigation\Contract\Management\CatalogFilters;
use Kadupul\Navigation\Contract\Management\CatalogPage;
use Kadupul\Navigation\Contract\Management\CatalogParentNotFound;
use Kadupul\Navigation\Contract\Management\CatalogScreen;

const TABLES = ['graph_templates', 'graph_template_input', 'graph_template_input_defs', 'graph_templates_item', 'snmp_query', 'snmp_query_graph', 'snmp_query_graph_rrd', 'snmp_query_graph_sv', 'snmp_query_graph_rrd_sv', 'data_template', 'data_template_rrd', 'host_template', 'host_template_graph', 'host_template_snmp_query', 'snmpagent_mibs', 'snmpagent_cache', 'snmpagent_cache_notifications', 'snmpagent_cache_textual_conventions'];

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
    $this->catalogs = [new \Kadupul\Graphing\Infrastructure\Persistence\DbalMappingCatalog($this->database), new \Kadupul\Platform\Infrastructure\Persistence\DbalMibCatalog($this->database)];
});

afterEach(function (): void {
    if (isset($this->database)) {
        $this->database->close();
    }
    if ($this->admin !== null && $this->schema !== '') {
        $this->admin->exec('DROP DATABASE IF EXISTS `' . $this->schema . '`');
    }
});

test('all ten views read shipped tables every sort and bounded queries', function (): void {
    seed();
    $count = 0;
    foreach (CatalogScreen::cases() as $screen) {
        if (!$screen->metadataView()) {
            continue;
        }
        ++$count;
        foreach (array_keys($screen->columns()) as $column) {
            foreach (['ASC', 'DESC'] as $direction) {
                $this->queries = 0;
                $page = read($screen, ['sort_column' => $column, 'sort_direction' => $direction]);
                expect($page->records)->toHaveCount($screen === CatalogScreen::Mibs ? 2 : 1, $screen->value)
                    ->and($this->queries)->toBe($screen->scoped() ? 2 : 1)
                    ->and(json_encode($page->records))->not->toContain('private-canary');
                foreach ($page->records as $record) {
                    expect(array_diff(array_keys($record), [...array_keys($screen->columns()), 'id']))->toBe([]);
                }
            }
        }
        expect(read($screen, ['filter' => "' OR 1=1 --"])->records)->toBe([]);
        if ($screen->scoped()) {
            expect(read($screen)->parentName)->toBe('0');
        }
    }
    expect($count)->toBe(10)
        ->and(read(CatalogScreen::InputItems)->operationParameters)->toBe(['action' => 'input_edit', 'id' => 4, 'graph_template_id' => 10])
        ->and(read(CatalogScreen::QuerySources)->operationParameters)->toBe(['action' => 'item_edit', 'id' => 4, 'snmp_query_id' => 10]);
});

test('foreign local metadata cannot resolve an association', function (): void {
    seed();
    $this->database->update('graph_templates_item', ['local_graph_id' => 8, 'text_format' => 'private-canary'], ['id' => 7]);
    $item = read(CatalogScreen::InputItems)->records[0];
    expect((int) $item['id'])->toBe(7)
        ->and((int) $item['resolved'])->toBe(0)
        ->and($item['name'])->toBeNull();
    $this->database->update('data_template_rrd', ['data_template_id' => 99, 'data_source_name' => 'private-canary'], ['id' => 7]);
    $item = read(CatalogScreen::QuerySources)->records[0];
    expect((int) $item['resolved'])->toBe(0)
        ->and($item['data_source'])->toBeNull();
    foreach (CatalogScreen::cases() as $screen) {
        if (!$screen->metadataView() || !$screen->scoped()) {
            continue;
        }
        try {
            read($screen, parent: 999);
            $this->fail('Missing parent must not become an empty list.');
        } catch (CatalogParentNotFound) {
            expect(true)->toBeTrue();
        }
        expect(read($screen, parent: 5)->records)->toBe([]);
    }
});

test('mib composite keys and uint 32 parents remain distinct', function (): void {
    seed();
    $this->database->insert('snmpagent_cache_textual_conventions', ['name' => 'convention', 'mib' => '0', 'type' => 'B', 'description' => 'second']);
    $this->database->insert('snmpagent_cache_notifications', ['name' => 'notify', 'mib' => '0', 'attribute' => 'attribute', 'sequence_id' => 2]);
    expect(array_column(read(CatalogScreen::MibConventions)->records, 'type'))->toBe(['A', 'B'])
        ->and(array_map('intval', array_column(read(CatalogScreen::MibAttributes)->records, 'sequence')))->toBe([1, 2]);
    $this->database->insert('snmpagent_mibs', ['id' => 4294967295, 'name' => '0', 'file' => 'private-canary']);
    expect(read(CatalogScreen::MibObjects, parent: 4294967295)->records)->toHaveCount(1)
        ->and(read(CatalogScreen::MibObjects)->operationParameters)->toBe(['action' => 'view_snmpagent_cache']);
});

test('composite source mappings and suggested text are lossless and paged', function (): void {
    seed();
    $this->database->insert('snmp_query_graph_rrd', ['snmp_query_graph_id' => 4, 'data_template_id' => 11, 'data_template_rrd_id' => 7, 'snmp_field_name' => 'field']);
    expect(array_map('intval', array_column(read(CatalogScreen::QuerySources)->records, 'data_template_id')))->toBe([10, 11]);
    for ($id = 8; $id <= 31; ++$id) {
        $this->database->insert('snmp_query_graph_sv', ['id' => $id, 'snmp_query_graph_id' => 4, 'field_name' => 'same', 'text' => '|query_ifName|,0,IF']);
    }
    $ids = [];
    foreach (['1', '2', '3'] as $page) {
        $result = read(CatalogScreen::QueryGraphSuggestions, ['rows' => '10', 'page' => $page, 'sort_column' => 'id']);
        expect(count($result->records))->toBeLessThanOrEqual(11);
        $ids = [...$ids, ...array_map('intval', array_column(array_slice($result->records, 0, 10), 'id'))];
    }
    expect($ids)->toBe(range(7, 31))
        ->and(read(CatalogScreen::QueryGraphSuggestions)->records[0]['value'])->toBe('|query_ifName|,0,IF');
});

function read(CatalogScreen $screen, array $query = [], int $parent = 4): CatalogPage
{
    foreach (test()->catalogs as $catalog) {
        if ($catalog->supports($screen)) {
            return $catalog->read($screen, CatalogFilters::fromQuery($screen, $query), 42, $screen->scoped() ? $parent : 0);
        }
    }
    throw new \LogicException('No catalog owner.');
}

function seed(): void
{
    foreach ([4, 5] as $id) {
        test()->database->insert('graph_template_input', ['id' => $id, 'name' => '0', 'graph_template_id' => 10]);
        test()->database->insert('snmp_query_graph', ['id' => $id, 'name' => '0', 'snmp_query_id' => 10]);
        test()->database->insert('snmp_query', ['id' => $id, 'name' => '0']);
        test()->database->insert('graph_templates', ['id' => $id, 'name' => '0']);
        test()->database->insert('snmpagent_mibs', ['id' => $id, 'name' => $id === 4 ? '0' : 'other', 'file' => 'private-canary']);
    }
    test()->database->insert('graph_templates_item', ['id' => 7, 'graph_template_id' => 10, 'text_format' => 'item']);
    test()->database->insert('graph_template_input_defs', ['graph_template_input_id' => 4, 'graph_template_item_id' => 7]);
    test()->database->insert('data_template', ['id' => 10, 'name' => 'data template']);
    test()->database->insert('data_template_rrd', ['id' => 7, 'data_template_id' => 10, 'data_source_name' => 'source']);
    test()->database->insert('snmp_query_graph_rrd', ['snmp_query_graph_id' => 4, 'data_template_id' => 10, 'data_template_rrd_id' => 7, 'snmp_field_name' => 'field']);
    test()->database->insert('snmp_query_graph_sv', ['id' => 7, 'snmp_query_graph_id' => 4, 'field_name' => 'same', 'text' => '|query_ifName|,0,IF']);
    test()->database->insert('snmp_query_graph_rrd_sv', ['id' => 7, 'snmp_query_graph_id' => 4, 'data_template_id' => 10, 'field_name' => 'name', 'text' => '|query_ifName|']);
    test()->database->insert('host_template', ['id' => 7, 'name' => 'device template']);
    test()->database->insert('host_template_graph', ['host_template_id' => 7, 'graph_template_id' => 4]);
    test()->database->insert('host_template_snmp_query', ['host_template_id' => 7, 'snmp_query_id' => 4]);
    test()->database->insert('snmpagent_cache', ['oid' => '1.2.3', 'name' => 'object', 'mib' => '0', 'description' => 'description']);
    test()->database->insert('snmpagent_cache', ['oid' => '1.2.4', 'name' => 'object', 'mib' => 'foreign', 'description' => 'private-canary']);
    test()->database->insert('snmpagent_cache_textual_conventions', ['name' => 'convention', 'mib' => '0', 'type' => 'A', 'description' => 'description']);
    test()->database->insert('snmpagent_cache_notifications', ['name' => 'notify', 'mib' => '0', 'attribute' => 'attribute', 'sequence_id' => 1]);
}
