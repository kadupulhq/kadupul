<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\ConfigurationDetailsNative;

use Doctrine\DBAL\DriverManager;
use Kadupul\Navigation\Contract\Administration\ListFilters;
use Kadupul\Navigation\Contract\ConfigurationView;
use Kadupul\Navigation\Contract\Management\CatalogPage;
use Kadupul\Navigation\Contract\Management\CatalogParentNotFound;
use Kadupul\Navigation\Infrastructure\Persistence\DbalConfigurationDetails;

const TABLES = ['host_template', 'snmp_query', 'automation_graph_rules', 'automation_tree_rules', 'automation_networks', 'poller', 'graph_tree', 'user_domains', 'snmpagent_managers'];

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
    $this->details = new DbalConfigurationDetails($this->database);
});

afterEach(function (): void {
    if (isset($this->database)) {
        $this->database->close();
    }
    if ($this->admin !== null && $this->schema !== '') {
        $this->admin->exec('DROP DATABASE IF EXISTS `' . $this->schema . '`');
    }
});

/** Legacy storage contracts, independent of the view's projection allowlist. */
function seed(): array
{
    $rows = [
        'host_template' => ['id' => 4, 'name' => '0', 'hash' => 'hash-value', 'class' => 'server'],
        'snmp_query' => ['id' => 4, 'name' => '0', 'hash' => 'query-hash', 'description' => '<query>', 'xml_path' => '<path_cacti>/resource/query.xml', 'graph_template_id' => 3, 'data_input_id' => 0],
        'automation_graph_rules' => ['id' => 4, 'name' => '0', 'enabled' => 'on', 'snmp_query_id' => 2, 'graph_type_id' => 9],
        'automation_tree_rules' => ['id' => 4, 'name' => '0', 'enabled' => '', 'tree_id' => 0, 'tree_item_id' => 0, 'leaf_type' => 3, 'host_grouping_type' => 1],
        'automation_networks' => ['id' => 4, 'name' => '0', 'enabled' => '', 'poller_id' => 1, 'site_id' => 0, 'subnet_range' => '192.0.2.0/24', 'dns_servers' => '', 'enable_netbios' => '', 'add_to_cacti' => 'on', 'same_sysname' => '', 'ping_method' => 0, 'ping_port' => 0, 'ping_timeout' => 500, 'ping_retries' => 2, 'rerun_data_queries' => null, 'sched_type' => 0, 'threads' => 2, 'run_limit' => 10, 'start_at' => null, 'next_start' => '0000-00-00 00:00:00', 'recur_every' => 1, 'day_of_week' => '0', 'month' => '', 'day_of_month' => '1', 'monthly_week' => null, 'monthly_day' => '0'],
        'poller' => ['id' => 4, 'name' => '0', 'disabled' => '', 'hostname' => 'collector.invalid', 'timezone' => 'UTC', 'processes' => 2, 'threads' => 1, 'sync_interval' => 7200, 'dbuser' => 'private-canary', 'dbpass' => 'private-canary', 'dbsslkey' => 'private-canary'],
        'graph_tree' => ['id' => 4, 'name' => '0', 'enabled' => 'on', 'sort_type' => 1, 'sequence' => 0, 'locked' => 0, 'locked_date' => '0000-00-00 00:00:00', 'last_modified' => '2026-10-27 10:00:00', 'modified_by' => 1, 'user_id' => 0],
        'user_domains' => ['domain_id' => 4, 'domain_name' => '0', 'enabled' => 'on', 'type' => 1, 'defdomain' => 0, 'user_id' => 0],
        'snmpagent_managers' => ['id' => 4, 'description' => '0', 'hostname' => 'receiver.invalid', 'disabled' => null, 'max_log_size' => 10, 'snmp_version' => 3, 'snmp_port' => 162, 'snmp_message_type' => 1, 'snmp_username' => 'private-canary', 'snmp_password' => 'private-canary', 'snmp_auth_protocol' => 'SHA', 'snmp_priv_passphrase' => 'private-canary', 'snmp_priv_protocol' => 'AES', 'snmp_community' => 'private-canary'],
    ];
    foreach ($rows as $table => $values) {
        test()->database->insert($table, $values);
    }
    unset($rows['poller']['dbuser'], $rows['poller']['dbpass'], $rows['poller']['dbsslkey']);
    unset($rows['snmpagent_managers']['snmp_username'], $rows['snmpagent_managers']['snmp_password'], $rows['snmpagent_managers']['snmp_auth_protocol'], $rows['snmpagent_managers']['snmp_priv_passphrase'], $rows['snmpagent_managers']['snmp_priv_protocol'], $rows['snmpagent_managers']['snmp_community']);
    $general = ['id', 'name', 'enabled', 'poller_id', 'site_id', 'subnet_range', 'dns_servers', 'enable_netbios', 'add_to_cacti', 'same_sysname', 'ping_method', 'ping_port', 'ping_timeout', 'ping_retries', 'rerun_data_queries'];
    $schedule = ['id', 'name', 'sched_type', 'threads', 'run_limit', 'start_at', 'next_start', 'recur_every', 'day_of_week', 'month', 'day_of_month', 'monthly_week', 'monthly_day'];
    return [
        'device-templates' => $rows['host_template'], 'data-queries' => $rows['snmp_query'],
        'graph-rules' => $rows['automation_graph_rules'], 'tree-rules' => $rows['automation_tree_rules'],
        'discovery-settings' => array_intersect_key($rows['automation_networks'], array_flip($general)),
        'discovery-schedules' => array_intersect_key($rows['automation_networks'], array_flip($schedule)),
        'collectors' => $rows['poller'], 'graph-trees' => $rows['graph_tree'],
        'authentication-domains' => $rows['user_domains'], 'notification-receivers' => $rows['snmpagent_managers'],
    ];
}

test('all ten projections match the shipped schema and exclude secrets', function (): void {
    $expected = seed();
    expect(ConfigurationView::cases())->toHaveCount(10);
    foreach (ConfigurationView::cases() as $view) {
        foreach (['name', 'value'] as $sort) {
            foreach (['ASC', 'DESC'] as $direction) {
                $this->queries = 0;
                $page = read($view, ['rows' => '100', 'sort_column' => $sort, 'sort_direction' => $direction]);
                expect($this->queries)->toBe(1, $view->value)
                    ->and($page->parentName)->toBe('0')
                    ->and(array_column($page->records, 'name'))->toEqualCanonicalizing(array_keys($expected[$view->value]));
                foreach ($page->records as $record) {
                    $value = $expected[$view->value][$record['name']];
                    expect($record['value'] === null ? null : (string) $record['value'])->toBe($value === null ? null : (string) $value);
                }
                expect(json_encode($page->records))->not->toContain('private-canary');
            }
        }
    }
});

test('filters pagination and null zero empty values keep their storage meanings', function (): void {
    seed();
    $view = ConfigurationView::Network;
    $first = read($view, ['rows' => '10']);
    expect($first->records)->toHaveCount(11);
    $last = read($view, ['rows' => '10', 'page' => '2']);
    expect($last->records)->toHaveCount(5)
        ->and(array_intersect(array_column(array_slice($first->records, 0, 10), 'name'), array_column($last->records, 'name')))->toBe([])
        ->and(read($view, ['page' => '99999'])->records)->toBe([])
        ->and(read($view, ['filter' => 'no-match'])->records)->toBe([])
        ->and(read($view, ['filter' => '%'])->records)->toBe([]);
    $rows = read($view, ['filter' => 'rerun_data_queries'])->records;
    expect($rows)->toHaveCount(1)
        ->and($rows[0]['value'])->toBeNull();
    $rows = read(ConfigurationView::Schedule, ['filter' => 'day_of_week'])->records;
    expect($rows)->toHaveCount(1)
        ->and($rows[0]['value'])->toBe('0');
    $this->database->executeStatement("UPDATE host_template SET name = '' WHERE id = 4");
    expect(read(ConfigurationView::DeviceTemplate)->parentName)->toBe('');
    $this->database->executeStatement('INSERT INTO host_template (id, name) VALUES (5, ?)', ['other-template']);
    expect(json_encode(read(ConfigurationView::DeviceTemplate)->records))->not->toContain('other-template');
});

test('missing parent and unavailable backend remain distinct', function (): void {
    foreach (ConfigurationView::cases() as $view) {
        $this->queries = 0;
        try {
            read($view);
            $this->fail('Missing owner was accepted');
        } catch (CatalogParentNotFound) {
            expect($this->queries)->toBe(1);
        }
    }
    $this->database->executeStatement('DROP TABLE host_template');
    $this->expectException(\Doctrine\DBAL\Exception::class);
    read(ConfigurationView::DeviceTemplate);
});

function read(ConfigurationView $view, array $query = []): CatalogPage
{
    return test()->details->read($view, ListFilters::fromColumns($view->columns(), $query), 4);
}
