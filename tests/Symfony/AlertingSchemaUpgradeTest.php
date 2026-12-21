<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The 1.2.40 step: the native alerting tables (ADR 0011 decision 13). A fresh
 * install and an upgrade must give the same tables, a rerun must change
 * nothing, and a table the step cannot confirm must stop it before the
 * installer records the version. The database tests need
 * KADUPUL_TEST_MYSQL_DSN.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class AlertingSchemaUpgradeTest extends TestCase
{
    private const array TABLES = ['alert_baseline_sample', 'alert_incident', 'alert_notification', 'alert_rule', 'alert_rule_state'];

    private ?PDO $db = null;

    protected function setUp(): void
    {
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
        $this->drop();
    }

    protected function tearDown(): void
    {
        if ($this->db !== null) {
            $this->drop();
        }
    }

    public function testInitialAlertingStepDefinesTheOriginalTables(): void
    {
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
        $definitions = upgrade_alerting_tables();
        self::assertSame(self::TABLES, array_values(array_intersect(self::TABLES, array_keys($definitions))));
        self::assertCount(5, $definitions);
        foreach ($definitions as $table => $create) {
            self::assertStringStartsWith('CREATE TABLE IF NOT EXISTS ' . $table . ' (', $create);
            self::assertSame(self::normalized(self::freshInstall($sql, $table)), self::normalized($create), $table);
        }
    }

    public function testTheStepAddsOnlyTablesAndIsReachableAboveTheDeployedRelease(): void
    {
        $root = dirname(__DIR__, 2);
        self::assertSame('1.2.44', trim((string) file_get_contents($root . '/include/cacti_version')));
        self::assertMatchesRegularExpression("/^\\s*'1\\.2\\.39'\\s*=>\\s*'0103',\\n\\s*'1\\.2\\.40'\\s*=>\\s*'0103',\\n\\s*'1\\.2\\.41'\\s*=>\\s*'0103',\\n\\s*'1\\.2\\.42'\\s*=>\\s*'0103',\\n\\s*'1\\.2\\.43'\\s*=>\\s*'0103',\\n\\s*'1\\.2\\.44'\\s*=>\\s*'0103',\\n\\);/m", (string) file_get_contents($root . '/include/global_arrays.php'));
        // Off by default (decision 10): the step writes no setting, rule or
        // row; its only write is the realm grant of decision 12.
        $source = (string) file_get_contents($root . '/install/upgrades/1_2_40.php');
        $writes = preg_replace("/'INSERT IGNORE INTO user_auth_realm \\(realm_id, user_id\\) VALUES \\(\\?, 1\\)'/", '', $source, 1, $grants);
        self::assertSame(1, $grants);
        self::assertDoesNotMatchRegularExpression('/\b(INSERT|UPDATE|REPLACE|DELETE)\b/i', (string) $writes);
    }

    public function testAFreshInstallGrantsTheAlertingRealmsToTheAdminAccount(): void
    {
        $root = dirname(__DIR__, 2);
        $sql = (string) file_get_contents($root . '/cacti.sql');
        foreach ([29, 30] as $realm) {
            self::assertStringContainsString('INSERT INTO user_auth_realm VALUES (' . $realm . ',1);', $sql);
        }
        $arrays = (string) file_get_contents($root . '/include/global_arrays.php');
        self::assertStringContainsString("29   => __('Alert Rules'),", $arrays);
        self::assertStringContainsString("30   => __('Alert Incidents'),", $arrays);
        self::assertStringContainsString("'app.php/alerting/rules' => 29,", $arrays);
        self::assertStringContainsString("'app.php/alerting/incidents' => 30,", $arrays);
    }

    public function testUpgradeGrantsTheAlertingRealmsToTheAdminAccountOnce(): void
    {
        $db = $this->database();
        $created = $this->realmTables();
        try {
            $db->exec('DELETE FROM user_auth_realm WHERE realm_id IN (29, 30)');
            upgrade_to_1_2_40();
            self::assertNotContains(DB_STATUS_ERROR, $GLOBALS['forward_schema_status']);
            self::assertSame('29,30', $this->scalar('SELECT GROUP_CONCAT(realm_id ORDER BY realm_id) FROM user_auth_realm WHERE user_id = 1 AND realm_id IN (29, 30)'));
            self::assertSame('0', $this->scalar('SELECT COUNT(*) FROM user_auth_realm WHERE user_id <> 1 AND realm_id IN (29, 30)'));

            // A rerun keeps the grants and adds none.
            upgrade_to_1_2_40();
            self::assertSame('2', $this->scalar('SELECT COUNT(*) FROM user_auth_realm WHERE realm_id IN (29, 30)'));

            // Without the admin account there is nobody to grant them to.
            $db->exec('DELETE FROM user_auth_realm WHERE realm_id IN (29, 30)');
            $db->exec('UPDATE user_auth SET id = 900 WHERE id = 1');
            upgrade_to_1_2_40();
            self::assertSame('0', $this->scalar('SELECT COUNT(*) FROM user_auth_realm WHERE realm_id IN (29, 30)'));
            $db->exec('UPDATE user_auth SET id = 1 WHERE id = 900');
        } finally {
            $db->exec('DELETE FROM user_auth_realm WHERE realm_id IN (29, 30)');
            foreach ($created as $table) {
                $db->exec('DROP TABLE IF EXISTS ' . $table);
            }
        }
    }

    public function testAFailedRealmGrantStopsTheStepAndARetryCompletesIt(): void
    {
        $db = $this->database();
        $created = $this->realmTables();
        try {
            $db->exec('DELETE FROM user_auth_realm WHERE realm_id IN (29, 30)');
            // This session's shadow refuses the second grant, as a full or read-only table would.
            self::assertNotFalse($db->exec('CREATE TEMPORARY TABLE user_auth_realm (realm_id mediumint(8) unsigned NOT NULL, user_id mediumint(8) unsigned NOT NULL, PRIMARY KEY (realm_id, user_id), CONSTRAINT refuse_incidents CHECK (realm_id <> 30))'));
            try {
                upgrade_to_1_2_40();
                self::fail('The step completed without the realm grant.');
            } catch (RuntimeException $e) {
                self::assertSame('The alerting realms could not be granted to the admin account. Review user_auth_realm and rerun the upgrade.', $e->getMessage());
            }
            // MariaDB fails the refused row, so a DB error is logged; MySQL only warns
            // under IGNORE. The exception is what stops the step on both engines.
            self::assertNotFalse($db->exec('DROP TEMPORARY TABLE user_auth_realm'));

            $GLOBALS['forward_schema_status'] = [];
            upgrade_to_1_2_40();
            self::assertNotContains(DB_STATUS_ERROR, $GLOBALS['forward_schema_status']);
            self::assertSame('29,30', $this->scalar('SELECT GROUP_CONCAT(realm_id ORDER BY realm_id) FROM user_auth_realm WHERE user_id = 1 AND realm_id IN (29, 30)'));
        } finally {
            $db->exec('DROP TEMPORARY TABLE IF EXISTS user_auth_realm');
            $db->exec('DELETE FROM user_auth_realm WHERE realm_id IN (29, 30)');
            foreach ($created as $table) {
                $db->exec('DROP TABLE IF EXISTS ' . $table);
            }
        }
    }

    public function testARefusedGrantStatementStopsTheStepAndARetryCompletesIt(): void
    {
        $db = $this->database();
        $created = $this->realmTables();
        try {
            $db->exec('DELETE FROM user_auth_realm WHERE realm_id IN (29, 30)');
            // A shadow without user_id makes the grant statement itself fail, on every engine.
            self::assertNotFalse($db->exec('CREATE TEMPORARY TABLE user_auth_realm (realm_id mediumint(8) unsigned NOT NULL, PRIMARY KEY (realm_id))'));
            try {
                upgrade_to_1_2_40();
                self::fail('The step completed without the realm grant.');
            } catch (RuntimeException $e) {
                self::assertSame('The alerting realms could not be granted to the admin account. Review user_auth_realm and rerun the upgrade.', $e->getMessage());
            }
            self::assertContains(DB_STATUS_ERROR, $GLOBALS['forward_schema_status']);
            self::assertSame('0', $this->scalar('SELECT COUNT(*) FROM user_auth_realm'));
            self::assertNotFalse($db->exec('DROP TEMPORARY TABLE user_auth_realm'));

            $GLOBALS['forward_schema_status'] = [];
            upgrade_to_1_2_40();
            self::assertSame('29,30', $this->scalar('SELECT GROUP_CONCAT(realm_id ORDER BY realm_id) FROM user_auth_realm WHERE user_id = 1 AND realm_id IN (29, 30)'));
        } finally {
            $db->exec('DROP TEMPORARY TABLE IF EXISTS user_auth_realm');
            $db->exec('DELETE FROM user_auth_realm WHERE realm_id IN (29, 30)');
            foreach ($created as $table) {
                $db->exec('DROP TABLE IF EXISTS ' . $table);
            }
        }
    }

    public function testTheSignatureRefusesADefinitionLineItCannotRead(): void
    {
        $create = "CREATE TABLE IF NOT EXISTS t (\n  id int(10) unsigned NOT NULL,\n  FULLTEXT KEY body (id)\n) ENGINE=InnoDB";
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unrecognised alerting table definition line: FULLTEXT KEY body (id)');
        upgrade_alerting_signature($create);
    }

    public function testInitialUpgradeMatchesFreshInstallBeforeCenteredMoments(): void
    {
        $db = $this->database();
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
        $fresh = [];
        foreach (self::TABLES as $table) {
            self::assertNotFalse($db->exec(self::freshInstall($sql, $table)), $table);
            $fresh[$table] = $this->createStatement($table);
        }
        $this->drop();

        upgrade_to_1_2_40();

        self::assertNotContains(DB_STATUS_ERROR, $GLOBALS['forward_schema_status']);
        foreach (self::TABLES as $table) {
            self::assertSame($fresh[$table], $this->createStatement($table), $table);
            self::assertSame('0', $this->scalar('SELECT COUNT(*) FROM ' . $table), $table);
        }

        // A fresh install passes the step's own check unchanged, so a rerun keeps rows.
        self::assertNotFalse($db->exec("INSERT INTO alert_rule (local_data_id, rrd_name, comparator, trigger_threshold, clear_threshold) VALUES (5, 'traffic_in', 'gt', 90, 80)"));
        $GLOBALS['forward_schema_status'] = [];
        upgrade_to_1_2_40();
        self::assertNotContains(DB_STATUS_ERROR, $GLOBALS['forward_schema_status']);
        self::assertSame($fresh['alert_rule'], $this->createStatement('alert_rule'));
        self::assertSame('1', $this->scalar('SELECT COUNT(*) FROM alert_rule'));
    }

    public function testOneActiveIncidentPerRuleIsEnforcedByTheSchema(): void
    {
        $db = $this->database();
        upgrade_to_1_2_40();

        self::assertNotFalse($db->exec("INSERT INTO alert_incident (rule_id, status, active_rule_id, opened_at, local_data_id, rrd_name, rule_kind) VALUES (7, 'open', 7, 100, 101, 'traffic_in', 'threshold')"));
        self::assertFalse($db->exec("INSERT INTO alert_incident (rule_id, status, active_rule_id, opened_at, local_data_id, rrd_name, rule_kind) VALUES (7, 'open', 7, 200, 101, 'traffic_in', 'threshold')"), 'a second active incident for a rule');
        // Ended incidents leave active_rule_id NULL, and any number of them may coexist.
        self::assertNotFalse($db->exec("INSERT INTO alert_incident (rule_id, status, opened_at, ended_at, local_data_id, rrd_name, rule_kind) VALUES (7, 'closed', 10, 20, 101, 'traffic_in', 'threshold'), (7, 'orphaned', 30, 40, 101, 'traffic_in', 'threshold')"));
        self::assertSame('3', $this->scalar('SELECT COUNT(*) FROM alert_incident WHERE rule_id = 7'));
    }

    public function testFreshInstallIndexesTheDsstatsCacheByDataSourceSeriesAndTime(): void
    {
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
        self::assertSame(1, preg_match('/^CREATE TABLE `data_source_stats_hourly_cache` \(.*?\) ENGINE=MEMORY;/ms', $sql, $found));
        self::assertMatchesRegularExpression('/KEY `local_data_id` USING BTREE \(`local_data_id`,`rrd_name`,`time`\)/', $found[0]);
        self::assertStringContainsString('PRIMARY KEY (`local_data_id`,`time`,`rrd_name`)', $found[0]);
    }

    public function testUpgradeAddsTheDsstatsCacheIndexOnceAndKeepsItsRows(): void
    {
        $db = $this->database();
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
        self::assertSame(1, preg_match('/^CREATE TABLE `data_source_stats_hourly_cache` \(.*?\) ENGINE=MEMORY;/ms', $sql, $found));
        $fresh = rtrim($found[0], ';');
        $db->exec('DROP TABLE IF EXISTS data_source_stats_hourly_cache');
        // The table as the previous release created it: no key on the data source alone.
        self::assertNotFalse($db->exec(str_replace(",\n  KEY `local_data_id` USING BTREE (`local_data_id`,`rrd_name`,`time`)", '', $fresh)));
        self::assertNotFalse($db->exec("INSERT INTO data_source_stats_hourly_cache (local_data_id, rrd_name, time, value) VALUES (5, 'traffic_in', '2026-11-12 00:00:00', 1.5)"));
        self::assertSame('0', $this->scalar("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'data_source_stats_hourly_cache' AND INDEX_NAME = 'local_data_id'"));

        try {
            upgrade_to_1_2_40();
            $columns = "SELECT GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'data_source_stats_hourly_cache' AND INDEX_NAME = 'local_data_id' AND INDEX_TYPE = 'BTREE'";
            self::assertSame('local_data_id,rrd_name,time', $this->scalar($columns));
            self::assertSame('1', $this->scalar('SELECT COUNT(*) FROM data_source_stats_hourly_cache'));

            // A rerun finds the key and changes nothing.
            $GLOBALS['forward_schema_status'] = [];
            upgrade_to_1_2_40();
            self::assertNotContains(DB_STATUS_ERROR, $GLOBALS['forward_schema_status']);
            self::assertSame('local_data_id,rrd_name,time', $this->scalar($columns));
            self::assertSame('1', $this->scalar('SELECT COUNT(*) FROM data_source_stats_hourly_cache'));
        } finally {
            $db->exec('DROP TABLE IF EXISTS data_source_stats_hourly_cache');
        }
    }

    public function testACacheTableTheIndexCannotBeAddedToStopsTheStep(): void
    {
        $db = $this->database();
        $db->exec('DROP TABLE IF EXISTS data_source_stats_hourly_cache');
        // No time column, so the ALTER fails as it would on a full MEMORY table.
        self::assertNotFalse($db->exec('CREATE TABLE data_source_stats_hourly_cache (local_data_id mediumint(8) unsigned NOT NULL, rrd_name varchar(19) NOT NULL, value double DEFAULT NULL, PRIMARY KEY (local_data_id, rrd_name)) ENGINE=MEMORY'));
        $before = $this->createStatement('data_source_stats_hourly_cache');

        try {
            upgrade_to_1_2_40();
            self::fail('The step completed without the dsstats cache index.');
        } catch (RuntimeException $e) {
            self::assertSame('The index local_data_id could not be added to data_source_stats_hourly_cache. Check max_heap_table_size and rerun the upgrade.', $e->getMessage());
            self::assertContains(DB_STATUS_ERROR, $GLOBALS['forward_schema_status']);
            self::assertSame($before, $this->createStatement('data_source_stats_hourly_cache'));
        } finally {
            $db->exec('DROP TABLE IF EXISTS data_source_stats_hourly_cache');
        }
    }

    public function testARetryAfterAPartialAttemptCompletesTheStep(): void
    {
        $db = $this->database();
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
        self::assertNotFalse($db->exec(self::freshInstall($sql, 'alert_rule')));

        upgrade_to_1_2_40();

        self::assertNotContains(DB_STATUS_ERROR, $GLOBALS['forward_schema_status']);
        foreach (self::TABLES as $table) {
            self::assertSame('InnoDB', $this->scalar("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '" . $table . "'"), $table);
        }
    }

    public function testATableOfAnotherShapeStopsTheStepWithoutTouchingIt(): void
    {
        $db = $this->database();
        // No unique key, so it could hold two active incidents for a rule.
        self::assertNotFalse($db->exec('CREATE TABLE alert_incident (id int(10) unsigned NOT NULL auto_increment, rule_id int(10) unsigned NOT NULL, status varchar(16) NOT NULL, active_rule_id int(10) unsigned default NULL, opened_at int(10) unsigned NOT NULL, acknowledged_at int(10) unsigned default NULL, acknowledged_by mediumint(8) unsigned default NULL, ended_at int(10) unsigned default NULL, PRIMARY KEY (id), KEY rule_id (rule_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'));
        self::assertNotFalse($db->exec("INSERT INTO alert_incident (rule_id, status, active_rule_id, opened_at) VALUES (7, 'open', 7, 100)"));
        $before = $this->createStatement('alert_incident');

        try {
            upgrade_to_1_2_40();
            self::fail('The step accepted a table it did not define.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('alert_incident is missing or differs', $e->getMessage());
        }
        self::assertSame($before, $this->createStatement('alert_incident'));
        self::assertSame('1', $this->scalar('SELECT COUNT(*) FROM alert_incident'));
    }

    public function testATableThatCouldNotBeCreatedStopsTheStep(): void
    {
        $db = $this->database();
        // A view holds the name, so CREATE TABLE IF NOT EXISTS creates nothing.
        self::assertNotFalse($db->exec('CREATE VIEW alert_notification AS SELECT 1 AS id'));

        try {
            upgrade_to_1_2_40();
            self::fail('The step accepted a missing table.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('alert_notification is missing or differs', $e->getMessage());
        } finally {
            $db->exec('DROP VIEW IF EXISTS alert_notification');
        }
    }

    public function testASignedOrNullableColumnStopsTheStep(): void
    {
        $db = $this->database();
        self::assertNotFalse($db->exec('CREATE TABLE alert_rule_state (rule_id int(10) unsigned NOT NULL, incident_open tinyint(3) unsigned NOT NULL default 0, consecutive_breaches int(10) NOT NULL default 0, consecutive_oks int(10) unsigned NOT NULL default 0, is_unknown tinyint(3) unsigned NOT NULL default 0, last_observed_at int(10) unsigned default NULL, PRIMARY KEY (rule_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('alert_rule_state is missing or differs');
        upgrade_to_1_2_40();
    }

    /**
     * user_auth with the admin row and user_auth_realm, as cacti.sql creates
     * them, unless the database already has them.
     *
     * @return list<string> the tables this test created
     */
    private function realmTables(): array
    {
        $db = $this->database();
        $created = [];
        if ($this->scalar("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_auth'") === '0') {
            self::assertNotFalse($db->exec("CREATE TABLE user_auth (id mediumint(8) unsigned NOT NULL auto_increment, username varchar(50) NOT NULL default '0', PRIMARY KEY (id)) ENGINE=InnoDB"));
            $created[] = 'user_auth';
        }
        $db->exec("INSERT IGNORE INTO user_auth (id, username) VALUES (1, 'admin')");
        if ($this->scalar("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user_auth_realm'") === '0') {
            self::assertNotFalse($db->exec("CREATE TABLE user_auth_realm (realm_id mediumint(8) unsigned NOT NULL default '0', user_id mediumint(8) unsigned NOT NULL default '0', PRIMARY KEY (realm_id, user_id), KEY user_id (user_id)) ENGINE=InnoDB"));
            $created[] = 'user_auth_realm';
        }

        return $created;
    }

    private function database(): PDO
    {
        if ($this->db === null) {
            self::markTestSkipped('Set KADUPUL_TEST_MYSQL_DSN to a task-owned database; the 1.2.40 upgrade was not run.');
        }

        return $this->db;
    }

    public function testCenteredMomentUpgradeKeepsHistoryAndMatchesAFreshInstall(): void
    {
        $db = $this->database();
        upgrade_to_1_2_40();
        self::assertNotFalse($db->exec("INSERT INTO alert_baseline_sample VALUES (1, 7, 'traffic_in', 2, 30, 500, 123)"));
        upgrade_to_1_2_41();
        $expected = $this->createStatement('alert_baseline_sample');
        self::assertSame('123', $this->scalar('SELECT last_observed_at FROM alert_baseline_sample'));
        self::assertSame('1', $this->scalar('SELECT COUNT(*) FROM alert_baseline_sample WHERE sample_mean IS NULL AND sample_m2 IS NULL'));
        upgrade_to_1_2_41();
        self::assertSame($expected, $this->createStatement('alert_baseline_sample'));
        self::assertSame('1', $this->scalar('SELECT COUNT(*) FROM alert_baseline_sample'));
        $db->exec('DROP TABLE alert_baseline_sample');
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
        self::assertSame(1, preg_match('/^CREATE TABLE alert_baseline_sample \\(.*?^\\)[^;\\n]*;/ms', $sql, $found));
        self::assertNotFalse($db->exec($found[0]));
        self::assertSame($expected, $this->createStatement('alert_baseline_sample'));
    }

    public function testCenteredMomentUpgradeRetriesAfterAPartialOrIncompatibleColumn(): void
    {
        $db = $this->database();
        upgrade_to_1_2_40();
        self::assertNotFalse($db->exec('ALTER TABLE alert_baseline_sample ADD COLUMN sample_mean double DEFAULT NULL, ADD COLUMN sample_m2 varchar(20) DEFAULT NULL'));
        try {
            upgrade_to_1_2_41();
            self::fail('An incompatible moment column was accepted.');
        } catch (RuntimeException $failure) {
            self::assertStringContainsString('differs from its required definition', $failure->getMessage());
        }
        self::assertNotFalse($db->exec('ALTER TABLE alert_baseline_sample DROP COLUMN sample_m2'));
        upgrade_to_1_2_41();
        self::assertSame('2', $this->scalar("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'alert_baseline_sample' AND COLUMN_NAME IN ('sample_mean', 'sample_m2') AND DATA_TYPE = 'double'"));
    }

    public function testCenteredMomentUpgradeStopsWhenAColumnCannotBeAddedAndARetryCompletesIt(): void
    {
        $this->database();
        // The 1.2.40 step has not run, so there is no table to alter.
        try {
            upgrade_to_1_2_41();
            self::fail('The step completed without the moment columns.');
        } catch (RuntimeException $failure) {
            self::assertSame('The baseline moment column could not be added. Rerun the upgrade after correcting the database error.', $failure->getMessage());
        }
        self::assertContains(DB_STATUS_ERROR, $GLOBALS['forward_schema_status']);

        upgrade_to_1_2_40();
        upgrade_to_1_2_41();
        self::assertSame('2', $this->scalar("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'alert_baseline_sample' AND COLUMN_NAME IN ('sample_mean', 'sample_m2') AND DATA_TYPE = 'double'"));
    }

    private function createStatement(string $table): string
    {
        $row = $this->database()->query('SHOW CREATE TABLE `' . $table . '`')->fetch(PDO::FETCH_NUM);
        self::assertIsArray($row, $table);

        // AUTO_INCREMENT=n follows the rows, not the definition.
        return (string) preg_replace('/ AUTO_INCREMENT=\d+/', '', (string) $row[1]);
    }

    private function scalar(string $sql): string
    {
        return (string) $this->database()->query($sql)->fetchColumn();
    }

    private function drop(): void
    {
        $this->db?->exec('DROP VIEW IF EXISTS alert_notification');
        foreach (self::TABLES as $table) {
            $this->db?->exec('DROP TABLE IF EXISTS ' . $table);
        }
    }

    private static function freshInstall(string $sql, string $table): string
    {
        self::assertSame(1, preg_match('/^CREATE TABLE `?' . $table . '`? \(.*?^\)[^;\n]*;/ms', $sql, $found), $table . ' must be created once in cacti.sql');

        // The original 1.2.40 contract; the full 1.2.41 chain is tested separately.
        return str_replace(["  sample_mean double default NULL,\n", "  sample_m2 double default NULL,\n"], '', rtrim($found[0], ';'));
    }

    private static function normalized(string $create): string
    {
        return (string) preg_replace('/\s+/', ' ', str_replace(['CREATE TABLE IF NOT EXISTS ', '`'], ['CREATE TABLE ', ''], $create));
    }
}
