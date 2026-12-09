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
use Kadupul\Navigation\Contract\ConfigurationView;
use Kadupul\Navigation\Infrastructure\Persistence\DbalConfigurationDetails;
use Kadupul\Navigation\Contract\Management\CatalogPage;
use Kadupul\Navigation\Contract\Management\CatalogParentNotFound;
use Kadupul\Navigation\Contract\Management\CatalogScreen;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class ConfigurationDetailsNativeTest extends TestCase
{
    private const array TABLES = ['host_template', 'snmp_query', 'automation_graph_rules', 'automation_tree_rules', 'automation_networks', 'poller', 'graph_tree', 'user_domains', 'snmpagent_managers'];
    private ?\PDO $admin = null;
    private string $schema = '';
    private Connection $database;
    private DbalConfigurationDetails $details;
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
        $this->details = new DbalConfigurationDetails($this->database);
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

    /** Legacy storage contracts, independent of the view's projection allowlist. */
    private function seed(): array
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
            $this->database->insert($table, $values);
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

    public function testAllTenProjectionsMatchTheShippedSchemaAndExcludeSecrets(): void
    {
        $expected = $this->seed();
        self::assertCount(10, ConfigurationView::cases());
        foreach (ConfigurationView::cases() as $view) {
            foreach (['name', 'value'] as $sort) {
                foreach (['ASC', 'DESC'] as $direction) {
                    $this->queries = 0;
                    $page = $this->read($view, ['rows' => '100', 'sort_column' => $sort, 'sort_direction' => $direction]);
                    self::assertSame(1, $this->queries, $view->value);
                    self::assertSame('0', $page->parentName);
                    self::assertEqualsCanonicalizing(array_keys($expected[$view->value]), array_column($page->records, 'name'));
                    foreach ($page->records as $record) {
                        $value = $expected[$view->value][$record['name']];
                        self::assertSame($value === null ? null : (string) $value, $record['value'] === null ? null : (string) $record['value']);
                    }
                    self::assertStringNotContainsString('private-canary', json_encode($page->records));
                }
            }
        }
    }

    public function testFiltersPaginationAndNullZeroEmptyValuesKeepTheirStorageMeanings(): void
    {
        $this->seed();
        $view = ConfigurationView::Network;
        $first = $this->read($view, ['rows' => '10']);
        self::assertCount(11, $first->records);
        $last = $this->read($view, ['rows' => '10', 'page' => '2']);
        self::assertCount(5, $last->records);
        self::assertSame([], array_intersect(array_column(array_slice($first->records, 0, 10), 'name'), array_column($last->records, 'name')));
        self::assertSame([], $this->read($view, ['page' => '99999'])->records);
        self::assertSame([], $this->read($view, ['filter' => 'no-match'])->records);
        self::assertSame([], $this->read($view, ['filter' => '%'])->records);
        $rows = $this->read($view, ['filter' => 'rerun_data_queries'])->records;
        self::assertCount(1, $rows);
        self::assertNull($rows[0]['value']);
        $rows = $this->read(ConfigurationView::Schedule, ['filter' => 'day_of_week'])->records;
        self::assertCount(1, $rows);
        self::assertSame('0', $rows[0]['value']);
        $this->database->executeStatement("UPDATE host_template SET name = '' WHERE id = 4");
        self::assertSame('', $this->read(ConfigurationView::DeviceTemplate)->parentName);
        $this->database->executeStatement('INSERT INTO host_template (id, name) VALUES (5, ?)', ['other-template']);
        self::assertStringNotContainsString('other-template', json_encode($this->read(ConfigurationView::DeviceTemplate)->records));
    }

    public function testMissingParentAndUnavailableBackendRemainDistinct(): void
    {
        foreach (ConfigurationView::cases() as $view) {
            $this->queries = 0;
            try {
                $this->read($view);
                self::fail('Missing owner was accepted');
            } catch (CatalogParentNotFound) {
                self::assertSame(1, $this->queries);
            }
        }
        $this->database->executeStatement('DROP TABLE host_template');
        $this->expectException(\Doctrine\DBAL\Exception::class);
        $this->read(ConfigurationView::DeviceTemplate);
    }

    private function read(ConfigurationView $view, array $query = []): CatalogPage
    {
        return $this->details->read($view, ListFilters::fromColumns($view->columns(), $query), 4);
    }
}
