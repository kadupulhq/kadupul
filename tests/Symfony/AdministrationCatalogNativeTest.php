<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Logging\Middleware;
use Psr\Log\AbstractLogger;
use Doctrine\DBAL\DriverManager;
use Kadupul\Automation\Infrastructure\Persistence\DbalAutomationAdministrationCatalog;
use Kadupul\DataInput\Infrastructure\Persistence\DbalDataInputAdministrationCatalog;
use Kadupul\Graphing\Infrastructure\Persistence\DbalGraphingAdministrationCatalog;
use Kadupul\Graphing\Infrastructure\Persistence\DbalGraphTemplateResizeDefaults;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Infrastructure\Persistence\DbalIdentityAccessAdministrationCatalog;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Navigation\Application\Query\AdministrationListDenied;
use Kadupul\Navigation\Contract\Administration\ListFilters;
use Kadupul\Navigation\Contract\Administration\ListScreen;
use Kadupul\Navigation\Contract\AdministrationCatalog;
use Kadupul\Navigation\Contract\AdministrationFilterChoices;
use Kadupul\Navigation\Infrastructure\Persistence\DbalAdministrationListAccess;
use Kadupul\Navigation\Infrastructure\Persistence\DbalListPageSize;
use Kadupul\Navigation\Infrastructure\Persistence\DbalListPreferences;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Infrastructure\Persistence\DbalJsonFilterPreferences;
use Kadupul\Platform\Infrastructure\Persistence\DbalPlatformAdministrationCatalog;
use PHPUnit\Framework\TestCase;

/** Each case owns a schema and executes the shipped MySQL table definitions. */
final class AdministrationCatalogNativeTest extends TestCase
{
    private ?\PDO $admin = null;
    private ?Connection $database = null;
    private ?string $schema = null;
    /** @var list<string> */
    private array $statements = [];

    protected function setUp(): void
    {
        $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
        if (!is_string($dsn) || !str_starts_with($dsn, 'mysql:')) {
            self::markTestSkipped('Set KADUPUL_TEST_MYSQL_DSN for native administration catalog verification.');
        }
        $this->admin = new \PDO($dsn, getenv('KADUPUL_TEST_MYSQL_ADMIN_USER') ?: (getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root'), getenv('KADUPUL_TEST_MYSQL_ADMIN_PASSWORD') ?: (getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: ''), [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $this->schema = 'kadupul_list_test_' . bin2hex(random_bytes(8));
        $this->admin->exec('CREATE DATABASE `' . $this->schema . '` CHARACTER SET utf8mb4');
        $params = ['driver' => 'pdo_mysql', 'user' => getenv('KADUPUL_TEST_MYSQL_ADMIN_USER') ?: (getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root'), 'password' => getenv('KADUPUL_TEST_MYSQL_ADMIN_PASSWORD') ?: (getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: '')];
        foreach (explode(';', substr($dsn, 6)) as $part) {
            if (str_contains($part, '=')) {
                [$key, $value] = explode('=', $part, 2);
                if (in_array($key, ['host', 'port', 'unix_socket'], true)) {
                    $params[$key] = $value;
                }
            }
        }
        $params['dbname'] = $this->schema;
        $params['charset'] = 'utf8mb4';
        $configuration = new Configuration();
        $logger = new class (fn(string $sql) => $this->statements[] = $sql) extends AbstractLogger {
            public function __construct(private \Closure $record) {}
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                if (isset($context['sql'])) {
                    ($this->record)($context['sql']);
                }
            }
        };
        $configuration->setMiddlewares([new Middleware($logger)]);
        $this->database = DriverManager::getConnection($params, $configuration);
        $this->database->executeStatement("SET SESSION sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION,ONLY_FULL_GROUP_BY'");
        $source = file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
        self::assertNotFalse($source);
        foreach (['host_template', 'host', 'graph_templates', 'graph_templates_graph', 'graph_local', 'data_template', 'data_template_data', 'data_source_profiles', 'data_input', 'aggregate_graph_templates', 'aggregate_graphs', 'snmp_query', 'snmp_query_graph', 'host_template_graph', 'host_template_snmp_query', 'automation_snmp', 'automation_snmp_items', 'automation_networks', 'automation_processes', 'automation_ips', 'automation_graph_rules', 'automation_tree_rules', 'graph_tree', 'graph_tree_items', 'poller', 'snmpagent_managers', 'snmpagent_managers_notifications', 'snmpagent_notifications_log', 'settings', 'user_auth', 'user_auth_realm', 'user_auth_group', 'user_auth_group_members', 'user_auth_group_realm', 'settings_user', 'automation_devices', 'data_source_purge_temp', 'user_log', 'user_domains', 'user_domains_ldap', 'snmpagent_cache'] as $table) {
            self::assertSame(1, preg_match('/CREATE TABLE `?' . preg_quote($table, '/') . '`?\s*\(.*?\)\s*ENGINE=[^;]+;/is', $source, $match), $table);
            $this->database->executeStatement($match[0]);
        }
    }

    protected function tearDown(): void
    {
        $this->database?->close();
        if ($this->admin !== null && $this->schema !== null) {
            $this->admin->exec('DROP DATABASE `' . $this->schema . '`');
        }
    }

    public function testAllQueriesReadActualSchemaAndEverySupportedSort(): void
    {
        foreach (ListScreen::cases() as $screen) {
            self::assertSame([], $this->catalog($screen)->read($screen, ListFilters::fromQuery($screen, [])));
        }
        $this->seed();
        foreach (ListScreen::cases() as $screen) {
            foreach (array_keys($screen->columns()) as $column) {
                foreach (['ASC', 'DESC'] as $direction) {
                    $this->statements = [];
                    $records = $this->catalog($screen)->read($screen, ListFilters::fromQuery($screen, ['sort_column' => $column, 'sort_direction' => $direction]));
                    self::assertCount(1, $this->statements, 'One bounded query per list, independent of row count.');
                    self::assertNotEmpty($records, $screen->value . ':' . $column);
                    self::assertSame([], array_diff(array_keys($records[0]), [...array_keys($screen->columns()), 'id']), $screen->value);
                    self::assertSame([], array_diff(array_keys($screen->columns()), array_keys($records[0])), $screen->value);
                }
            }
            self::assertSame([], $this->catalog($screen)->read($screen, ListFilters::fromQuery($screen, ['filter' => "' OR 1=1 --"])));
        }
        $options = $this->read(ListScreen::SnmpOptions)[0];
        self::assertSame([2, 3, 1, 1, 1], array_map('intval', [$options['networks'], $options['totals'], $options['v1entries'], $options['v2entries'], $options['v3entries']]));
        $data = $this->read(ListScreen::DataTemplates)[0];
        self::assertSame(['Template input', 'Template profile', 'on', 2], [$data['data_input_method'], $data['profile_name'], $data['active'], (int) $data['data_sources']]);
        $queries = $this->read(ListScreen::DataQueries)[0];
        self::assertSame([3, 2], [(int) $queries['graphs'], (int) $queries['templates']]);
        $receiver = $this->read(ListScreen::NotificationReceivers)[0];
        self::assertSame([2, 3], [(int) $receiver['count_notify'], (int) $receiver['count_log']]);
        self::assertSame(2, (int) $this->database->fetchOne('SELECT COUNT(*) FROM automation_processes'));
        $network = $this->read(ListScreen::Networks)[0];
        self::assertSame('Running', $network['network_status']);
        self::assertSame([1, 1, 1, 5, 3], array_map('intval', [$network['pending'], $network['running'], $network['done'], $network['up_hosts'], $network['snmp_hosts']]));
    }

    public function testSecondBatchPreservesIdentityCountsAndDiagnosticOwnership(): void
    {
        $this->seed();
        $users = array_column($this->read(ListScreen::Users), null, 'id');
        // By account id alone, as user_admin.php did: account 7 last signed in under its former name.
        self::assertSame('2026-02-01 12:00:00', $users[7]['last_attempt']);
        self::assertSame('2026-03-01 12:00:00', $users[8]['last_attempt']);
        self::assertSame('Domain seven', $users[8]['domain_name']);
        $log = $this->read(ListScreen::LoginHistory);
        self::assertCount(3, $log);
        self::assertSame('2026-03-01 12:00:00', $log[0]['login_time']);
        self::assertNull($log[0]['full_name']);
        self::assertNull($log[1]['full_name']);
        self::assertSame('Current User', $log[2]['full_name']);
        self::assertCount(3, array_unique(array_column($log, 'id')));
        self::assertSame(2, (int) $this->read(ListScreen::UserGroups)[0]['members']);
        $domain = $this->read(ListScreen::UserDomains)[0];
        self::assertSame(['operator-seven', 'displayName', 'mail'], [$domain['effective_user'], $domain['cn_full_name'], $domain['cn_email']]);
        $trees = array_column($this->read(ListScreen::Trees), null, 'id');
        self::assertSame([1, 2, 1, 1], array_map('intval', [$trees[7]['sites'], $trees[7]['branches'], $trees[7]['hosts'], $trees[7]['graphs']]));
        self::assertSame(0, (int) $trees[8]['branches']);
        $screen = ListScreen::Trees;
        $filtered = $this->catalog($screen)->read($screen, ListFilters::fromQuery($screen, ['filter' => 'Subtree']));
        self::assertCount(1, $filtered);
        self::assertSame(2, (int) $filtered[0]['branches']);
        // automation_graph_rules.php matches the rule, graph type and data query names.
        $this->database->executeStatement("UPDATE snmp_query_graph SET name = 'Interface Traffic' WHERE id = 7");
        $screen = ListScreen::GraphRules;
        foreach (['Graph rule', 'Interface', 'Data query'] as $search) {
            self::assertSame(['7'], array_map('strval', array_column($this->catalog($screen)->read($screen, ListFilters::fromQuery($screen, ['filter' => $search])), 'id')), $search);
        }
        self::assertSame([], $this->catalog($screen)->read($screen, ListFilters::fromQuery($screen, ['filter' => 'Tree rule'])));
        $collectors = array_column($this->read(ListScreen::Collectors), null, 'id');
        self::assertSame(1, (int) $collectors[7]['hosts']);
        self::assertSame(4, (int) $collectors[8]['collector_status']);
        self::assertSame(['orphan.rrd'], array_column($this->read(ListScreen::RrdCandidates), 'name'));
        self::assertSame(2.0, (float) $this->read(ListScreen::RrdCandidates)[0]['size_kib']);
        $discovered = $this->read(ListScreen::DiscoveredDevices)[0];
        self::assertSame('router seven', $discovered['sys_name']);
        self::assertSame(1234, (int) $discovered['uptime_seconds']);
        self::assertCount(2, $this->read(ListScreen::SnmpObjects));
        $notifications = $this->read(ListScreen::SnmpNotifications);
        self::assertCount(4, $notifications);
        self::assertSame('orphan', $notifications[0]['name']);
        self::assertNull($notifications[0]['hostname']);
        foreach (ListScreen::cases() as $screen) {
            foreach ($this->read($screen) as $record) {
                self::assertNotContains('not-public-fixture', $record, $screen->value);
            }
        }
        self::assertSame(2, (int) $this->database->fetchOne('SELECT COUNT(*) FROM data_source_purge_temp'));
        self::assertSame(4, (int) $this->database->fetchOne('SELECT COUNT(*) FROM snmpagent_notifications_log'));
        self::assertSame(3, (int) $this->database->fetchOne('SELECT COUNT(*) FROM user_log'));
    }

    public function testTheDataInputCatalogRefusesAScreenItDoesNotOwnBeforeAnyQuery(): void
    {
        $catalog = new DbalDataInputAdministrationCatalog($this->database);
        $this->statements = [];
        try {
            $catalog->read(ListScreen::Users, ListFilters::fromQuery(ListScreen::Users, []));
            self::fail('A screen of another module was read.');
        } catch (\InvalidArgumentException $error) {
            self::assertSame('Unsupported administration list.', $error->getMessage());
        }
        self::assertSame([], $this->statements);
    }

    public function testPaginationIsBoundedAndStableAcrossDuplicateNames(): void
    {
        for ($id = 1; $id <= 25; ++$id) {
            $this->insert('automation_snmp', ['id' => $id, 'name' => 'same']);
        }
        $screen = ListScreen::SnmpOptions;
        $this->statements = [];
        $first = $this->catalog($screen)->read($screen, ListFilters::fromQuery($screen, ['rows' => '10']));
        self::assertCount(1, $this->statements);
        $second = $this->catalog($screen)->read($screen, ListFilters::fromQuery($screen, ['rows' => '10', 'page' => '2']));
        self::assertSame(range(1, 11), array_map('intval', array_column($first, 'id')));
        self::assertSame(range(11, 21), array_map('intval', array_column($second, 'id')));
        self::assertSame([], $this->catalog($screen)->read($screen, ListFilters::fromQuery($screen, ['rows' => '100', 'page' => '99999'])));
    }

    public function testReadAdmissionChecksConsoleFeatureRealmAndCurrentAccount(): void
    {
        $this->insert('user_auth', ['id' => 42, 'username' => 'operator', 'enabled' => 'on', 'locked' => '', 'must_change_password' => '']);
        $this->insert('settings', ['name' => 'auth_method', 'value' => '1']);
        $console = $this->createStub(ConsoleAccess::class);
        $console->method('consoleActor')->willReturn(new Actor(42, 'operator'));
        $access = new DbalAdministrationListAccess($console, $this->database);
        foreach (ListScreen::cases() as $screen) {
            $this->database->executeStatement('DELETE FROM user_auth_realm');
            $this->assertDenied($access, $screen);
            $this->insert('user_auth_realm', ['user_id' => 42, 'realm_id' => $screen->realm()]);
            $this->assertDenied($access, $screen);
            $this->insert('user_auth_realm', ['user_id' => 42, 'realm_id' => 8]);
            $access->authorize($screen);
        }
        foreach (['enabled' => '', 'locked' => 'on', 'must_change_password' => 'on'] as $field => $value) {
            $previous = $this->database->fetchOne('SELECT ' . $field . ' FROM user_auth WHERE id = 42');
            $this->database->update('user_auth', [$field => $value], ['id' => 42]);
            $this->assertDenied($access, ListScreen::NotificationReceivers);
            $this->database->update('user_auth', [$field => $previous], ['id' => 42]);
        }
        $this->database->executeStatement('DELETE FROM user_auth_realm WHERE realm_id <> 8');
        $this->insert('user_auth_group', ['id' => 3, 'enabled' => '']);
        $this->insert('user_auth_group_members', ['group_id' => 3, 'user_id' => 42]);
        $this->insert('user_auth_group_realm', ['group_id' => 3, 'realm_id' => 15]);
        $this->assertDenied($access, ListScreen::NotificationReceivers);
        $this->database->update('user_auth_group', ['enabled' => 'on'], ['id' => 3]);
        $access->authorize(ListScreen::NotificationReceivers);
        $this->insert('settings', ['name' => 'guest_user', 'value' => 'operator']);
        $this->assertDenied($access, ListScreen::NotificationReceivers);
    }

    public function testWriteAdmissionRechecksTheAccountAndRealmsUnderLocks(): void
    {
        $this->insert('user_auth', ['id' => 42, 'username' => 'operator', 'enabled' => 'on', 'locked' => '', 'must_change_password' => '']);
        $this->insert('user_auth_realm', ['user_id' => 42, 'realm_id' => 8]);
        $this->insert('user_auth_realm', ['user_id' => 42, 'realm_id' => ListScreen::DeviceTemplates->realm()]);
        $actor = new Actor(42, 'operator');
        $console = $this->createStub(ConsoleAccess::class);
        $console->method('consoleActor')->willReturnCallback(function () use (&$actor): ?Actor {
            return $actor;
        });
        $access = new DbalAdministrationListAccess($console, $this->database);
        try {
            $access->assertCurrent(ListScreen::DeviceTemplates, 42);
            self::fail('A write outside a transaction was admitted.');
        } catch (\LogicException) {
        }
        $this->database->beginTransaction();
        $access->assertCurrent(ListScreen::DeviceTemplates, 42);
        self::assertContains('SELECT realm_id FROM user_auth_realm WHERE user_id = ? AND realm_id = ? LOCK IN SHARE MODE', $this->statements);
        foreach ([[new Actor(43, 'other'), 42, false], [null, 42, true], [$actor, 43, false]] as [$current, $asked, $unauthenticated]) {
            $actor = $current;
            try {
                $access->assertCurrent(ListScreen::DeviceTemplates, $asked);
                self::fail('A different or missing actor was admitted.');
            } catch (AdministrationListDenied $error) {
                self::assertSame($unauthenticated, $error->unauthenticated);
            }
        }
        $actor = new Actor(42, 'operator');
        $this->database->delete('user_auth_realm', ['user_id' => 42, 'realm_id' => ListScreen::DeviceTemplates->realm()]);
        try {
            $access->assertCurrent(ListScreen::DeviceTemplates, 42);
            self::fail('A revoked realm was admitted.');
        } catch (AdministrationListDenied $error) {
            self::assertFalse($error->unauthenticated);
        }
        $this->database->rollBack();
    }

    public function testRememberedDeviceTemplateFiltersRoundTripPerUserAndStaleValuesAreIgnored(): void
    {
        $this->insert('user_auth', ['id' => 42, 'username' => 'operator', 'enabled' => 'on', 'locked' => '', 'must_change_password' => '']);
        $this->insert('user_auth_realm', ['user_id' => 42, 'realm_id' => 8]);
        $this->insert('user_auth_realm', ['user_id' => 42, 'realm_id' => ListScreen::DeviceTemplates->realm()]);
        $actor = new Actor(42, 'operator');
        $console = $this->createStub(ConsoleAccess::class);
        $console->method('consoleActor')->willReturnCallback(function () use (&$actor): ?Actor {
            return $actor;
        });
        $configuration = $this->createStub(LegacyConfiguration::class);
        $configuration->method('values')->willReturn(['collector_id' => 1]);
        $preferences = new DbalListPreferences($console, new DbalAdministrationListAccess($console, $this->database), new DbalJsonFilterPreferences($this->database, $configuration), $configuration);
        $screen = ListScreen::DeviceTemplates;
        self::assertNull($preferences->load($screen));
        $filters = ['filter' => 'Edge', 'rows' => '50', 'page' => '2', 'sort_column' => 'hosts', 'sort_direction' => 'DESC', 'class' => 'router', 'graph_template' => '3', 'has_hosts' => 'true'];
        $preferences->save($screen, $filters);
        self::assertSame($filters, $preferences->load($screen));
        // Another list and another user keep their own row.
        self::assertSame(1, (int) $this->database->fetchOne('SELECT COUNT(*) FROM settings_user WHERE user_id = 42 AND name = ?', ['list_filters_device_templates']));
        $actor = new Actor(7, 'someone');
        self::assertNull($preferences->load($screen));
        $actor = new Actor(42, 'operator');
        // An empty set forgets the filters.
        $preferences->save($screen, []);
        self::assertSame([], $preferences->load($screen));
        // A stored value the list would now refuse, or a key it never had, is ignored instead of breaking the page.
        foreach ([['rows' => '0'], ['class' => 'Router'], ['graph_template' => '03'], ['has_hosts' => 'yes'], ['unknown' => 'x'], ['page' => 3]] as $stored) {
            $this->database->executeStatement('REPLACE INTO settings_user (user_id, name, value) VALUES (42, ?, ?)', ['list_filters_device_templates', json_encode($stored)]);
            self::assertNull($preferences->load($screen), json_encode($stored));
        }
        // A write the list would refuse, or from a user whose access was revoked, stores nothing.
        $this->database->executeStatement('DELETE FROM settings_user');
        try {
            $preferences->save($screen, ['class' => 'Router']);
            self::fail('A key or value outside the list was stored.');
        } catch (\InvalidArgumentException) {
        }
        try {
            $preferences->save($screen, ['nope' => 'x']);
            self::fail('A key outside the list was stored.');
        } catch (\InvalidArgumentException) {
        }
        $this->database->delete('user_auth_realm', ['user_id' => 42, 'realm_id' => ListScreen::DeviceTemplates->realm()]);
        try {
            $preferences->save($screen, $filters);
            self::fail('A revoked user wrote a preference.');
        } catch (AdministrationListDenied) {
        }
        $actor = null;
        try {
            $preferences->load($screen);
            self::fail('An anonymous read was admitted.');
        } catch (AdministrationListDenied $error) {
            self::assertTrue($error->unauthenticated);
        }
        try {
            $preferences->save($screen, $filters);
            self::fail('An anonymous write was admitted.');
        } catch (AdministrationListDenied $error) {
            self::assertTrue($error->unauthenticated);
        }
        self::assertSame(0, (int) $this->database->fetchOne('SELECT COUNT(*) FROM settings_user'));
        // A remote collector never writes the primary's settings.
        $remote = $this->createStub(LegacyConfiguration::class);
        $remote->method('values')->willReturn(['collector_id' => 2]);
        $actor = new Actor(42, 'operator');
        (new DbalListPreferences($console, new DbalAdministrationListAccess($console, $this->database), new DbalJsonFilterPreferences($this->database, $remote), $remote))->save($screen, $filters);
        self::assertSame(0, (int) $this->database->fetchOne('SELECT COUNT(*) FROM settings_user'));
    }

    private function assertDenied(DbalAdministrationListAccess $access, ListScreen $screen): void
    {
        try {
            $access->authorize($screen);
            self::fail('An ungranted list was admitted: ' . $screen->value);
        } catch (AdministrationListDenied $error) {
            self::assertFalse($error->unauthenticated);
        }
    }

    private function catalog(ListScreen $screen): AdministrationCatalog
    {
        foreach ([new DbalIdentityAccessAdministrationCatalog($this->database), new DbalGraphingAdministrationCatalog($this->database), new DbalDataInputAdministrationCatalog($this->database), new DbalAutomationAdministrationCatalog($this->database), new DbalPlatformAdministrationCatalog($this->database)] as $catalog) {
            if ($catalog->supports($screen)) {
                return $catalog;
            }
        }
        throw new \LogicException('Missing catalog.');
    }

    private function read(ListScreen $screen): array
    {
        return $this->catalog($screen)->read($screen, ListFilters::fromQuery($screen, []));
    }

    public function testUserFiltersUseTheOldPagesRules(): void
    {
        $screen = ListScreen::Users;
        $catalog = $this->catalog($screen);
        self::assertInstanceOf(AdministrationFilterChoices::class, $catalog);
        // Realm, days since the last login or null for none.
        foreach ([1 => [0, 1], 2 => [2, 20], 3 => [3, 45], 4 => [1001, 100], 5 => [1002, 200], 6 => [0, null]] as $id => [$realm, $days]) {
            $this->insert('user_auth', ['id' => $id, 'username' => 'user' . $id, 'realm' => $realm]);
            if ($days !== null) {
                $this->database->executeStatement("INSERT INTO user_log (username, user_id, time, result, ip) VALUES (?, ?, DATE_SUB(NOW(), INTERVAL $days DAY), 1, ''), (?, ?, DATE_SUB(NOW(), INTERVAL 300 DAY), 1, '')", ['user' . $id, $id, 'user' . $id, $id]);
            }
        }
        foreach ([[7, 'Alpha', 'Second'], [8, 'Beta', 'First'], [9, 'Gamma', '']] as [$id, $name, $description]) {
            $this->insert('user_auth_group', ['id' => $id, 'name' => $name, 'description' => $description]);
        }
        foreach ([[7, 1], [7, 4], [8, 1]] as [$group, $user]) {
            $this->insert('user_auth_group_members', ['group_id' => $group, 'user_id' => $user]);
        }
        $shown = static fn(array $query): array => array_map('intval', array_column($catalog->read($screen, ListFilters::fromQuery($screen, $query + ['sort_column' => 'id'])), 'id'));
        foreach (['-1' => [1, 2, 3, 4, 5, 6], '0' => [1, 6], '2' => [2], '3' => [3], '4' => [4, 5]] as $realm => $ids) {
            self::assertSame($ids, $shown(['realm' => (string) $realm]), 'realm ' . $realm);
        }
        foreach (['-1' => [1, 2, 3, 4, 5, 6], '7' => [1, 4], '8' => [1], '99' => []] as $group => $ids) {
            self::assertSame($ids, $shown(['group' => (string) $group]), 'group ' . $group);
        }
        foreach ([[1, 2, 3, 4, 5, 6], [1], [1, 2], [3, 4, 5], [4, 5], [5], [6]] as $login => $ids) {
            self::assertSame($ids, $shown(['login' => (string) $login]), 'login ' . $login);
        }
        // A new name does not make an active account look unused.
        $this->database->update('user_auth', ['username' => 'renamed'], ['id' => 2]);
        self::assertSame([[1, 2], [6]], [$shown(['login' => '2']), $shown(['login' => '6'])]);
        // Every filter narrows the others and the search, whose own alternatives stay together.
        self::assertSame([4], $shown(['filter' => 'user', 'group' => '7', 'realm' => '4', 'login' => '4']));
        self::assertSame([], $shown(['filter' => 'user1', 'realm' => '4']));
        self::assertSame(['group' => [8 => 'First', 9 => 'Gamma', 7 => 'Second']], $catalog->choices($screen, ListFilters::fromQuery($screen, [])));
        self::assertSame([], $catalog->choices(ListScreen::UserGroups, ListFilters::fromQuery(ListScreen::UserGroups, [])));
    }

    public function testDeviceTemplateFiltersUseTheOldPagesRules(): void
    {
        $screen = ListScreen::DeviceTemplates;
        $catalog = $this->catalog($screen);
        self::assertInstanceOf(AdministrationFilterChoices::class, $catalog);
        // Router with a device and a direct graph template, switch with a data query that reaches another one, an unused firewall, and a template without class.
        foreach ([[1, 'Router edge', 'router'], [2, 'Switch core', 'switch'], [3, 'Firewall', 'firewall'], [4, 'Classless', '']] as [$id, $name, $class]) {
            $this->insert('host_template', ['id' => $id, 'name' => $name, 'class' => $class]);
        }
        $this->insert('host', ['id' => 1, 'host_template_id' => 1]);
        $this->insert('host', ['id' => 2, 'host_template_id' => 1]);
        $this->insert('host', ['id' => 3, 'host_template_id' => 2]);
        $this->insert('graph_templates', ['id' => 10, 'name' => 'Traffic']);
        $this->insert('graph_templates', ['id' => 11, 'name' => 'CPU']);
        $this->insert('graph_templates', ['id' => 12, 'name' => 'Unlinked']);
        $this->insert('host_template_graph', ['host_template_id' => 1, 'graph_template_id' => 10]);
        $this->insert('snmp_query', ['id' => 20, 'name' => 'Interfaces', 'data_input_id' => 0]);
        $this->insert('snmp_query_graph', ['id' => 20, 'snmp_query_id' => 20, 'graph_template_id' => 11]);
        $this->insert('host_template_snmp_query', ['host_template_id' => 2, 'snmp_query_id' => 20]);
        $names = fn(array $query): array => array_column($catalog->read($screen, ListFilters::fromQuery($screen, $query + ['sort_column' => 'id'])), 'name');

        self::assertSame(['Router edge', 'Switch core', 'Firewall', 'Classless'], $names([]));
        self::assertSame(['Router edge'], $names(['class' => 'router']));
        self::assertSame([], $names(['class' => 'unassigned']));
        self::assertSame(['Router edge'], $names(['graph_template' => '10']));
        self::assertSame(['Switch core'], $names(['graph_template' => '11']));
        self::assertSame([], $names(['graph_template' => '12']));
        self::assertSame(['Router edge', 'Switch core'], $names(['has_hosts' => 'true']));
        self::assertSame(['Router edge'], $names(['has_hosts' => 'true', 'class' => 'router', 'graph_template' => '10']));
        self::assertSame([], $names(['has_hosts' => 'true', 'class' => 'switch', 'graph_template' => '10']));
        // The name search still applies, and a quoted value cannot widen any filter.
        self::assertSame(['Switch core'], $names(['filter' => 'core', 'has_hosts' => 'true']));
        self::assertSame([], $names(['filter' => "' OR 1=1 --", 'class' => 'router']));
        // The usage switch keeps the hosts column and paging working together.
        $page = $catalog->read($screen, ListFilters::fromQuery($screen, ['rows' => '1', 'page' => '2', 'sort_column' => 'id', 'has_hosts' => 'true']));
        self::assertSame(['Switch core'], array_column($page, 'name'));
        self::assertSame(['1'], array_map('strval', array_column($page, 'hosts')));

        // Choices: every graph template a device template reaches, narrowed to the class, by name.
        $all = $catalog->choices($screen, ListFilters::fromQuery($screen, []));
        self::assertSame(['graph_template' => ['11' => 'CPU', '10' => 'Traffic']], $all);
        self::assertSame(['graph_template' => ['10' => 'Traffic']], $catalog->choices($screen, ListFilters::fromQuery($screen, ['class' => 'router'])));
        self::assertSame(['graph_template' => []], $catalog->choices($screen, ListFilters::fromQuery($screen, ['class' => 'firewall'])));
        // The other screens need no read for choices.
        $before = count($this->statements);
        self::assertSame([], $catalog->choices(ListScreen::GraphTemplates, ListFilters::fromQuery(ListScreen::GraphTemplates, [])));
        self::assertCount($before, $this->statements);
    }

    public function testAggregateTemplateHasGraphsHidesTemplatesNoAggregateGraphUses(): void
    {
        $screen = ListScreen::AggregateTemplates;
        $catalog = $this->catalog($screen);
        $this->insert('graph_templates', ['id' => 7, 'name' => 'Traffic']);
        foreach ([[1, 'Busy'], [2, 'Idle'], [3, 'Traffic roll-up']] as [$id, $name]) {
            $this->insert('aggregate_graph_templates', ['id' => $id, 'name' => $name, 'graph_template_id' => 7]);
        }
        $this->insert('aggregate_graphs', ['id' => 1, 'aggregate_template_id' => 1]);
        $this->insert('aggregate_graphs', ['id' => 2, 'aggregate_template_id' => 1]);
        $this->insert('aggregate_graphs', ['id' => 3, 'aggregate_template_id' => 3]);
        $names = fn(array $query): array => array_column($catalog->read($screen, ListFilters::fromQuery($screen, $query + ['sort_column' => 'id'])), 'name');

        self::assertSame(['Busy', 'Idle', 'Traffic roll-up'], $names([]));
        self::assertSame(['Busy', 'Idle', 'Traffic roll-up'], $names(['has_graphs' => 'false']));
        self::assertSame(['Busy', 'Traffic roll-up'], $names(['has_graphs' => 'true']));
        // The name search still applies, to the template and to its graph template, and a quoted value cannot widen the switch.
        self::assertSame(['Traffic roll-up'], $names(['has_graphs' => 'true', 'filter' => 'roll']));
        self::assertSame(['Busy', 'Traffic roll-up'], $names(['has_graphs' => 'true', 'filter' => 'Traffic']));
        self::assertSame([], $names(['has_graphs' => 'true', 'filter' => "' OR 1=1 --"]));
        $page = $catalog->read($screen, ListFilters::fromQuery($screen, ['rows' => '1', 'page' => '2', 'sort_column' => 'id', 'has_graphs' => 'true']));
        self::assertSame(['Traffic roll-up'], array_column($page, 'name'));
        self::assertSame(['1'], array_map('strval', array_column($page, 'graphs')));
    }

    public function testGraphTemplateHasGraphsHidesTemplatesNoGraphUses(): void
    {
        $screen = ListScreen::GraphTemplates;
        $catalog = $this->catalog($screen);
        foreach ([[1, 'Busy'], [2, 'Idle'], [3, 'Traffic roll-up']] as [$id, $name]) {
            $this->insert('graph_templates', ['id' => $id, 'name' => $name]);
            $this->insert('graph_templates_graph', ['id' => $id, 'graph_template_id' => $id, 'local_graph_id' => 0, 'height' => 100, 'width' => 200]);
        }
        foreach ([[1, 1], [2, 1], [3, 3]] as [$id, $template]) {
            $this->insert('graph_local', ['id' => $id, 'graph_template_id' => $template]);
        }
        $names = fn(array $query): array => array_column($catalog->read($screen, ListFilters::fromQuery($screen, $query + ['sort_column' => 'id'])), 'name');

        self::assertSame(['Busy', 'Idle', 'Traffic roll-up'], $names([]));
        self::assertSame(['Busy', 'Idle', 'Traffic roll-up'], $names(['has_graphs' => 'false']));
        self::assertSame(['Busy', 'Traffic roll-up'], $names(['has_graphs' => 'true']));
        // The name search still applies, and a quoted value cannot widen the switch.
        self::assertSame(['Traffic roll-up'], $names(['has_graphs' => 'true', 'filter' => 'roll']));
        self::assertSame([], $names(['has_graphs' => 'true', 'filter' => "' OR 1=1 --"]));
        $page = $catalog->read($screen, ListFilters::fromQuery($screen, ['rows' => '1', 'page' => '2', 'sort_column' => 'id', 'has_graphs' => 'true']));
        self::assertSame(['Traffic roll-up'], array_column($page, 'name'));
        self::assertSame(['1'], array_map('strval', array_column($page, 'graphs')));
    }

    public function testPageSizeReadsTheRowsAndUsageSettingsLikeTheOldLists(): void
    {
        $size = new DbalListPageSize($this->database);
        self::assertSame([25, false], [$size->defaultRows(), $size->defaultHasItems()]);
        $this->insert('settings', ['name' => 'num_rows_table', 'value' => '40']);
        $this->insert('settings', ['name' => 'default_has', 'value' => 'on']);
        self::assertSame([40, true], [$size->defaultRows(), $size->defaultHasItems()]);
        $this->database->update('settings', ['value' => ''], ['name' => 'default_has']);
        $this->database->update('settings', ['value' => '5001'], ['name' => 'num_rows_table']);
        self::assertSame([25, false], [$size->defaultRows(), $size->defaultHasItems()]);
    }

    public function testResizeDefaultsReadTheNewGraphTemplateSettingsAndFallBackToTheShippedOnes(): void
    {
        $defaults = new DbalGraphTemplateResizeDefaults($this->database);
        self::assertSame(['width' => '700', 'height' => '200', 'image_format' => '3'], $defaults->read());
        foreach (['default_graph_width' => '900', 'default_graph_height' => '', 'default_image_format' => '1', 'num_rows_table' => '40'] as $name => $value) {
            $this->insert('settings', ['name' => $name, 'value' => $value]);
        }
        // A stored value wins, an empty one is the shipped default, and an unrelated setting is not read.
        self::assertSame(['width' => '900', 'height' => '200', 'image_format' => '1'], $defaults->read());
    }

    /** Fill required columns from actual metadata, never from an invented schema. */
    private function insert(string $table, array $values): void
    {
        foreach ($this->database->fetchAllAssociative('SHOW COLUMNS FROM `' . $table . '`') as $column) {
            if (!array_key_exists($column['Field'], $values) && $column['Null'] === 'NO' && $column['Default'] === null && !str_contains($column['Extra'], 'auto_increment')) {
                $values[$column['Field']] = preg_match('/int|float|double|decimal/', $column['Type']) ? 0 : '';
            }
        }
        $this->database->insert($table, $values);
    }

    private function seed(): void
    {
        $this->insert('host_template', ['id' => 7, 'name' => 'Device template', 'class' => 'router']);
        $this->insert('host', ['id' => 7, 'host_template_id' => 7]);
        $this->insert('graph_templates', ['id' => 7, 'name' => 'Graph template']);
        $this->insert('graph_templates_graph', ['id' => 7, 'graph_template_id' => 7, 'local_graph_id' => 0, 'height' => 100, 'width' => 200]);
        $this->insert('data_input', ['id' => 7, 'name' => 'Template input']);
        $this->insert('data_source_profiles', ['id' => 7, 'name' => 'Template profile']);
        $this->insert('data_template', ['id' => 7, 'name' => 'Data template']);
        $this->insert('data_template_data', ['id' => 7, 'data_template_id' => 7, 'local_data_id' => 0, 'data_input_id' => 7, 'data_source_profile_id' => 7, 'active' => 'on']);
        foreach ([8, 9] as $id) {
            $this->insert('data_template_data', ['id' => $id, 'data_template_id' => 7, 'local_data_id' => $id, 'active' => '', 'data_input_id' => 0]);
        }
        $this->insert('aggregate_graph_templates', ['id' => 7, 'name' => 'Aggregate template', 'graph_template_id' => 7]);
        $this->insert('aggregate_graphs', ['id' => 7, 'aggregate_template_id' => 7]);
        $this->insert('snmp_query', ['id' => 7, 'name' => 'Data query', 'data_input_id' => 7]);
        foreach ([7, 8, 9] as $id) {
            $this->insert('graph_local', ['id' => $id, 'snmp_query_id' => 7, 'graph_template_id' => 7]);
            $this->insert('snmp_query_graph', ['id' => $id, 'snmp_query_id' => 7, 'graph_template_id' => $id === 9 ? 8 : 7]);
            $this->insert('automation_snmp_items', ['id' => $id, 'snmp_id' => 7, 'snmp_version' => $id - 6]);
        }
        $this->insert('automation_snmp', ['id' => 7, 'name' => 'SNMP options']);
        foreach ([7, 8] as $id) {
            $this->insert('automation_networks', ['id' => $id, 'name' => 'Network ' . $id, 'snmp_id' => 7, 'enabled' => 'on', 'up_hosts' => 99]);
        }
        foreach ([0, 1, 2] as $status) {
            $this->insert('automation_ips', ['ip_address' => '192.0.2.' . ($status + 1), 'network_id' => 7, 'status' => $status]);
        }
        $this->insert('automation_processes', ['pid' => 1, 'network_id' => 7, 'status' => 'running', 'up_hosts' => 4, 'snmp_hosts' => 2]);
        $this->insert('automation_processes', ['pid' => 2, 'network_id' => 7, 'status' => 'done', 'up_hosts' => 1, 'snmp_hosts' => 1]);
        $this->insert('automation_graph_rules', ['id' => 7, 'name' => 'Graph rule', 'snmp_query_id' => 7, 'graph_type_id' => 7]);
        $this->insert('automation_tree_rules', ['id' => 7, 'name' => 'Tree rule', 'tree_id' => 7, 'tree_item_id' => 7]);
        $this->insert('graph_tree', ['id' => 7, 'name' => 'Tree']);
        $this->insert('graph_tree_items', ['id' => 7, 'graph_tree_id' => 7, 'title' => 'Subtree']);
        $this->insert('snmpagent_managers', ['id' => 7, 'description' => 'Receiver', 'hostname' => 'receiver.invalid']);
        foreach ([7, 8] as $id) {
            $this->insert('snmpagent_managers_notifications', ['manager_id' => 7, 'notification' => 'notification' . $id, 'mib' => 'test']);
        }
        foreach ([7, 8, 9] as $id) {
            $this->insert('snmpagent_notifications_log', ['id' => $id, 'manager_id' => 7]);
        }
        $this->insert('user_auth', ['id' => 7, 'username' => 'operator-seven', 'full_name' => 'Current User', 'enabled' => 'on', 'realm' => 0]);
        $this->insert('user_auth', ['id' => 8, 'username' => 'different', 'full_name' => 'Peer', 'enabled' => 'on', 'realm' => 1007]);
        $this->insert('user_auth_group', ['id' => 7, 'name' => 'Group seven', 'description' => 'Test group']);
        $this->insert('user_auth_group_members', ['group_id' => 7, 'user_id' => 7]);
        $this->insert('user_auth_group_members', ['group_id' => 7, 'user_id' => 8]);
        $this->insert('user_domains', ['domain_id' => 7, 'domain_name' => 'Domain seven', 'type' => 1, 'defdomain' => 1, 'user_id' => 7]);
        $this->insert('user_domains_ldap', ['domain_id' => 7, 'cn_full_name' => 'displayName', 'cn_email' => 'mail', 'specific_password' => 'not-public-fixture']);
        foreach ([['operator-seven', 7, '2026-01-01 12:00:00'], ['old-name', 7, '2026-02-01 12:00:00'], ['operator-seven', 8, '2026-03-01 12:00:00']] as [$username, $id, $time]) {
            $this->insert('user_log', ['username' => $username, 'user_id' => $id, 'time' => $time, 'result' => 1, 'ip' => '192.0.2.7']);
        }
        $this->database->update('graph_tree', ['user_id' => 7, 'modified_by' => 7], ['id' => 7]);
        $this->insert('graph_tree', ['id' => 8, 'name' => 'Empty tree']);
        $this->insert('graph_tree_items', ['id' => 8, 'graph_tree_id' => 7, 'site_id' => 3]);
        $this->insert('graph_tree_items', ['id' => 9, 'graph_tree_id' => 7, 'host_id' => 7]);
        $this->insert('graph_tree_items', ['id' => 10, 'graph_tree_id' => 7, 'local_graph_id' => 7]);
        $this->insert('graph_tree_items', ['id' => 11, 'graph_tree_id' => 7, 'title' => 'Other branch']);
        $this->insert('poller', ['id' => 7, 'name' => 'Collector seven', 'hostname' => 'collector.invalid', 'status' => 1, 'last_status' => date('Y-m-d H:i:s'), 'dbpass' => 'not-public-fixture']);
        $this->insert('poller', ['id' => 8, 'name' => 'Disabled collector', 'disabled' => 'on', 'status' => 1, 'last_status' => '2000-01-01 00:00:00']);
        $this->database->update('host', ['poller_id' => 7], ['id' => 7]);
        $this->insert('automation_devices', ['id' => 7, 'hostname' => 'Found router', 'ip' => '192.0.2.7', 'sysName' => 'router:seven', 'sysUptime' => 123400, 'snmp_password' => 'not-public-fixture']);
        $this->insert('data_source_purge_temp', ['id' => 7, 'name' => 'orphan.rrd', 'data_template_id' => 7, 'size' => 2048]);
        $this->insert('data_source_purge_temp', ['id' => 8, 'name' => 'in-use.rrd', 'in_cacti' => 1]);
        foreach (['1.3.6.1', '1.3.6.2'] as $oid) {
            $this->insert('snmpagent_cache', ['oid' => $oid, 'name' => 'testNotification', 'mib' => $oid, 'value' => 'sample', 'description' => '<b>description</b>']);
        }
        $this->database->executeStatement("UPDATE snmpagent_notifications_log SET notification = 'testNotification', mib = '1.3.6.1', time = 1700000000");
        $this->insert('snmpagent_notifications_log', ['id' => 10, 'manager_id' => 99, 'notification' => 'orphan', 'mib' => 'orphan', 'time' => 1700000001]);

    }
}
