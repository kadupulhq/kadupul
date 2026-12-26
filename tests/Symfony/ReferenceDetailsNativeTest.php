<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\ReferenceDetailsNative;

use Doctrine\DBAL\DriverManager;
use Kadupul\Navigation\Contract\Administration\ListFilters;
use Kadupul\Navigation\Contract\Management\CatalogPage;
use Kadupul\Navigation\Contract\Management\CatalogParentNotFound;
use Kadupul\Navigation\Contract\ReferenceView;
use Kadupul\Navigation\Infrastructure\Persistence\DbalReferenceDetails;

const TABLES = ['user_domains', 'user_domains_ldap', 'user_auth', 'user_log', 'reports', 'data_template', 'data_template_data', 'data_input', 'data_input_fields', 'data_input_data', 'data_template_rrd', 'graph_templates', 'graph_templates_item', 'graph_template_input', 'graph_template_input_defs', 'graph_templates_gprint', 'colors', 'aggregate_graph_templates', 'aggregate_graph_templates_item', 'color_templates', 'color_template_items'];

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
    $this->details = new DbalReferenceDetails($this->database);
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
        test()->database->insert('user_domains', ['domain_id' => $id, 'domain_name' => '0', 'type' => 1]);
        test()->database->insert('user_auth', ['id' => $id, 'username' => '0', 'realm' => 1000 + $id, 'password' => 'private-canary']);
        test()->database->insert('user_domains_ldap', ['domain_id' => $id, 'server' => 'directory.invalid', 'port' => 389, 'port_ssl' => 636, 'proto_version' => 3, 'encryption' => 1, 'referrals' => 0, 'mode' => 1, 'dn' => 'private-canary', 'group_require' => '', 'group_dn' => 'private-canary', 'group_attrib' => 'member', 'group_member_type' => 1, 'search_base' => 'private-canary', 'search_filter' => 'private-canary', 'specific_dn' => 'private-canary', 'specific_password' => 'private-canary', 'cn_full_name' => 'cn', 'cn_email' => 'mail']);
        test()->database->insert('user_log', ['username' => '0', 'user_id' => $id, 'time' => '2026-10-27 10:00:00', 'result' => 1, 'ip' => '192.0.2.' . $id]);
        $child = $id + 3;
        test()->database->insert('reports', ['id' => $child, 'user_id' => $id, 'name' => 'report-' . $id, 'from_name' => '', 'from_email' => 'private-canary', 'email' => 'private-canary', 'bcc' => 'private-canary', 'mailtime' => '18446744073709551614']);
        test()->database->insert('data_template', ['id' => $id, 'name' => '0']);
        test()->database->insert('data_input', ['id' => $child, 'name' => 'input-' . $id, 'input_string' => 'private-canary']);
        test()->database->insert('data_template_data', ['id' => $child, 'data_template_id' => $id, 'local_data_id' => 0, 'data_input_id' => $child]);
        test()->database->insert('data_input_fields', ['id' => $child, 'data_input_id' => $child, 'name' => 'output-' . $id, 'data_name' => 'out', 'input_output' => 'out', 'sequence' => 2, 'regexp_match' => '<expression>', 'update_rra' => 'on']);
        test()->database->insert('data_input_data', ['data_input_field_id' => $child, 'data_template_data_id' => $child, 'value' => 'private-canary']);
        test()->database->insert('data_template_rrd', ['id' => $child, 'data_template_id' => $id, 'local_data_id' => 0, 'data_source_name' => 'source-' . $id, 'data_source_type_id' => 1, 'rrd_minimum' => '-3', 'rrd_maximum' => 'U', 'rrd_heartbeat' => 600]);
        test()->database->insert('graph_templates', ['id' => $id, 'name' => '0']);
        test()->database->insert('colors', ['id' => $child, 'name' => 'color-' . $id, 'hex' => $id === 4 ? 'FF0000' : '00FF00']);
        test()->database->insert('graph_templates_gprint', ['id' => $child, 'name' => 'format-' . $id, 'gprint_text' => '%6.2lf%s']);
        test()->database->insert('graph_templates_item', ['id' => $child, 'graph_template_id' => $id, 'local_graph_id' => 0, 'text_format' => 'item-' . $id, 'task_item_id' => $child, 'color_id' => $child, 'gprint_id' => $child, 'sequence' => 3, 'alpha' => '7F']);
        test()->database->insert('graph_template_input', ['id' => $child, 'graph_template_id' => $id, 'name' => 'input-' . $id, 'column_name' => 'text_format']);
        test()->database->insert('graph_template_input_defs', ['graph_template_input_id' => $child, 'graph_template_item_id' => $child]);
        test()->database->insert('aggregate_graph_templates', ['id' => $id, 'name' => '0', 'graph_template_id' => $id, 'gprint_prefix' => '', 'graph_type' => 1, 'total' => 0, 'total_type' => 0, 'total_prefix' => '', 'order_type' => 1, 'user_id' => 1]);
        test()->database->insert('color_templates', ['color_template_id' => $child, 'name' => 'palette-' . $id]);
        test()->database->insert('color_template_items', ['color_template_item_id' => $child, 'color_template_id' => $child, 'color_id' => $child, 'sequence' => 4]);
        test()->database->insert('aggregate_graph_templates_item', ['aggregate_template_id' => $id, 'graph_templates_item_id' => $child, 'color_template' => $child, 'item_skip' => '', 'item_total' => '']);
    }
}

test('every view projection and sort reads shipped schema with two queries', function (): void {
    seed();
    expect(ReferenceView::cases())->toHaveCount(10);
    foreach (ReferenceView::cases() as $view) {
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
    $directory = read(ReferenceView::DomainDirectory)->records[0];
    expect(array_map('intval', [$directory['port'], $directory['ssl_port'], $directory['protocol'], $directory['encryption']]))->toBe([389, 636, 3, 1])
        ->and($directory['full_name_attribute'])->toBe('cn');
    $accounts = read(ReferenceView::DomainAccounts)->records;
    expect((int) $accounts[0]['id'])->toBe(4)
        ->and((int) $accounts[0]['realm'])->toBe(1004);
    $source = read(ReferenceView::GraphSources)->records[0];
    expect([$source['source_name'], $source['minimum'], $source['maximum']])->toBe(['source-4', '-3', 'U'])
        ->and((int) $source['heartbeat'])->toBe(600);
    $color = read(ReferenceView::GraphColors)->records[0];
    expect([$color['hex'], $color['alpha']])->toBe(['FF0000', '7F'])
        ->and(read(ReferenceView::GraphPrints)->records[0]['format_text'])->toBe('%6.2lf%s')
        ->and(read(ReferenceView::DataOutputs)->records[0]['expression'])->toBe('<expression>')
        ->and((string) read(ReferenceView::UserReports)->records[0]['mailtime'])->toBe('18446744073709551614');
});

test('login history matches both recorded id and username', function (): void {
    seed();
    $this->database->insert('user_log', ['username' => 'old-account-canary', 'user_id' => 4, 'time' => '2026-10-27 11:00:00']);
    $this->database->insert('user_log', ['username' => '0', 'user_id' => 99, 'time' => '2026-10-27 11:00:00']);
    $rows = read(ReferenceView::UserHistory)->records;
    expect($rows)->toHaveCount(1)
        ->and($rows[0]['ip'])->toBe('192.0.2.4')
        ->and(read(ReferenceView::UserHistory, ['filter' => '192.0.2.4'])->records)->toHaveCount(1)
        ->and(read(ReferenceView::UserHistory, ['filter' => '2026-10-27'])->records)->toHaveCount(1)
        ->and(read(ReferenceView::UserHistory, ['filter' => 'old-account-canary'])->records)->toBe([]);
    $this->database->executeStatement('UPDATE user_auth SET username = ? WHERE id = 4', ['renamed']);
    expect(read(ReferenceView::UserHistory)->records)->toBe([]);
});

test('output definitions ignore input values and local instance rows', function (): void {
    seed();
    $this->database->insert('data_template_data', ['id' => 20, 'data_template_id' => 4, 'local_data_id' => 0, 'data_input_id' => 7]);
    $this->database->insert('data_template_data', ['id' => 21, 'data_template_id' => 4, 'local_data_id' => 99, 'data_input_id' => 8]);
    $this->database->insert('data_input_fields', ['id' => 20, 'data_input_id' => 7, 'name' => 'input-canary', 'input_output' => 'in']);
    $rows = read(ReferenceView::DataOutputs)->records;
    expect($rows)->toHaveCount(1)
        ->and($rows[0]['name'])->toBe('output-4');
});

test('foreign and local graph bindings stay unresolved without leaking metadata', function (): void {
    seed();
    $this->database->insert('graph_templates_item', ['id' => 20, 'graph_template_id' => 4, 'local_graph_id' => 99, 'text_format' => 'local-canary', 'sequence' => 88]);
    $this->database->insert('graph_template_input_defs', ['graph_template_input_id' => 7, 'graph_template_item_id' => 8]);
    $this->database->insert('graph_template_input_defs', ['graph_template_input_id' => 7, 'graph_template_item_id' => 20]);
    $this->database->insert('graph_template_input_defs', ['graph_template_input_id' => 7, 'graph_template_item_id' => 99]);
    $rows = read(ReferenceView::GraphBindings)->records;
    expect($rows)->toHaveCount(4)
        ->and(array_column($rows, 'id'))->toEqualCanonicalizing(['7:7', '7:8', '7:20', '7:99']);
    foreach ($rows as $row) {
        if ((int) $row['item_id'] !== 7) {
            expect($row['sequence'])->toBeNull()
                ->and((int) $row['resolved'])->toBe(0);
        }
    }
    foreach ([ReferenceView::GraphColors, ReferenceView::GraphSources, ReferenceView::GraphPrints] as $view) {
        expect(read($view)->records)->toHaveCount(1);
    }
    $this->database->executeStatement('UPDATE data_template_rrd SET local_data_id = 99 WHERE id = 7');
    $source = read(ReferenceView::GraphSources)->records[0];
    expect((int) $source['source_id'])->toBe(7)
        ->and($source['source_name'])->toBeNull()
        ->and((int) $source['resolved'])->toBe(0);
});

test('aggregate palette expansion preserves orphans and template scope', function (): void {
    seed();
    $this->database->insert('color_template_items', ['color_template_item_id' => 20, 'color_template_id' => 7, 'color_id' => 99, 'sequence' => 5]);
    $this->database->insert('aggregate_graph_templates_item', ['aggregate_template_id' => 4, 'graph_templates_item_id' => 8, 'color_template' => 7, 'item_skip' => '', 'item_total' => '']);
    $this->database->insert('aggregate_graph_templates_item', ['aggregate_template_id' => 4, 'graph_templates_item_id' => 99, 'color_template' => 99, 'item_skip' => '', 'item_total' => '']);
    $rows = read(ReferenceView::AggregateColors, ['rows' => '100'])->records;
    expect($rows)->toHaveCount(5)
        ->and(array_column($rows, 'id'))->toEqualCanonicalizing(['7:7', '7:20', '8:7', '8:20', '99:0']);
    foreach ($rows as $row) {
        if ((int) $row['item_id'] === 8) {
            expect($row['name'])->toBeNull()
                ->and((int) $row['item_found'])->toBe(0);
        }
        if ((int) $row['palette_item_id'] === 20) {
            expect($row['hex'])->toBeNull()
                ->and((int) $row['color_found'])->toBe(0);
        }
    }
});

test('composite pagination and missing empty failed reads are bounded', function (): void {
    seed();
    foreach (range(20, 144) as $id) {
        $this->database->insert('graph_template_input_defs', ['graph_template_input_id' => 7, 'graph_template_item_id' => $id]);
    }
    $first = read(ReferenceView::GraphBindings, ['rows' => '10'])->records;
    $next = read(ReferenceView::GraphBindings, ['rows' => '10', 'page' => '2'])->records;
    expect($first)->toHaveCount(11)
        ->and(array_intersect(array_column(array_slice($first, 0, 10), 'id'), array_column(array_slice($next, 0, 10), 'id')))->toBe([])
        ->and(read(ReferenceView::GraphBindings, ['rows' => '100'])->records)->toHaveCount(101)
        ->and(read(ReferenceView::GraphBindings, ['rows' => '100', 'page' => '2'])->records)->toHaveCount(26);
    foreach (ReferenceView::cases() as $view) {
        $this->queries = 0;
        try {
            read($view, [], 99);
            $this->fail('Missing owner accepted');
        } catch (CatalogParentNotFound) {
            expect($this->queries)->toBe(1);
        }
    }
    expect(read(ReferenceView::GraphBindings, ['page' => '99999'])->records)->toBe([])
        ->and(read(ReferenceView::GraphBindings, ['filter' => 'unmatched'])->records)->toBe([]);
    $this->database->executeStatement('DELETE FROM user_domains_ldap WHERE domain_id = 4');
    expect(read(ReferenceView::DomainDirectory)->records)->toBe([]);
    $this->database->executeStatement('DROP TABLE user_domains_ldap');
    $this->expectException(\Doctrine\DBAL\Exception::class);
    read(ReferenceView::DomainDirectory);
});

function read(ReferenceView $view, array $query = [], int $id = 4): CatalogPage
{
    return test()->details->read($view, ListFilters::fromColumns($view->columns(), $query), $id);
}
