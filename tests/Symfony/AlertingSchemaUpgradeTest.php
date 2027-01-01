<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\AlertingSchemaUpgrade;

use PDO;
use RuntimeException;

use function Kadupul\Tests\inIsolatedProcess;
use function Kadupul\Tests\isolated;

// The 1.2.40 step: the native alerting tables (ADR 0011 decision 13). A fresh
// install and an upgrade must give the same tables, a rerun must change
// nothing, and a table the step cannot confirm must stop it before the
// installer records the version. The database tests need
// KADUPUL_TEST_MYSQL_DSN.

const TABLES = ['alert_baseline_sample', 'alert_incident', 'alert_notification', 'alert_rule', 'alert_rule_state'];

beforeEach(function (): void {
    if (!inIsolatedProcess()) {
        return;
    }
    $this->db = null;
    $root = dirname(__DIR__, 2);
    require_once $root . '/include/global_constants.php';
    require_once __DIR__ . '/Fixtures/forward_schema_repair_bridge.php';
    require_once $root . '/install/upgrades/1_2_40.php';
    require_once $root . '/install/upgrades/1_2_41.php';
    $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
    if ($dsn === false || $dsn === '') {
        return;
    }
    $this->db = new PDO($dsn, getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root', getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT]);
    // The upgrade session (lib/database.php) relaxes sql_mode as the installer does.
    $this->db->exec("SET SESSION sql_mode = 'NO_ENGINE_SUBSTITUTION'");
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

test('initial alerting step defines the original tables', function (): void {
    isolated(function (): void {
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
        $definitions = upgrade_alerting_tables();
        expect(array_values(array_intersect(TABLES, array_keys($definitions))))->toBe(TABLES)
            ->and($definitions)->toHaveCount(5);
        foreach ($definitions as $table => $create) {
            expect($create)->toStartWith('CREATE TABLE IF NOT EXISTS ' . $table . ' (')
                ->and(normalized($create))->toBe(normalized(freshInstall($sql, $table)), $table);
        }
    });
});

test('the step adds only tables and is reachable above the deployed release', function (): void {
    isolated(function (): void {
        $root = dirname(__DIR__, 2);
        expect(trim((string) file_get_contents($root . '/include/cacti_version')))->toBe('1.2.46')
            ->and((string) file_get_contents($root . '/include/global_arrays.php'))->toMatch("/^\\s*'1\\.2\\.39'\\s*=>\\s*'0103',\\n\\s*'1\\.2\\.40'\\s*=>\\s*'0103',\\n\\s*'1\\.2\\.41'\\s*=>\\s*'0103',\\n\\s*'1\\.2\\.42'\\s*=>\\s*'0103',\\n\\s*'1\\.2\\.43'\\s*=>\\s*'0103',\\n\\s*'1\\.2\\.44'\\s*=>\\s*'0103',\\n\\s*'1\\.2\\.45'\\s*=>\\s*'0103',\\n\\s*'1\\.2\\.46'\\s*=>\\s*'0103',\\n\\);/m");
        // Off by default (decision 10): the step writes no setting, rule or
        // row; its only write is the realm grant of decision 12.
        $source = (string) file_get_contents($root . '/install/upgrades/1_2_40.php');
        $writes = preg_replace("/'INSERT IGNORE INTO user_auth_realm \\(realm_id, user_id\\) VALUES \\(\\?, 1\\)'/", '', $source, 1, $grants);
        expect($grants)->toBe(1)
            ->and((string) $writes)->not->toMatch('/\b(INSERT|UPDATE|REPLACE|DELETE)\b/i');
    });
});

test('a fresh install grants the alerting realms to the admin account', function (): void {
    isolated(function (): void {
        $root = dirname(__DIR__, 2);
        $sql = (string) file_get_contents($root . '/cacti.sql');
        foreach ([29, 30] as $realm) {
            expect($sql)->toContain('INSERT INTO user_auth_realm VALUES (' . $realm . ',1);');
        }
        $arrays = (string) file_get_contents($root . '/include/global_arrays.php');
        expect($arrays)->toContain("29   => __('Alert Rules'),")
            ->toContain("30   => __('Alert Incidents'),")
            ->toContain("'app.php/alerting/rules' => 29,")
            ->toContain("'app.php/alerting/incidents' => 30,");
    });
});

test('upgrade grants the alerting realms to the admin account once', function (): void {
    isolated(function (): void {
        $db = database();
        $created = realmTables();
        try {
            $db->exec('DELETE FROM user_auth_realm WHERE realm_id IN (29, 30)');
            upgrade_to_1_2_40();
            expect($GLOBALS['forward_schema_status'])->not->toContain(DB_STATUS_ERROR)
                ->and(scalar('SELECT GROUP_CONCAT(realm_id ORDER BY realm_id) FROM user_auth_realm WHERE user_id = 1 AND realm_id IN (29, 30)'))->toBe('29,30')
                ->and(scalar('SELECT COUNT(*) FROM user_auth_realm WHERE user_id <> 1 AND realm_id IN (29, 30)'))->toBe('0');

            // A rerun keeps the grants and adds none.
            upgrade_to_1_2_40();
            expect(scalar('SELECT COUNT(*) FROM user_auth_realm WHERE realm_id IN (29, 30)'))->toBe('2');

            // Without the admin account there is nobody to grant them to.
            $db->exec('DELETE FROM user_auth_realm WHERE realm_id IN (29, 30)');
            $db->exec('UPDATE user_auth SET id = 900 WHERE id = 1');
            upgrade_to_1_2_40();
            expect(scalar('SELECT COUNT(*) FROM user_auth_realm WHERE realm_id IN (29, 30)'))->toBe('0');
            $db->exec('UPDATE user_auth SET id = 1 WHERE id = 900');
        } finally {
            $db->exec('DELETE FROM user_auth_realm WHERE realm_id IN (29, 30)');
            foreach ($created as $table) {
                $db->exec('DROP TABLE IF EXISTS ' . $table);
            }
        }
    });
});

test('a failed realm grant stops the step and a retry completes it', function (): void {
    isolated(function (): void {
        $db = database();
        $created = realmTables();
        try {
            $db->exec('DELETE FROM user_auth_realm WHERE realm_id IN (29, 30)');
            // This session's shadow refuses the second grant, as a full or read-only table would.
            expect($db->exec('CREATE TEMPORARY TABLE user_auth_realm (realm_id mediumint(8) unsigned NOT NULL, user_id mediumint(8) unsigned NOT NULL, PRIMARY KEY (realm_id, user_id), CONSTRAINT refuse_incidents CHECK (realm_id <> 30))'))->not->toBeFalse();
            expect(fn() => upgrade_to_1_2_40())->toThrow(function (RuntimeException $e): void {
                expect($e->getMessage())->toBe('The alerting realms could not be granted to the admin account. Review user_auth_realm and rerun the upgrade.');
            }, message: 'The step completed without the realm grant.');
            // MariaDB fails the refused row, so a DB error is logged; MySQL only warns
            // under IGNORE. The exception is what stops the step on both engines.
            expect($db->exec('DROP TEMPORARY TABLE user_auth_realm'))->not->toBeFalse();

            $GLOBALS['forward_schema_status'] = [];
            upgrade_to_1_2_40();
            expect($GLOBALS['forward_schema_status'])->not->toContain(DB_STATUS_ERROR)
                ->and(scalar('SELECT GROUP_CONCAT(realm_id ORDER BY realm_id) FROM user_auth_realm WHERE user_id = 1 AND realm_id IN (29, 30)'))->toBe('29,30');
        } finally {
            $db->exec('DROP TEMPORARY TABLE IF EXISTS user_auth_realm');
            $db->exec('DELETE FROM user_auth_realm WHERE realm_id IN (29, 30)');
            foreach ($created as $table) {
                $db->exec('DROP TABLE IF EXISTS ' . $table);
            }
        }
    });
});

test('a refused grant statement stops the step and a retry completes it', function (): void {
    isolated(function (): void {
        $db = database();
        $created = realmTables();
        try {
            $db->exec('DELETE FROM user_auth_realm WHERE realm_id IN (29, 30)');
            // A shadow without user_id makes the grant statement itself fail, on every engine.
            expect($db->exec('CREATE TEMPORARY TABLE user_auth_realm (realm_id mediumint(8) unsigned NOT NULL, PRIMARY KEY (realm_id))'))->not->toBeFalse();
            expect(fn() => upgrade_to_1_2_40())->toThrow(function (RuntimeException $e): void {
                expect($e->getMessage())->toBe('The alerting realms could not be granted to the admin account. Review user_auth_realm and rerun the upgrade.');
            }, message: 'The step completed without the realm grant.');
            expect($GLOBALS['forward_schema_status'])->toContain(DB_STATUS_ERROR)
                ->and(scalar('SELECT COUNT(*) FROM user_auth_realm'))->toBe('0')
                ->and($db->exec('DROP TEMPORARY TABLE user_auth_realm'))->not->toBeFalse();

            $GLOBALS['forward_schema_status'] = [];
            upgrade_to_1_2_40();
            expect(scalar('SELECT GROUP_CONCAT(realm_id ORDER BY realm_id) FROM user_auth_realm WHERE user_id = 1 AND realm_id IN (29, 30)'))->toBe('29,30');
        } finally {
            $db->exec('DROP TEMPORARY TABLE IF EXISTS user_auth_realm');
            $db->exec('DELETE FROM user_auth_realm WHERE realm_id IN (29, 30)');
            foreach ($created as $table) {
                $db->exec('DROP TABLE IF EXISTS ' . $table);
            }
        }
    });
});

test('the signature refuses a definition line it cannot read', function (): void {
    isolated(function (): void {
        $create = "CREATE TABLE IF NOT EXISTS t (\n  id int(10) unsigned NOT NULL,\n  FULLTEXT KEY body (id)\n) ENGINE=InnoDB";
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unrecognised alerting table definition line: FULLTEXT KEY body (id)');
        upgrade_alerting_signature($create);
    });
});

test('initial upgrade matches fresh install before centered moments', function (): void {
    isolated(function (): void {
        $db = database();
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
        $fresh = [];
        foreach (TABLES as $table) {
            expect($db->exec(freshInstall($sql, $table)))->not->toBeFalse($table);
            $fresh[$table] = createStatement($table);
        }
        drop();

        upgrade_to_1_2_40();

        expect($GLOBALS['forward_schema_status'])->not->toContain(DB_STATUS_ERROR);
        foreach (TABLES as $table) {
            expect(createStatement($table))->toBe($fresh[$table], $table)
                ->and(scalar('SELECT COUNT(*) FROM ' . $table))->toBe('0', $table);
        }

        // A fresh install passes the step's own check unchanged, so a rerun keeps rows.
        expect($db->exec("INSERT INTO alert_rule (local_data_id, rrd_name, comparator, trigger_threshold, clear_threshold) VALUES (5, 'traffic_in', 'gt', 90, 80)"))->not->toBeFalse();
        $GLOBALS['forward_schema_status'] = [];
        upgrade_to_1_2_40();
        expect($GLOBALS['forward_schema_status'])->not->toContain(DB_STATUS_ERROR)
            ->and(createStatement('alert_rule'))->toBe($fresh['alert_rule'])
            ->and(scalar('SELECT COUNT(*) FROM alert_rule'))->toBe('1');
    });
});

test('one active incident per rule is enforced by the schema', function (): void {
    isolated(function (): void {
        $db = database();
        upgrade_to_1_2_40();

        expect($db->exec("INSERT INTO alert_incident (rule_id, status, active_rule_id, opened_at, local_data_id, rrd_name, rule_kind) VALUES (7, 'open', 7, 100, 101, 'traffic_in', 'threshold')"))->not->toBeFalse()
            ->and($db->exec("INSERT INTO alert_incident (rule_id, status, active_rule_id, opened_at, local_data_id, rrd_name, rule_kind) VALUES (7, 'open', 7, 200, 101, 'traffic_in', 'threshold')"))->toBeFalse('a second active incident for a rule');
        // Ended incidents leave active_rule_id NULL, and any number of them may coexist.
        expect($db->exec("INSERT INTO alert_incident (rule_id, status, opened_at, ended_at, local_data_id, rrd_name, rule_kind) VALUES (7, 'closed', 10, 20, 101, 'traffic_in', 'threshold'), (7, 'orphaned', 30, 40, 101, 'traffic_in', 'threshold')"))->not->toBeFalse()
            ->and(scalar('SELECT COUNT(*) FROM alert_incident WHERE rule_id = 7'))->toBe('3');
    });
});

test('fresh install indexes the dsstats cache by data source series and time', function (): void {
    isolated(function (): void {
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
        expect(preg_match('/^CREATE TABLE `data_source_stats_hourly_cache` \(.*?\) ENGINE=MEMORY;/ms', $sql, $found))->toBe(1)
            ->and($found[0])->toMatch('/KEY `local_data_id` USING BTREE \(`local_data_id`,`rrd_name`,`time`\)/')
            ->toContain('PRIMARY KEY (`local_data_id`,`time`,`rrd_name`)');
    });
});

test('upgrade adds the dsstats cache index once and keeps its rows', function (): void {
    isolated(function (): void {
        $db = database();
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
        expect(preg_match('/^CREATE TABLE `data_source_stats_hourly_cache` \(.*?\) ENGINE=MEMORY;/ms', $sql, $found))->toBe(1);
        $fresh = rtrim($found[0], ';');
        $db->exec('DROP TABLE IF EXISTS data_source_stats_hourly_cache');
        // The table as the previous release created it: no key on the data source alone.
        expect($db->exec(str_replace(",\n  KEY `local_data_id` USING BTREE (`local_data_id`,`rrd_name`,`time`)", '', $fresh)))->not->toBeFalse()
            ->and($db->exec("INSERT INTO data_source_stats_hourly_cache (local_data_id, rrd_name, time, value) VALUES (5, 'traffic_in', '2026-11-12 00:00:00', 1.5)"))->not->toBeFalse()
            ->and(scalar("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'data_source_stats_hourly_cache' AND INDEX_NAME = 'local_data_id'"))->toBe('0');

        try {
            upgrade_to_1_2_40();
            $columns = "SELECT GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'data_source_stats_hourly_cache' AND INDEX_NAME = 'local_data_id' AND INDEX_TYPE = 'BTREE'";
            expect(scalar($columns))->toBe('local_data_id,rrd_name,time')
                ->and(scalar('SELECT COUNT(*) FROM data_source_stats_hourly_cache'))->toBe('1');

            // A rerun finds the key and changes nothing.
            $GLOBALS['forward_schema_status'] = [];
            upgrade_to_1_2_40();
            expect($GLOBALS['forward_schema_status'])->not->toContain(DB_STATUS_ERROR)
                ->and(scalar($columns))->toBe('local_data_id,rrd_name,time')
                ->and(scalar('SELECT COUNT(*) FROM data_source_stats_hourly_cache'))->toBe('1');
        } finally {
            $db->exec('DROP TABLE IF EXISTS data_source_stats_hourly_cache');
        }
    });
});

test('a cache table the index cannot be added to stops the step', function (): void {
    isolated(function (): void {
        $db = database();
        $db->exec('DROP TABLE IF EXISTS data_source_stats_hourly_cache');
        // No time column, so the ALTER fails as it would on a full MEMORY table.
        expect($db->exec('CREATE TABLE data_source_stats_hourly_cache (local_data_id mediumint(8) unsigned NOT NULL, rrd_name varchar(19) NOT NULL, value double DEFAULT NULL, PRIMARY KEY (local_data_id, rrd_name)) ENGINE=MEMORY'))->not->toBeFalse();
        $before = createStatement('data_source_stats_hourly_cache');

        try {
            upgrade_to_1_2_40();
            $this->fail('The step completed without the dsstats cache index.');
        } catch (RuntimeException $e) {
            expect($e->getMessage())->toBe('The index local_data_id could not be added to data_source_stats_hourly_cache. Check max_heap_table_size and rerun the upgrade.')
                ->and($GLOBALS['forward_schema_status'])->toContain(DB_STATUS_ERROR)
                ->and(createStatement('data_source_stats_hourly_cache'))->toBe($before);
        } finally {
            $db->exec('DROP TABLE IF EXISTS data_source_stats_hourly_cache');
        }
    });
});

test('a retry after a partial attempt completes the step', function (): void {
    isolated(function (): void {
        $db = database();
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
        expect($db->exec(freshInstall($sql, 'alert_rule')))->not->toBeFalse();

        upgrade_to_1_2_40();

        expect($GLOBALS['forward_schema_status'])->not->toContain(DB_STATUS_ERROR);
        foreach (TABLES as $table) {
            expect(scalar("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" . $table . "'"))->toBe('InnoDB', $table);
        }
    });
});

test('a table of another shape stops the step without touching it', function (): void {
    isolated(function (): void {
        $db = database();
        // No unique key, so it could hold two active incidents for a rule.
        expect($db->exec('CREATE TABLE alert_incident (id int(10) unsigned NOT NULL auto_increment, rule_id int(10) unsigned NOT NULL, status varchar(16) NOT NULL, active_rule_id int(10) unsigned default NULL, opened_at int(10) unsigned NOT NULL, acknowledged_at int(10) unsigned default NULL, acknowledged_by mediumint(8) unsigned default NULL, ended_at int(10) unsigned default NULL, PRIMARY KEY (id), KEY rule_id (rule_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'))->not->toBeFalse()
            ->and($db->exec("INSERT INTO alert_incident (rule_id, status, active_rule_id, opened_at) VALUES (7, 'open', 7, 100)"))->not->toBeFalse();
        $before = createStatement('alert_incident');

        expect(fn() => upgrade_to_1_2_40())->toThrow(function (RuntimeException $e): void {
            expect($e->getMessage())->toContain('alert_incident is missing or differs');
        }, message: 'The step accepted a table it did not define.');
        expect(createStatement('alert_incident'))->toBe($before)
            ->and(scalar('SELECT COUNT(*) FROM alert_incident'))->toBe('1');
    });
});

test('a table that could not be created stops the step', function (): void {
    isolated(function (): void {
        $db = database();
        // A view holds the name, so CREATE TABLE IF NOT EXISTS creates nothing.
        expect($db->exec('CREATE VIEW alert_notification AS SELECT 1 AS id'))->not->toBeFalse();

        try {
            upgrade_to_1_2_40();
            $this->fail('The step accepted a missing table.');
        } catch (RuntimeException $e) {
            expect($e->getMessage())->toContain('alert_notification is missing or differs');
        } finally {
            $db->exec('DROP VIEW IF EXISTS alert_notification');
        }
    });
});

test('a signed or nullable column stops the step', function (): void {
    isolated(function (): void {
        $db = database();
        expect($db->exec('CREATE TABLE alert_rule_state (rule_id int(10) unsigned NOT NULL, incident_open tinyint(3) unsigned NOT NULL default 0, consecutive_breaches int(10) NOT NULL default 0, consecutive_oks int(10) unsigned NOT NULL default 0, is_unknown tinyint(3) unsigned NOT NULL default 0, last_observed_at int(10) unsigned default NULL, PRIMARY KEY (rule_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'))->not->toBeFalse();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('alert_rule_state is missing or differs');
        upgrade_to_1_2_40();
    });
});

/**
 * user_auth with the admin row and user_auth_realm, as cacti.sql creates
 * them, unless the database already has them.
 *
 * @return list<string> the tables this test created
 */
function realmTables(): array
{
    $db = database();
    $created = [];
    if (scalar("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_auth'") === '0') {
        expect($db->exec("CREATE TABLE user_auth (id mediumint(8) unsigned NOT NULL auto_increment, username varchar(50) NOT NULL default '0', PRIMARY KEY (id)) ENGINE=InnoDB"))->not->toBeFalse();
        $created[] = 'user_auth';
    }
    $db->exec("INSERT IGNORE INTO user_auth (id, username) VALUES (1, 'admin')");
    if (scalar("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_auth_realm'") === '0') {
        expect($db->exec("CREATE TABLE user_auth_realm (realm_id mediumint(8) unsigned NOT NULL default '0', user_id mediumint(8) unsigned NOT NULL default '0', PRIMARY KEY (realm_id, user_id), KEY user_id (user_id)) ENGINE=InnoDB"))->not->toBeFalse();
        $created[] = 'user_auth_realm';
    }

    return $created;
}

function database(): PDO
{
    if (test()->db === null) {
        test()->markTestSkipped('Set KADUPUL_TEST_MYSQL_DSN to a task-owned database; the 1.2.40 upgrade was not run.');
    }

    return test()->db;
}

test('centered moment upgrade keeps history and matches a fresh install', function (): void {
    isolated(function (): void {
        $db = database();
        upgrade_to_1_2_40();
        expect($db->exec("INSERT INTO alert_baseline_sample VALUES (1, 7, 'traffic_in', 2, 30, 500, 123)"))->not->toBeFalse();
        upgrade_to_1_2_41();
        $expected = createStatement('alert_baseline_sample');
        expect(scalar('SELECT last_observed_at FROM alert_baseline_sample'))->toBe('123')
            ->and(scalar('SELECT COUNT(*) FROM alert_baseline_sample WHERE sample_mean IS NULL AND sample_m2 IS NULL'))->toBe('1');
        upgrade_to_1_2_41();
        expect(createStatement('alert_baseline_sample'))->toBe($expected)
            ->and(scalar('SELECT COUNT(*) FROM alert_baseline_sample'))->toBe('1');
        $db->exec('DROP TABLE alert_baseline_sample');
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
        expect(preg_match('/^CREATE TABLE alert_baseline_sample \\(.*?^\\)[^;\\n]*;/ms', $sql, $found))->toBe(1)
            ->and($db->exec($found[0]))->not->toBeFalse()
            ->and(createStatement('alert_baseline_sample'))->toBe($expected);
    });
});

test('centered moment upgrade retries after a partial or incompatible column', function (): void {
    isolated(function (): void {
        $db = database();
        upgrade_to_1_2_40();
        expect($db->exec('ALTER TABLE alert_baseline_sample ADD COLUMN sample_mean double DEFAULT NULL, ADD COLUMN sample_m2 varchar(20) DEFAULT NULL'))->not->toBeFalse();
        expect(fn() => upgrade_to_1_2_41())->toThrow(function (RuntimeException $failure): void {
            expect($failure->getMessage())->toContain('differs from its required definition');
        }, message: 'An incompatible moment column was accepted.');
        expect($db->exec('ALTER TABLE alert_baseline_sample DROP COLUMN sample_m2'))->not->toBeFalse();
        upgrade_to_1_2_41();
        expect(scalar("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'alert_baseline_sample' AND COLUMN_NAME IN ('sample_mean', 'sample_m2') AND DATA_TYPE = 'double'"))->toBe('2');
    });
});

test('centered moment upgrade stops when a column cannot be added and a retry completes it', function (): void {
    isolated(function (): void {
        database();
        // The 1.2.40 step has not run, so there is no table to alter.
        expect(fn() => upgrade_to_1_2_41())->toThrow(function (RuntimeException $failure): void {
            expect($failure->getMessage())->toBe('The baseline moment column could not be added. Rerun the upgrade after correcting the database error.');
        }, message: 'The step completed without the moment columns.');
        expect($GLOBALS['forward_schema_status'])->toContain(DB_STATUS_ERROR);

        upgrade_to_1_2_40();
        upgrade_to_1_2_41();
        expect(scalar("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'alert_baseline_sample' AND COLUMN_NAME IN ('sample_mean', 'sample_m2') AND DATA_TYPE = 'double'"))->toBe('2');
    });
});

function createStatement(string $table): string
{
    $row = database()->query('SHOW CREATE TABLE `' . $table . '`')->fetch(PDO::FETCH_NUM);
    expect($row)->toBeArray($table);

    // AUTO_INCREMENT=n follows the rows, not the definition.
    return (string) preg_replace('/ AUTO_INCREMENT=\d+/', '', (string) $row[1]);
}

function scalar(string $sql): string
{
    return (string) database()->query($sql)->fetchColumn();
}

function drop(): void
{
    test()->db?->exec('DROP VIEW IF EXISTS alert_notification');
    foreach (TABLES as $table) {
        test()->db?->exec('DROP TABLE IF EXISTS ' . $table);
    }
}

function freshInstall(string $sql, string $table): string
{
    expect(preg_match('/^CREATE TABLE `?' . $table . '`? \(.*?^\)[^;\n]*;/ms', $sql, $found))->toBe(1, $table . ' must be created once in cacti.sql');

    // The original 1.2.40 contract; the full 1.2.41 chain is tested separately.
    return str_replace(["  sample_mean double default NULL,\n", "  sample_m2 double default NULL,\n"], '', rtrim($found[0], ';'));
}

function normalized(string $create): string
{
    return (string) preg_replace('/\s+/', ' ', str_replace(['CREATE TABLE IF NOT EXISTS ', '`'], ['CREATE TABLE ', ''], $create));
}
