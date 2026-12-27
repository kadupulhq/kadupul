<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\AdministrationCatalogNative;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware;
use Kadupul\Automation\Infrastructure\Persistence\DbalAutomationAdministrationCatalog;
use Kadupul\DataInput\Infrastructure\Persistence\DbalDataInputAdministrationCatalog;
use Kadupul\Graphing\Infrastructure\Persistence\DbalGraphingAdministrationCatalog;
use Kadupul\Graphing\Infrastructure\Persistence\DbalGraphTemplateResizeDefaults;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Infrastructure\Persistence\DbalIdentityAccessAdministrationCatalog;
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
use Psr\Log\AbstractLogger;

// Each case owns a schema and executes the shipped MySQL table definitions.

beforeEach(function (): void {
    $this->admin = null;
    $this->database = null;
    $this->schema = null;
    $this->statements = [];
    $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
    if (!is_string($dsn) || !str_starts_with($dsn, 'mysql:')) {
        $this->markTestSkipped('Set KADUPUL_TEST_MYSQL_DSN for native administration catalog verification.');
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
    expect($source)->not->toBeFalse();
    foreach (['host_template', 'host', 'graph_templates', 'graph_templates_graph', 'graph_local', 'data_template', 'data_template_data', 'data_source_profiles', 'data_input', 'aggregate_graph_templates', 'aggregate_graphs', 'snmp_query', 'snmp_query_graph', 'host_template_graph', 'host_template_snmp_query', 'automation_snmp', 'automation_snmp_items', 'automation_networks', 'automation_processes', 'automation_ips', 'automation_graph_rules', 'automation_tree_rules', 'graph_tree', 'graph_tree_items', 'poller', 'snmpagent_managers', 'snmpagent_managers_notifications', 'snmpagent_notifications_log', 'settings', 'user_auth', 'user_auth_realm', 'user_auth_group', 'user_auth_group_members', 'user_auth_group_realm', 'settings_user', 'automation_devices', 'data_source_purge_temp', 'user_log', 'user_domains', 'user_domains_ldap', 'snmpagent_cache'] as $table) {
        expect(preg_match('/CREATE TABLE `?' . preg_quote($table, '/') . '`?\s*\(.*?\)\s*ENGINE=[^;]+;/is', $source, $match))->toBe(1, $table);
        $this->database->executeStatement($match[0]);
    }
});

afterEach(function (): void {
    $this->database?->close();
    if ($this->admin !== null && $this->schema !== null) {
        $this->admin->exec('DROP DATABASE `' . $this->schema . '`');
    }
});

test('discovered devices match the stored OS before display formatting and pagination', function (): void {
    $screen = ListScreen::DiscoveredDevices;
    foreach (['Linux', 'Router:OS', 'Router OS', 'Router:OS', ''] as $i => $os) {
        insert('automation_devices', ['id' => $i + 1, 'ip' => '192.0.2.' . ($i + 1), 'os' => $os, 'hostname' => $i === 3 ? 'branch' : 'edge']);
    }
    $catalog = new DbalAutomationAdministrationCatalog($this->database);
    $devices = static fn(array $query): array => array_map('intval', array_column($catalog->read($screen, ListFilters::fromQuery($screen, $query + ['sort_column' => 'id'])), 'id'));
    expect($devices(['os' => 'Router:OS']))->toBe([2, 4])
        ->and($devices(['filter' => 'edge', 'os' => 'Router:OS']))->toBe([2])
        ->and($devices(['os' => 'Router:OS', 'rows' => '1', 'page' => '2']))->toBe([4])
        ->and($devices(['os' => 'Router%']))->toBe([])
        ->and($devices(['os' => '-1']))->toBe([1, 2, 3, 4, 5]);
    $choices = $catalog->choices($screen, ListFilters::fromQuery($screen, []));
    expect($choices['os'])->toHaveCount(3)->toHaveKey('Router:OS')->toHaveKey('Router OS');
});

test('all queries read actual schema and every supported sort', function (): void {
    foreach (ListScreen::cases() as $screen) {
        expect(catalog($screen)->read($screen, ListFilters::fromQuery($screen, [])))->toBe([]);
    }
    seed();
    foreach (ListScreen::cases() as $screen) {
        foreach (array_keys($screen->columns()) as $column) {
            foreach (['ASC', 'DESC'] as $direction) {
                $this->statements = [];
                $records = catalog($screen)->read($screen, ListFilters::fromQuery($screen, ['sort_column' => $column, 'sort_direction' => $direction]));
                expect($this->statements)->toHaveCount(1, 'One bounded query per list, independent of row count.')
                    ->and($records)->not->toBeEmpty($screen->value . ':' . $column)
                    ->and(array_diff(array_keys($records[0]), [...array_keys($screen->columns()), 'id']))->toBe([], $screen->value)
                    ->and(array_diff(array_keys($screen->columns()), array_keys($records[0])))->toBe([], $screen->value);
            }
        }
        expect(catalog($screen)->read($screen, ListFilters::fromQuery($screen, ['filter' => "' OR 1=1 --"])))->toBe([]);
    }
    $options = read(ListScreen::SnmpOptions)[0];
    expect(array_map('intval', [$options['networks'], $options['totals'], $options['v1entries'], $options['v2entries'], $options['v3entries']]))->toBe([2, 3, 1, 1, 1]);
    $data = read(ListScreen::DataTemplates)[0];
    expect([$data['data_input_method'], $data['profile_name'], $data['active'], (int) $data['data_sources']])->toBe(['Template input', 'Template profile', 'on', 2]);
    $queries = read(ListScreen::DataQueries)[0];
    expect([(int) $queries['graphs'], (int) $queries['templates']])->toBe([3, 2]);
    $receiver = read(ListScreen::NotificationReceivers)[0];
    expect([(int) $receiver['count_notify'], (int) $receiver['count_log']])->toBe([2, 3])
        ->and((int) $this->database->fetchOne('SELECT COUNT(*) FROM automation_processes'))->toBe(2);
    $network = read(ListScreen::Networks)[0];
    expect($network['network_status'])->toBe('Running')
        ->and(array_map('intval', [$network['pending'], $network['running'], $network['done'], $network['up_hosts'], $network['snmp_hosts']]))->toBe([1, 1, 1, 5, 3]);
});

test('second batch preserves identity counts and diagnostic ownership', function (): void {
    seed();
    $users = array_column(read(ListScreen::Users), null, 'id');
    // By account id alone, as user_admin.php did: account 7 last signed in under its former name.
    expect($users[7]['last_attempt'])->toBe('2026-02-01 12:00:00')
        ->and($users[8]['last_attempt'])->toBe('2026-03-01 12:00:00')
        ->and($users[8]['domain_name'])->toBe('Domain seven');
    $log = read(ListScreen::LoginHistory);
    expect($log)->toHaveCount(3)
        ->and($log[0]['login_time'])->toBe('2026-03-01 12:00:00')
        ->and($log[0]['full_name'])->toBeNull()
        ->and($log[1]['full_name'])->toBeNull()
        ->and($log[2]['full_name'])->toBe('Current User')
        ->and(array_unique(array_column($log, 'id')))->toHaveCount(3)
        ->and((int) read(ListScreen::UserGroups)[0]['members'])->toBe(2);
    $domain = read(ListScreen::UserDomains)[0];
    expect([$domain['effective_user'], $domain['cn_full_name'], $domain['cn_email']])->toBe(['operator-seven', 'displayName', 'mail']);
    $trees = array_column(read(ListScreen::Trees), null, 'id');
    expect(array_map('intval', [$trees[7]['sites'], $trees[7]['branches'], $trees[7]['hosts'], $trees[7]['graphs']]))->toBe([1, 2, 1, 1])
        ->and((int) $trees[8]['branches'])->toBe(0);
    $screen = ListScreen::Trees;
    $filtered = catalog($screen)->read($screen, ListFilters::fromQuery($screen, ['filter' => 'Subtree']));
    expect($filtered)->toHaveCount(1)
        ->and((int) $filtered[0]['branches'])->toBe(2);
    // automation_graph_rules.php matches the rule, graph type and data query names.
    $this->database->executeStatement("UPDATE snmp_query_graph SET name = 'Interface Traffic' WHERE id = 7");
    $screen = ListScreen::GraphRules;
    foreach (['Graph rule', 'Interface', 'Data query'] as $search) {
        expect(array_map('strval', array_column(catalog($screen)->read($screen, ListFilters::fromQuery($screen, ['filter' => $search])), 'id')))->toBe(['7'], $search);
    }
    expect(catalog($screen)->read($screen, ListFilters::fromQuery($screen, ['filter' => 'Tree rule'])))->toBe([]);
    $collectors = array_column(read(ListScreen::Collectors), null, 'id');
    expect((int) $collectors[7]['hosts'])->toBe(1)
        ->and((int) $collectors[8]['collector_status'])->toBe(4)
        ->and(array_column(read(ListScreen::RrdCandidates), 'name'))->toBe(['orphan.rrd'])
        ->and((float) read(ListScreen::RrdCandidates)[0]['size_kib'])->toBe(2.0);
    $discovered = read(ListScreen::DiscoveredDevices)[0];
    expect($discovered['sys_name'])->toBe('router seven')
        ->and((int) $discovered['uptime_seconds'])->toBe(1234)
        ->and(read(ListScreen::SnmpObjects))->toHaveCount(2);
    $notifications = read(ListScreen::SnmpNotifications);
    expect($notifications)->toHaveCount(4)
        ->and($notifications[0]['name'])->toBe('orphan')
        ->and($notifications[0]['hostname'])->toBeNull();
    foreach (ListScreen::cases() as $screen) {
        foreach (read($screen) as $record) {
            expect($record)->not->toInclude('not-public-fixture', $screen->value);
        }
    }
    expect((int) $this->database->fetchOne('SELECT COUNT(*) FROM data_source_purge_temp'))->toBe(2)
        ->and((int) $this->database->fetchOne('SELECT COUNT(*) FROM snmpagent_notifications_log'))->toBe(4)
        ->and((int) $this->database->fetchOne('SELECT COUNT(*) FROM user_log'))->toBe(3);
});

test('the data input catalog refuses a screen it does not own before any query', function (): void {
    $catalog = new DbalDataInputAdministrationCatalog($this->database);
    $this->statements = [];
    expect(fn() => $catalog->read(ListScreen::Users, ListFilters::fromQuery(ListScreen::Users, [])))->toThrow(function (\InvalidArgumentException $error): void {
        expect($error->getMessage())->toBe('Unsupported administration list.');
    }, message: 'A screen of another module was read.');
    expect($this->statements)->toBe([]);
});

test('pagination is bounded and stable across duplicate names', function (): void {
    for ($id = 1; $id <= 25; ++$id) {
        insert('automation_snmp', ['id' => $id, 'name' => 'same']);
    }
    $screen = ListScreen::SnmpOptions;
    $this->statements = [];
    $first = catalog($screen)->read($screen, ListFilters::fromQuery($screen, ['rows' => '10']));
    expect($this->statements)->toHaveCount(1);
    $second = catalog($screen)->read($screen, ListFilters::fromQuery($screen, ['rows' => '10', 'page' => '2']));
    expect(array_map('intval', array_column($first, 'id')))->toBe(range(1, 11))
        ->and(array_map('intval', array_column($second, 'id')))->toBe(range(11, 21))
        ->and(catalog($screen)->read($screen, ListFilters::fromQuery($screen, ['rows' => '100', 'page' => '99999'])))->toBe([]);
});

test('read admission checks console feature realm and current account', function (): void {
    insert('user_auth', ['id' => 42, 'username' => 'operator', 'enabled' => 'on', 'locked' => '', 'must_change_password' => '']);
    insert('settings', ['name' => 'auth_method', 'value' => '1']);
    $console = $this->createStub(ConsoleAccess::class);
    $console->method('consoleActor')->willReturn(new Actor(42, 'operator'));
    $access = new DbalAdministrationListAccess($console, $this->database);
    foreach (ListScreen::cases() as $screen) {
        $this->database->executeStatement('DELETE FROM user_auth_realm');
        assertDenied($access, $screen);
        insert('user_auth_realm', ['user_id' => 42, 'realm_id' => $screen->realm()]);
        assertDenied($access, $screen);
        insert('user_auth_realm', ['user_id' => 42, 'realm_id' => 8]);
        $access->authorize($screen);
    }
    foreach (['enabled' => '', 'locked' => 'on', 'must_change_password' => 'on'] as $field => $value) {
        $previous = $this->database->fetchOne('SELECT ' . $field . ' FROM user_auth WHERE id = 42');
        $this->database->update('user_auth', [$field => $value], ['id' => 42]);
        assertDenied($access, ListScreen::NotificationReceivers);
        $this->database->update('user_auth', [$field => $previous], ['id' => 42]);
    }
    $this->database->executeStatement('DELETE FROM user_auth_realm WHERE realm_id <> 8');
    insert('user_auth_group', ['id' => 3, 'enabled' => '']);
    insert('user_auth_group_members', ['group_id' => 3, 'user_id' => 42]);
    insert('user_auth_group_realm', ['group_id' => 3, 'realm_id' => 15]);
    assertDenied($access, ListScreen::NotificationReceivers);
    $this->database->update('user_auth_group', ['enabled' => 'on'], ['id' => 3]);
    $access->authorize(ListScreen::NotificationReceivers);
    insert('settings', ['name' => 'guest_user', 'value' => 'operator']);
    assertDenied($access, ListScreen::NotificationReceivers);
});

test('write admission rechecks the account and realms under locks', function (): void {
    insert('user_auth', ['id' => 42, 'username' => 'operator', 'enabled' => 'on', 'locked' => '', 'must_change_password' => '']);
    insert('user_auth_realm', ['user_id' => 42, 'realm_id' => 8]);
    insert('user_auth_realm', ['user_id' => 42, 'realm_id' => ListScreen::DeviceTemplates->realm()]);
    $actor = new Actor(42, 'operator');
    $console = $this->createStub(ConsoleAccess::class);
    $console->method('consoleActor')->willReturnCallback(function () use (&$actor): ?Actor {
        return $actor;
    });
    $access = new DbalAdministrationListAccess($console, $this->database);
    expect(fn() => $access->assertCurrent(ListScreen::DeviceTemplates, 42))->toThrow(\LogicException::class, message: 'A write outside a transaction was admitted.');
    $this->database->beginTransaction();
    $access->assertCurrent(ListScreen::DeviceTemplates, 42);
    expect($this->statements)->toContain('SELECT realm_id FROM user_auth_realm WHERE user_id = ? AND realm_id = ? LOCK IN SHARE MODE');
    foreach ([[new Actor(43, 'other'), 42, false], [null, 42, true], [$actor, 43, false]] as [$current, $asked, $unauthenticated]) {
        $actor = $current;
        try {
            $access->assertCurrent(ListScreen::DeviceTemplates, $asked);
            $this->fail('A different or missing actor was admitted.');
        } catch (AdministrationListDenied $error) {
            expect($error->unauthenticated)->toBe($unauthenticated);
        }
    }
    $actor = new Actor(42, 'operator');
    $this->database->delete('user_auth_realm', ['user_id' => 42, 'realm_id' => ListScreen::DeviceTemplates->realm()]);
    expect(fn() => $access->assertCurrent(ListScreen::DeviceTemplates, 42))->toThrow(function (AdministrationListDenied $error): void {
        expect($error->unauthenticated)->toBeFalse();
    }, message: 'A revoked realm was admitted.');
    $this->database->rollBack();
});

test('remembered device template filters round trip per user and stale values are ignored', function (): void {
    insert('user_auth', ['id' => 42, 'username' => 'operator', 'enabled' => 'on', 'locked' => '', 'must_change_password' => '']);
    insert('user_auth_realm', ['user_id' => 42, 'realm_id' => 8]);
    insert('user_auth_realm', ['user_id' => 42, 'realm_id' => ListScreen::DeviceTemplates->realm()]);
    $actor = new Actor(42, 'operator');
    $console = $this->createStub(ConsoleAccess::class);
    $console->method('consoleActor')->willReturnCallback(function () use (&$actor): ?Actor {
        return $actor;
    });
    $configuration = $this->createStub(LegacyConfiguration::class);
    $configuration->method('values')->willReturn(['collector_id' => 1]);
    $preferences = new DbalListPreferences($console, new DbalAdministrationListAccess($console, $this->database), new DbalJsonFilterPreferences($this->database, $configuration), $configuration);
    $screen = ListScreen::DeviceTemplates;
    expect($preferences->load($screen))->toBeNull();
    $filters = ['filter' => 'Edge', 'rows' => '50', 'page' => '2', 'sort_column' => 'hosts', 'sort_direction' => 'DESC', 'class' => 'router', 'graph_template' => '3', 'has_hosts' => 'true'];
    $preferences->save($screen, $filters);
    expect($preferences->load($screen))->toBe($filters);
    // Another list and another user keep their own row.
    expect((int) $this->database->fetchOne('SELECT COUNT(*) FROM settings_user WHERE user_id = 42 AND name = ?', ['list_filters_device_templates']))->toBe(1);
    $actor = new Actor(7, 'someone');
    expect($preferences->load($screen))->toBeNull();
    $actor = new Actor(42, 'operator');
    // An empty set forgets the filters.
    $preferences->save($screen, []);
    expect($preferences->load($screen))->toBe([]);
    // A stored value the list would now refuse, or a key it never had, is ignored instead of breaking the page.
    foreach ([['rows' => '0'], ['class' => 'Router'], ['graph_template' => '03'], ['has_hosts' => 'yes'], ['unknown' => 'x'], ['page' => 3]] as $stored) {
        $this->database->executeStatement('REPLACE INTO settings_user (user_id, name, value) VALUES (42, ?, ?)', ['list_filters_device_templates', json_encode($stored)]);
        expect($preferences->load($screen))->toBeNull(json_encode($stored));
    }
    // A write the list would refuse, or from a user whose access was revoked, stores nothing.
    $this->database->executeStatement('DELETE FROM settings_user');
    expect(fn() => $preferences->save($screen, ['class' => 'Router']))->toThrow(\InvalidArgumentException::class, message: 'A key or value outside the list was stored.');
    expect(fn() => $preferences->save($screen, ['nope' => 'x']))->toThrow(\InvalidArgumentException::class, message: 'A key outside the list was stored.');
    $this->database->delete('user_auth_realm', ['user_id' => 42, 'realm_id' => ListScreen::DeviceTemplates->realm()]);
    expect(fn() => $preferences->save($screen, $filters))->toThrow(AdministrationListDenied::class, message: 'A revoked user wrote a preference.');
    $actor = null;
    try {
        $preferences->load($screen);
        $this->fail('An anonymous read was admitted.');
    } catch (AdministrationListDenied $error) {
        expect($error->unauthenticated)->toBeTrue();
    }
    expect(fn() => $preferences->save($screen, $filters))->toThrow(function (AdministrationListDenied $error): void {
        expect($error->unauthenticated)->toBeTrue();
    }, message: 'An anonymous write was admitted.');
    expect((int) $this->database->fetchOne('SELECT COUNT(*) FROM settings_user'))->toBe(0);
    // A remote collector never writes the primary's settings.
    $remote = $this->createStub(LegacyConfiguration::class);
    $remote->method('values')->willReturn(['collector_id' => 2]);
    $actor = new Actor(42, 'operator');
    (new DbalListPreferences($console, new DbalAdministrationListAccess($console, $this->database), new DbalJsonFilterPreferences($this->database, $remote), $remote))->save($screen, $filters);
    expect((int) $this->database->fetchOne('SELECT COUNT(*) FROM settings_user'))->toBe(0);
});

function assertDenied(DbalAdministrationListAccess $access, ListScreen $screen): void
{
    expect(fn() => $access->authorize($screen))->toThrow(function (AdministrationListDenied $error): void {
        expect($error->unauthenticated)->toBeFalse();
    }, message: 'An ungranted list was admitted: ' . $screen->value);
}

function catalog(ListScreen $screen): AdministrationCatalog
{
    foreach ([new DbalIdentityAccessAdministrationCatalog(test()->database), new DbalGraphingAdministrationCatalog(test()->database), new DbalDataInputAdministrationCatalog(test()->database), new DbalAutomationAdministrationCatalog(test()->database), new DbalPlatformAdministrationCatalog(test()->database)] as $catalog) {
        if ($catalog->supports($screen)) {
            return $catalog;
        }
    }
    throw new \LogicException('Missing catalog.');
}

function read(ListScreen $screen): array
{
    return catalog($screen)->read($screen, ListFilters::fromQuery($screen, []));
}

test('user filters use the old pages rules', function (): void {
    $screen = ListScreen::Users;
    $catalog = catalog($screen);
    expect($catalog)->toBeInstanceOf(AdministrationFilterChoices::class);
    // Realm, days since the last login or null for none.
    foreach ([1 => [0, 1], 2 => [2, 20], 3 => [3, 45], 4 => [1001, 100], 5 => [1002, 200], 6 => [0, null]] as $id => [$realm, $days]) {
        insert('user_auth', ['id' => $id, 'username' => 'user' . $id, 'realm' => $realm]);
        if ($days !== null) {
            $this->database->executeStatement("INSERT INTO user_log (username, user_id, time, result, ip) VALUES (?, ?, DATE_SUB(NOW(), INTERVAL $days DAY), 1, ''), (?, ?, DATE_SUB(NOW(), INTERVAL 300 DAY), 1, '')", ['user' . $id, $id, 'user' . $id, $id]);
        }
    }
    foreach ([[7, 'Alpha', 'Second'], [8, 'Beta', 'First'], [9, 'Gamma', '']] as [$id, $name, $description]) {
        insert('user_auth_group', ['id' => $id, 'name' => $name, 'description' => $description]);
    }
    foreach ([[7, 1], [7, 4], [8, 1]] as [$group, $user]) {
        insert('user_auth_group_members', ['group_id' => $group, 'user_id' => $user]);
    }
    $shown = static fn(array $query): array => array_map('intval', array_column($catalog->read($screen, ListFilters::fromQuery($screen, $query + ['sort_column' => 'id'])), 'id'));
    foreach (['-1' => [1, 2, 3, 4, 5, 6], '0' => [1, 6], '2' => [2], '3' => [3], '4' => [4, 5]] as $realm => $ids) {
        expect($shown(['realm' => (string) $realm]))->toBe($ids, 'realm ' . $realm);
    }
    foreach (['-1' => [1, 2, 3, 4, 5, 6], '7' => [1, 4], '8' => [1], '99' => []] as $group => $ids) {
        expect($shown(['group' => (string) $group]))->toBe($ids, 'group ' . $group);
    }
    foreach ([[1, 2, 3, 4, 5, 6], [1], [1, 2], [3, 4, 5], [4, 5], [5], [6]] as $login => $ids) {
        expect($shown(['login' => (string) $login]))->toBe($ids, 'login ' . $login);
    }
    // A new name does not make an active account look unused.
    $this->database->update('user_auth', ['username' => 'renamed'], ['id' => 2]);
    expect([$shown(['login' => '2']), $shown(['login' => '6'])])->toBe([[1, 2], [6]]);
    // Every filter narrows the others and the search, whose own alternatives stay together.
    expect($shown(['filter' => 'user', 'group' => '7', 'realm' => '4', 'login' => '4']))->toBe([4])
        ->and($shown(['filter' => 'user1', 'realm' => '4']))->toBe([])
        ->and($catalog->choices($screen, ListFilters::fromQuery($screen, [])))->toBe(['group' => [8 => 'First', 9 => 'Gamma', 7 => 'Second']])
        ->and($catalog->choices(ListScreen::UserGroups, ListFilters::fromQuery(ListScreen::UserGroups, [])))->toBe([]);
});

test('device template filters use the old pages rules', function (): void {
    $screen = ListScreen::DeviceTemplates;
    $catalog = catalog($screen);
    expect($catalog)->toBeInstanceOf(AdministrationFilterChoices::class);
    // Router with a device and a direct graph template, switch with a data query that reaches another one, an unused firewall, and a template without class.
    foreach ([[1, 'Router edge', 'router'], [2, 'Switch core', 'switch'], [3, 'Firewall', 'firewall'], [4, 'Classless', '']] as [$id, $name, $class]) {
        insert('host_template', ['id' => $id, 'name' => $name, 'class' => $class]);
    }
    insert('host', ['id' => 1, 'host_template_id' => 1]);
    insert('host', ['id' => 2, 'host_template_id' => 1]);
    insert('host', ['id' => 3, 'host_template_id' => 2]);
    insert('graph_templates', ['id' => 10, 'name' => 'Traffic']);
    insert('graph_templates', ['id' => 11, 'name' => 'CPU']);
    insert('graph_templates', ['id' => 12, 'name' => 'Unlinked']);
    insert('host_template_graph', ['host_template_id' => 1, 'graph_template_id' => 10]);
    insert('snmp_query', ['id' => 20, 'name' => 'Interfaces', 'data_input_id' => 0]);
    insert('snmp_query_graph', ['id' => 20, 'snmp_query_id' => 20, 'graph_template_id' => 11]);
    insert('host_template_snmp_query', ['host_template_id' => 2, 'snmp_query_id' => 20]);
    $names = fn(array $query): array => array_column($catalog->read($screen, ListFilters::fromQuery($screen, $query + ['sort_column' => 'id'])), 'name');

    expect($names([]))->toBe(['Router edge', 'Switch core', 'Firewall', 'Classless'])
        ->and($names(['class' => 'router']))->toBe(['Router edge'])
        ->and($names(['class' => 'unassigned']))->toBe([])
        ->and($names(['graph_template' => '10']))->toBe(['Router edge'])
        ->and($names(['graph_template' => '11']))->toBe(['Switch core'])
        ->and($names(['graph_template' => '12']))->toBe([])
        ->and($names(['has_hosts' => 'true']))->toBe(['Router edge', 'Switch core'])
        ->and($names(['has_hosts' => 'true', 'class' => 'router', 'graph_template' => '10']))->toBe(['Router edge']);
    expect($names(['has_hosts' => 'true', 'class' => 'switch', 'graph_template' => '10']))->toBe([]);
    // The name search still applies, and a quoted value cannot widen any filter.
    expect($names(['filter' => 'core', 'has_hosts' => 'true']))->toBe(['Switch core'])
        ->and($names(['filter' => "' OR 1=1 --", 'class' => 'router']))->toBe([]);
    // The usage switch keeps the hosts column and paging working together.
    $page = $catalog->read($screen, ListFilters::fromQuery($screen, ['rows' => '1', 'page' => '2', 'sort_column' => 'id', 'has_hosts' => 'true']));
    expect(array_column($page, 'name'))->toBe(['Switch core'])
        ->and(array_map('strval', array_column($page, 'hosts')))->toBe(['1']);

    // Choices: every graph template a device template reaches, narrowed to the class, by name.
    $all = $catalog->choices($screen, ListFilters::fromQuery($screen, []));
    expect($all)->toBe(['graph_template' => ['11' => 'CPU', '10' => 'Traffic']])
        ->and($catalog->choices($screen, ListFilters::fromQuery($screen, ['class' => 'router'])))->toBe(['graph_template' => ['10' => 'Traffic']])
        ->and($catalog->choices($screen, ListFilters::fromQuery($screen, ['class' => 'firewall'])))->toBe(['graph_template' => []]);
    // The other screens need no read for choices.
    $before = count($this->statements);
    expect($catalog->choices(ListScreen::GraphTemplates, ListFilters::fromQuery(ListScreen::GraphTemplates, [])))->toBe([])
        ->and($this->statements)->toHaveCount($before);
});

test('aggregate template has graphs hides templates no aggregate graph uses', function (): void {
    $screen = ListScreen::AggregateTemplates;
    $catalog = catalog($screen);
    insert('graph_templates', ['id' => 7, 'name' => 'Traffic']);
    foreach ([[1, 'Busy'], [2, 'Idle'], [3, 'Traffic roll-up']] as [$id, $name]) {
        insert('aggregate_graph_templates', ['id' => $id, 'name' => $name, 'graph_template_id' => 7]);
    }
    insert('aggregate_graphs', ['id' => 1, 'aggregate_template_id' => 1]);
    insert('aggregate_graphs', ['id' => 2, 'aggregate_template_id' => 1]);
    insert('aggregate_graphs', ['id' => 3, 'aggregate_template_id' => 3]);
    $names = fn(array $query): array => array_column($catalog->read($screen, ListFilters::fromQuery($screen, $query + ['sort_column' => 'id'])), 'name');

    expect($names([]))->toBe(['Busy', 'Idle', 'Traffic roll-up'])
        ->and($names(['has_graphs' => 'false']))->toBe(['Busy', 'Idle', 'Traffic roll-up'])
        ->and($names(['has_graphs' => 'true']))->toBe(['Busy', 'Traffic roll-up']);
    // The name search still applies, to the template and to its graph template, and a quoted value cannot widen the switch.
    expect($names(['has_graphs' => 'true', 'filter' => 'roll']))->toBe(['Traffic roll-up'])
        ->and($names(['has_graphs' => 'true', 'filter' => 'Traffic']))->toBe(['Busy', 'Traffic roll-up'])
        ->and($names(['has_graphs' => 'true', 'filter' => "' OR 1=1 --"]))->toBe([]);
    $page = $catalog->read($screen, ListFilters::fromQuery($screen, ['rows' => '1', 'page' => '2', 'sort_column' => 'id', 'has_graphs' => 'true']));
    expect(array_column($page, 'name'))->toBe(['Traffic roll-up'])
        ->and(array_map('strval', array_column($page, 'graphs')))->toBe(['1']);
});

test('graph template has graphs hides templates no graph uses', function (): void {
    $screen = ListScreen::GraphTemplates;
    $catalog = catalog($screen);
    foreach ([[1, 'Busy'], [2, 'Idle'], [3, 'Traffic roll-up']] as [$id, $name]) {
        insert('graph_templates', ['id' => $id, 'name' => $name]);
        insert('graph_templates_graph', ['id' => $id, 'graph_template_id' => $id, 'local_graph_id' => 0, 'height' => 100, 'width' => 200]);
    }
    foreach ([[1, 1], [2, 1], [3, 3]] as [$id, $template]) {
        insert('graph_local', ['id' => $id, 'graph_template_id' => $template]);
    }
    $names = fn(array $query): array => array_column($catalog->read($screen, ListFilters::fromQuery($screen, $query + ['sort_column' => 'id'])), 'name');

    expect($names([]))->toBe(['Busy', 'Idle', 'Traffic roll-up'])
        ->and($names(['has_graphs' => 'false']))->toBe(['Busy', 'Idle', 'Traffic roll-up'])
        ->and($names(['has_graphs' => 'true']))->toBe(['Busy', 'Traffic roll-up']);
    // The name search still applies, and a quoted value cannot widen the switch.
    expect($names(['has_graphs' => 'true', 'filter' => 'roll']))->toBe(['Traffic roll-up'])
        ->and($names(['has_graphs' => 'true', 'filter' => "' OR 1=1 --"]))->toBe([]);
    $page = $catalog->read($screen, ListFilters::fromQuery($screen, ['rows' => '1', 'page' => '2', 'sort_column' => 'id', 'has_graphs' => 'true']));
    expect(array_column($page, 'name'))->toBe(['Traffic roll-up'])
        ->and(array_map('strval', array_column($page, 'graphs')))->toBe(['1']);
});

test('page size reads the rows and usage settings like the old lists', function (): void {
    $size = new DbalListPageSize($this->database);
    expect([$size->defaultRows(), $size->defaultHasItems()])->toBe([25, false]);
    insert('settings', ['name' => 'num_rows_table', 'value' => '40']);
    insert('settings', ['name' => 'default_has', 'value' => 'on']);
    expect([$size->defaultRows(), $size->defaultHasItems()])->toBe([40, true]);
    $this->database->update('settings', ['value' => ''], ['name' => 'default_has']);
    $this->database->update('settings', ['value' => '5001'], ['name' => 'num_rows_table']);
    expect([$size->defaultRows(), $size->defaultHasItems()])->toBe([25, false]);
});

test('resize defaults read the new graph template settings and fall back to the shipped ones', function (): void {
    $defaults = new DbalGraphTemplateResizeDefaults($this->database);
    expect($defaults->read())->toBe(['width' => '700', 'height' => '200', 'image_format' => '3']);
    foreach (['default_graph_width' => '900', 'default_graph_height' => '', 'default_image_format' => '1', 'num_rows_table' => '40'] as $name => $value) {
        insert('settings', ['name' => $name, 'value' => $value]);
    }
    // A stored value wins, an empty one is the shipped default, and an unrelated setting is not read.
    expect($defaults->read())->toBe(['width' => '900', 'height' => '200', 'image_format' => '1']);
});

/** Fill required columns from actual metadata, never from an invented schema. */
function insert(string $table, array $values): void
{
    foreach (test()->database->fetchAllAssociative('SHOW COLUMNS FROM `' . $table . '`') as $column) {
        if (!array_key_exists($column['Field'], $values) && $column['Null'] === 'NO' && $column['Default'] === null && !str_contains($column['Extra'], 'auto_increment')) {
            $values[$column['Field']] = preg_match('/int|float|double|decimal/', $column['Type']) ? 0 : '';
        }
    }
    test()->database->insert($table, $values);
}

function seed(): void
{
    insert('host_template', ['id' => 7, 'name' => 'Device template', 'class' => 'router']);
    insert('host', ['id' => 7, 'host_template_id' => 7]);
    insert('graph_templates', ['id' => 7, 'name' => 'Graph template']);
    insert('graph_templates_graph', ['id' => 7, 'graph_template_id' => 7, 'local_graph_id' => 0, 'height' => 100, 'width' => 200]);
    insert('data_input', ['id' => 7, 'name' => 'Template input']);
    insert('data_source_profiles', ['id' => 7, 'name' => 'Template profile']);
    insert('data_template', ['id' => 7, 'name' => 'Data template']);
    insert('data_template_data', ['id' => 7, 'data_template_id' => 7, 'local_data_id' => 0, 'data_input_id' => 7, 'data_source_profile_id' => 7, 'active' => 'on']);
    foreach ([8, 9] as $id) {
        insert('data_template_data', ['id' => $id, 'data_template_id' => 7, 'local_data_id' => $id, 'active' => '', 'data_input_id' => 0]);
    }
    insert('aggregate_graph_templates', ['id' => 7, 'name' => 'Aggregate template', 'graph_template_id' => 7]);
    insert('aggregate_graphs', ['id' => 7, 'aggregate_template_id' => 7]);
    insert('snmp_query', ['id' => 7, 'name' => 'Data query', 'data_input_id' => 7]);
    foreach ([7, 8, 9] as $id) {
        insert('graph_local', ['id' => $id, 'snmp_query_id' => 7, 'graph_template_id' => 7]);
        insert('snmp_query_graph', ['id' => $id, 'snmp_query_id' => 7, 'graph_template_id' => $id === 9 ? 8 : 7]);
        insert('automation_snmp_items', ['id' => $id, 'snmp_id' => 7, 'snmp_version' => $id - 6]);
    }
    insert('automation_snmp', ['id' => 7, 'name' => 'SNMP options']);
    foreach ([7, 8] as $id) {
        insert('automation_networks', ['id' => $id, 'name' => 'Network ' . $id, 'snmp_id' => 7, 'enabled' => 'on', 'up_hosts' => 99]);
    }
    foreach ([0, 1, 2] as $status) {
        insert('automation_ips', ['ip_address' => '192.0.2.' . ($status + 1), 'network_id' => 7, 'status' => $status]);
    }
    insert('automation_processes', ['pid' => 1, 'network_id' => 7, 'status' => 'running', 'up_hosts' => 4, 'snmp_hosts' => 2]);
    insert('automation_processes', ['pid' => 2, 'network_id' => 7, 'status' => 'done', 'up_hosts' => 1, 'snmp_hosts' => 1]);
    insert('automation_graph_rules', ['id' => 7, 'name' => 'Graph rule', 'snmp_query_id' => 7, 'graph_type_id' => 7]);
    insert('automation_tree_rules', ['id' => 7, 'name' => 'Tree rule', 'tree_id' => 7, 'tree_item_id' => 7]);
    insert('graph_tree', ['id' => 7, 'name' => 'Tree']);
    insert('graph_tree_items', ['id' => 7, 'graph_tree_id' => 7, 'title' => 'Subtree']);
    insert('snmpagent_managers', ['id' => 7, 'description' => 'Receiver', 'hostname' => 'receiver.invalid']);
    foreach ([7, 8] as $id) {
        insert('snmpagent_managers_notifications', ['manager_id' => 7, 'notification' => 'notification' . $id, 'mib' => 'test']);
    }
    foreach ([7, 8, 9] as $id) {
        insert('snmpagent_notifications_log', ['id' => $id, 'manager_id' => 7]);
    }
    insert('user_auth', ['id' => 7, 'username' => 'operator-seven', 'full_name' => 'Current User', 'enabled' => 'on', 'realm' => 0]);
    insert('user_auth', ['id' => 8, 'username' => 'different', 'full_name' => 'Peer', 'enabled' => 'on', 'realm' => 1007]);
    insert('user_auth_group', ['id' => 7, 'name' => 'Group seven', 'description' => 'Test group']);
    insert('user_auth_group_members', ['group_id' => 7, 'user_id' => 7]);
    insert('user_auth_group_members', ['group_id' => 7, 'user_id' => 8]);
    insert('user_domains', ['domain_id' => 7, 'domain_name' => 'Domain seven', 'type' => 1, 'defdomain' => 1, 'user_id' => 7]);
    insert('user_domains_ldap', ['domain_id' => 7, 'cn_full_name' => 'displayName', 'cn_email' => 'mail', 'specific_password' => 'not-public-fixture']);
    foreach ([['operator-seven', 7, '2026-01-01 12:00:00'], ['old-name', 7, '2026-02-01 12:00:00'], ['operator-seven', 8, '2026-03-01 12:00:00']] as [$username, $id, $time]) {
        insert('user_log', ['username' => $username, 'user_id' => $id, 'time' => $time, 'result' => 1, 'ip' => '192.0.2.7']);
    }
    test()->database->update('graph_tree', ['user_id' => 7, 'modified_by' => 7], ['id' => 7]);
    insert('graph_tree', ['id' => 8, 'name' => 'Empty tree']);
    insert('graph_tree_items', ['id' => 8, 'graph_tree_id' => 7, 'site_id' => 3]);
    insert('graph_tree_items', ['id' => 9, 'graph_tree_id' => 7, 'host_id' => 7]);
    insert('graph_tree_items', ['id' => 10, 'graph_tree_id' => 7, 'local_graph_id' => 7]);
    insert('graph_tree_items', ['id' => 11, 'graph_tree_id' => 7, 'title' => 'Other branch']);
    insert('poller', ['id' => 7, 'name' => 'Collector seven', 'hostname' => 'collector.invalid', 'status' => 1, 'last_status' => date('Y-m-d H:i:s'), 'dbpass' => 'not-public-fixture']);
    insert('poller', ['id' => 8, 'name' => 'Disabled collector', 'disabled' => 'on', 'status' => 1, 'last_status' => '2000-01-01 00:00:00']);
    test()->database->update('host', ['poller_id' => 7], ['id' => 7]);
    insert('automation_devices', ['id' => 7, 'hostname' => 'Found router', 'ip' => '192.0.2.7', 'sysName' => 'router:seven', 'sysUptime' => 123400, 'snmp_password' => 'not-public-fixture']);
    insert('data_source_purge_temp', ['id' => 7, 'name' => 'orphan.rrd', 'data_template_id' => 7, 'size' => 2048]);
    insert('data_source_purge_temp', ['id' => 8, 'name' => 'in-use.rrd', 'in_cacti' => 1]);
    foreach (['1.3.6.1', '1.3.6.2'] as $oid) {
        insert('snmpagent_cache', ['oid' => $oid, 'name' => 'testNotification', 'mib' => $oid, 'value' => 'sample', 'description' => '<b>description</b>']);
    }
    test()->database->executeStatement("UPDATE snmpagent_notifications_log SET notification = 'testNotification', mib = '1.3.6.1', time = 1700000000");
    insert('snmpagent_notifications_log', ['id' => 10, 'manager_id' => 99, 'notification' => 'orphan', 'mib' => 'orphan', 'time' => 1700000001]);
}
