<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\AccountIdColumnWidthUpgrade;

use PDO;
use RuntimeException;

use function Kadupul\Tests\inIsolatedProcess;
use function Kadupul\Tests\isolated;

// #927: user_log.user_id, user_auth_row_cache.user_id,
// settings_user_group.group_id and user_auth_group_perms.group_id must hold every id of the table they refer to,
// in a new install and after the 1.2.38 upgrade. The database tests need
// KADUPUL_TEST_MYSQL_DSN.

/** @var array<string, string> the column of each table, as 1.2.37 created it */
const OLD = [
    'user_log' => "CREATE TABLE user_log (
  `username` varchar(50) NOT NULL default '0',
  `user_id` mediumint(8) NOT NULL default '0',
  `time` timestamp NOT NULL default '0000-00-00 00:00:00',
  `result` tinyint(3) unsigned NOT NULL default '0',
  `ip` varchar(40) NOT NULL default '',
  PRIMARY KEY (`username`,`user_id`,`time`),
  KEY user_id (`user_id`)
) ENGINE=InnoDB ROW_FORMAT=Dynamic",
    'user_auth_row_cache' => "CREATE TABLE user_auth_row_cache (
  `user_id` mediumint(8) NOT NULL default '0',
  `class` varchar(20) NOT NULL default '',
  `hash` varchar(32) NOT NULL default '0',
  `total_rows` int(10) unsigned NOT NULL default '0',
  `time` timestamp NOT NULL default CURRENT_TIMESTAMP,
  PRIMARY KEY (`user_id`,`class`,`hash`),
  KEY `class_time` (`class`,`time`)
) ENGINE=InnoDB ROW_FORMAT=Dynamic",
    'settings_user_group' => "CREATE TABLE settings_user_group (
  group_id smallint(8) unsigned NOT NULL DEFAULT '0',
  name varchar(50) NOT NULL DEFAULT '',
  value varchar(2048) NOT NULL DEFAULT '',
  PRIMARY KEY (group_id, name)
) ENGINE=InnoDB ROW_FORMAT=Dynamic COMMENT='Stores the Default User Group Graph Settings'",
    'user_auth_group_perms' => "CREATE TABLE `user_auth_group_perms` (
  `group_id` mediumint(8) unsigned NOT NULL DEFAULT '0',
  `item_id` mediumint(8) unsigned NOT NULL DEFAULT '0',
  `type` tinyint(3) unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`group_id`,`item_id`,`type`),
  KEY `group_id` (`group_id`,`type`)
) ENGINE=InnoDB ROW_FORMAT=Dynamic COMMENT='Table that Contains User Group Permissions'",
];
const COLUMNS = ['user_log' => 'user_id', 'user_auth_row_cache' => 'user_id', 'settings_user_group' => 'group_id', 'user_auth_group_perms' => 'group_id'];
/** Tables upgrade_to_1_2_38() creates for Boost, removed after each run. */
const BOOST = ['poller_output_boost_processes', 'kadupul_messenger_messages'];

beforeEach(function (): void {
    if (!inIsolatedProcess()) {
        return;
    }
    $this->db = null;
    $root = dirname(__DIR__, 2);
    require_once $root . '/include/global_constants.php';
    require_once __DIR__ . '/Fixtures/forward_schema_repair_bridge.php';
    require_once $root . '/install/upgrades/1_2_38.php';
    $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
    if ($dsn === false || $dsn === '') {
        return;
    }
    $this->db = new PDO($dsn, getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root', getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT]);
    // The upgrade session relaxes sql_mode, so a value the column cannot hold is clamped.
    $this->db->exec("SET SESSION sql_mode = ''");
    $GLOBALS['forward_schema_pdo'] = $this->db;
    $GLOBALS['forward_schema_status'] = [];
    drop();
});

afterEach(function (): void {
    if (!inIsolatedProcess()) {
        return;
    }
    if ($this->db !== null) {
        drop();
    }
});

test('fresh install gives each column the type of its id', function (): void {
    isolated(function (): void {
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
        $user = integerType(column($sql, 'user_auth', 'id'));
        $group = integerType(column($sql, 'user_auth_group', 'id'));

        expect($user)->toBe('mediumint(8) unsigned')
            ->and($group)->toBe('int(10) unsigned')
            ->and(integerType(column($sql, 'user_log', 'user_id')))->toBe($user)
            ->and(integerType(column($sql, 'user_auth_row_cache', 'user_id')))->toBe($user)
            ->and(integerType(column($sql, 'settings_user_group', 'group_id')))->toBe($group)
            ->and(integerType(column($sql, 'user_auth_group_perms', 'group_id')))->toBe($group);

        $audit = (string) file_get_contents(dirname(__DIR__, 2) . '/docs/audit_schema.sql');
        expect($audit)->toContain("('user_log',2,'user_id','mediumint(8) unsigned','NO','PRI','0','',NULL);")
            ->toContain("('user_auth_row_cache',1,'user_id','mediumint(8) unsigned','NO','PRI','0','',NULL);")
            ->toContain("('settings_user_group',1,'group_id','int(10) unsigned','NO','PRI','0','',NULL);")
            ->toContain("('user_auth_group_perms',1,'group_id','int(10) unsigned','NO','PRI','0','',NULL);");
    });
});

test('upgrade widens the columns and keeps every row', function (): void {
    isolated(function (): void {
        $db = database();
        createOld();
        $before = rows();

        upgrade_to_1_2_38();

        expect($GLOBALS['forward_schema_status'])->not->toContain(DB_STATUS_ERROR)
            ->and(type('user_log'))->toMatch('/^mediumint(\(8\))? unsigned$/')
            ->and(type('user_auth_row_cache'))->toMatch('/^mediumint(\(8\))? unsigned$/')
            ->and(type('settings_user_group'))->toMatch('/^int(\(10\))? unsigned$/')
            ->and(type('user_auth_group_perms'))->toMatch('/^int(\(10\))? unsigned$/')
            ->and(rows())->toBe($before);
        foreach (array_keys(COLUMNS) as $table) {
            expect(create($table))->toInclude('PRIMARY KEY', $table);
        }

        // The widened columns hold ids the old ones clamped.
        expect($db->exec("INSERT INTO user_log (username, user_id, time, result, ip) VALUES ('bigger', 9000000, '2026-01-01 00:00:03', 1, '192.0.2.4')"))->not->toBeFalse()
            ->and(value("SELECT user_id FROM user_log WHERE username = 'bigger'"))->toBe('9000000')
            ->and($db->exec("INSERT INTO settings_user_group (group_id, name, value) VALUES (70000, 'selected_theme', 'classic')"))->not->toBeFalse()
            ->and(value('SELECT value FROM settings_user_group WHERE group_id = 70000'))->toBe('classic')
            ->and(value('SELECT value FROM settings_user_group WHERE group_id = 65535'))->toBe('dark')
            ->and($db->exec('INSERT INTO user_auth_group_perms (group_id, item_id, type) VALUES (16777216, 7, 1)'))->not->toBeFalse()
            ->and(value('SELECT group_id FROM user_auth_group_perms WHERE item_id = 7'))->toBe('16777216');

        $widened = array_map(create(...), array_keys(COLUMNS));
        $GLOBALS['forward_schema_status'] = [];
        upgrade_to_1_2_38();
        expect($GLOBALS['forward_schema_status'])->not->toContain(DB_STATUS_ERROR)
            ->and(array_map(create(...), array_keys(COLUMNS)))->toBe($widened);
    });
});

test('upgrade leaves tables created from cacti sql unchanged', function (): void {
    isolated(function (): void {
        $db = database();
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
        foreach (array_keys(COLUMNS) as $table) {
            expect(preg_match('/^CREATE TABLE `?' . $table . '`? \(.*?^\)[^;]*;/ms', $sql, $found))->toBe(1, $table)
                ->and($db->exec(rtrim($found[0], ';')))->not->toBeFalse($table);
        }
        $before = array_map(create(...), array_keys(COLUMNS));

        widen_columns_with_statements(function (): void {
            upgrade_widen_account_id_columns();
        }, $alters);

        expect($alters)->toBe([])
            ->and(array_map(create(...), array_keys(COLUMNS)))->toBe($before);
    });
});

test('negative id stops the upgrade and keeps the column', function (): void {
    isolated(function (): void {
        $db = database();
        createOld();
        expect($db->exec("INSERT INTO user_log (username, user_id, time, result, ip) VALUES ('odd', -5, '2026-01-01 00:00:04', 0, '192.0.2.5')"))->not->toBeFalse();

        expect(fn() => upgrade_widen_account_id_columns())->toThrow(function (RuntimeException $error): void {
            expect($error->getMessage())->toContain('user_log.user_id holds negative ids');
        }, message: 'A negative id must stop the upgrade.');

        expect(type('user_log'))->toMatch('/^mediumint(\(8\))?$/')
            ->and(value("SELECT user_id FROM user_log WHERE username = 'odd'"))->toBe('-5');
    });
});

function createOld(): void
{
    $db = database();
    foreach (OLD as $table => $ddl) {
        expect($db->exec($ddl))->not->toBeFalse($table);
    }
    expect($db->exec("INSERT INTO user_log (username, user_id, time, result, ip) VALUES ('admin', 1, '2026-01-01 00:00:00', 1, '192.0.2.1'), ('unknown', 0, '2026-01-01 00:00:01', 0, '192.0.2.2'), ('big', 8388607, '2026-01-01 00:00:02', 1, '192.0.2.3')"))->not->toBeFalse()
        ->and($db->exec("INSERT INTO user_auth_row_cache (user_id, class, hash, total_rows) VALUES (1, 'graphs', 'a', 10), (8388607, 'graphs', 'b', 20)"))->not->toBeFalse()
        ->and($db->exec("INSERT INTO settings_user_group (group_id, name, value) VALUES (1, 'selected_theme', 'modern'), (65535, 'selected_theme', 'dark')"))->not->toBeFalse()
        ->and($db->exec('INSERT INTO user_auth_group_perms (group_id, item_id, type) VALUES (1, 4, 1), (16777215, 5, 2)'))->not->toBeFalse();
}

/** @return list<list<array<string, mixed>>> */
function rows(): array
{
    return [
        database()->query('SELECT username, user_id, result FROM user_log ORDER BY username')->fetchAll(PDO::FETCH_ASSOC),
        database()->query('SELECT user_id, class, hash, total_rows FROM user_auth_row_cache ORDER BY user_id, hash')->fetchAll(PDO::FETCH_ASSOC),
        database()->query('SELECT group_id, name, value FROM settings_user_group ORDER BY group_id')->fetchAll(PDO::FETCH_ASSOC),
        database()->query('SELECT group_id, item_id, type FROM user_auth_group_perms ORDER BY group_id, item_id')->fetchAll(PDO::FETCH_ASSOC),
    ];
}

function type(string $table): string
{
    $statement = database()->prepare('SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
    $statement->execute([$table, COLUMNS[$table]]);

    return strtolower((string) $statement->fetchColumn());
}

function create(string $table): string
{
    return (string) database()->query('SHOW CREATE TABLE `' . $table . '`')->fetch(PDO::FETCH_NUM)[1];
}

function value(string $sql): string
{
    return (string) database()->query($sql)->fetchColumn();
}

function database(): PDO
{
    if (test()->db === null) {
        test()->markTestSkipped('Set KADUPUL_TEST_MYSQL_DSN to a task-owned database; the 1.2.38 upgrade was not run.');
    }

    return test()->db;
}

function drop(): void
{
    foreach ([...array_keys(COLUMNS), ...BOOST] as $table) {
        test()->db?->exec('DROP TABLE IF EXISTS `' . $table . '`');
    }
}

function column(string $sql, string $table, string $column): string
{
    expect(preg_match('/^CREATE TABLE `?' . $table . '`? \((.*?)^\)/ms', $sql, $body))->toBe(1, $table)
        ->and(preg_match('/^\s*`?' . $column . '`?\s+(.+?),?$/m', $body[1], $definition))->toBe(1, $table . '.' . $column);

    return $definition[1];
}

function integerType(string $definition): string
{
    preg_match('/^(tinyint|smallint|mediumint|int|bigint)\((\d+)\)( unsigned)?/i', $definition, $type);

    return strtolower($type[0] ?? '');
}

/** Run a block and collect the ALTER statements the install bridge executed. */
function widen_columns_with_statements(callable $block, ?array &$alters): void
{
    $before = count($GLOBALS['forward_schema_status']);
    $block();
    $alters = array_slice($GLOBALS['forward_schema_status'], $before);
}
