<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\Symfony;

use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * automation_tree_rules.tree_item_id, reports_items.branch_id and
 * settings_tree.graph_tree_item_id must match graph_tree_items.id
 * (bigint(20) unsigned) in fresh installs and after the 1.2.44 upgrade.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class TreeItemIdColumnWidthUpgradeTest extends TestCase
{
    /** @var array<string, string> pre-1.2.44 column definitions */
    private const array OLD = [
        'automation_tree_rules' => "CREATE TABLE `automation_tree_rules` (
  `id` mediumint(8) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(255) NOT NULL DEFAULT '',
  `tree_id` smallint(3) unsigned NOT NULL DEFAULT '0',
  `tree_item_id` mediumint(8) unsigned NOT NULL DEFAULT '0',
  `leaf_type` smallint(3) unsigned NOT NULL DEFAULT '0',
  `host_grouping_type` smallint(3) unsigned NOT NULL DEFAULT '0',
  `enabled` char(2) DEFAULT '',
  PRIMARY KEY (`id`),
  KEY `name` (`name`(171))
) ENGINE=InnoDB ROW_FORMAT=Dynamic",
        'reports_items' => "CREATE TABLE `reports_items` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `report_id` int(10) unsigned NOT NULL DEFAULT '0',
  `item_type` tinyint(3) unsigned NOT NULL DEFAULT '1',
  `tree_id` int(10) unsigned NOT NULL DEFAULT '0',
  `branch_id` int(10) unsigned NOT NULL DEFAULT '0',
  `tree_cascade` char(2) NOT NULL DEFAULT '',
  `graph_name_regexp` varchar(128) NOT NULL DEFAULT '',
  `site_id` int(11) NOT NULL DEFAULT '-1',
  PRIMARY KEY (`id`),
  KEY `report_id` (`report_id`)
) ENGINE=InnoDB ROW_FORMAT=Dynamic",
        'settings_tree' => "CREATE TABLE settings_tree (
  user_id mediumint(8) unsigned NOT NULL default '0',
  graph_tree_item_id int(10) unsigned NOT NULL default '0',
  status tinyint(4) NOT NULL default '0',
  PRIMARY KEY (user_id, graph_tree_item_id)
) ENGINE=InnoDB ROW_FORMAT=Dynamic",
    ];

    private const array COLUMNS = [
        'automation_tree_rules' => 'tree_item_id',
        'reports_items' => 'branch_id',
        'settings_tree' => 'graph_tree_item_id',
    ];

    private ?PDO $db = null;

    protected function setUp(): void
    {
        $root = dirname(__DIR__, 2);
        require_once $root . '/include/global_constants.php';
        require_once __DIR__ . '/Fixtures/forward_schema_repair_bridge.php';
        require_once $root . '/install/upgrades/1_2_44.php';
        $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
        if ($dsn === false || $dsn === '') {
            return;
        }
        $this->db = new PDO($dsn, getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root', getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT]);
        $this->db->exec("SET SESSION sql_mode = ''");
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

    public function testFreshInstallGivesEachColumnBigintUnsigned(): void
    {
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
        $target = self::integerType(self::column($sql, 'graph_tree_items', 'id'));

        self::assertSame('bigint(20) unsigned', $target);
        foreach (self::COLUMNS as $table => $column) {
            self::assertSame($target, self::integerType(self::column($sql, $table, $column)), $table . '.' . $column);
        }

        $audit = (string) file_get_contents(dirname(__DIR__, 2) . '/docs/audit_schema.sql');
        self::assertStringContainsString("('automation_tree_rules',4,'tree_item_id','bigint(20) unsigned','NO','','0','',NULL);", $audit);
        self::assertStringContainsString("('reports_items',5,'branch_id','bigint(20) unsigned','NO','','0','',NULL);", $audit);
        self::assertStringContainsString("('settings_tree',2,'graph_tree_item_id','bigint(20) unsigned','NO','PRI','0','',NULL);", $audit);
    }

    public function testUpgradeHandlesEveryBridgeOutcomeDeterministically(): void
    {
        // Exercise the upgrade logic and failure guards against a deterministic bridge PDO
        // so every branch in install/upgrades/1_2_44.php is verified even without MariaDB.
        $executed = [];
        $GLOBALS['forward_schema_status'] = [];
        $GLOBALS['forward_schema_pdo'] = self::bridgePdo([
            // automation_tree_rules: narrower mediumint, 0 negative rows -> widened
            ['status' => true, 'value' => 'mediumint|mediumint(8) unsigned'],
            ['status' => true, 'value' => '0'],
            ['status' => true, 'exec' => true],
            // reports_items: already bigint unsigned -> skipped without negative check or ALTER
            ['status' => true, 'value' => 'bigint|bigint(20) unsigned'],
            // settings_tree: missing table -> skipped
            ['status' => true, 'value' => false],
        ], $executed);

        upgrade_to_1_2_44();
        self::assertCount(1, $executed);
        self::assertStringContainsString('ALTER TABLE `automation_tree_rules` MODIFY `tree_item_id` bigint(20) unsigned', $executed[0]);

        // Metadata read failure stops the upgrade.
        $GLOBALS['forward_schema_pdo'] = self::bridgePdo([
            ['status' => false, 'value' => false],
        ], $executed);
        try {
            upgrade_widen_tree_item_id_columns();
            self::fail('Metadata read failure must stop the upgrade.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('The type of automation_tree_rules.tree_item_id could not be read.', $error->getMessage());
        }

        // Negative-row read failure stops the upgrade.
        $GLOBALS['forward_schema_pdo'] = self::bridgePdo([
            ['status' => true, 'value' => 'int|int(10)'],
            ['status' => false, 'value' => false],
        ], $executed);
        try {
            upgrade_widen_tree_item_id_columns();
            self::fail('Negative-count read failure must stop the upgrade.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('Table automation_tree_rules could not be read.', $error->getMessage());
        }

        // Negative value stops the upgrade before ALTER.
        $GLOBALS['forward_schema_pdo'] = self::bridgePdo([
            ['status' => true, 'value' => 'bigint|bigint(20)'],
            ['status' => true, 'value' => '2'],
        ], $executed);
        try {
            upgrade_widen_tree_item_id_columns();
            self::fail('Negative IDs must stop the upgrade.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('Column automation_tree_rules.tree_item_id holds negative ids', $error->getMessage());
        }

        // Failed ALTER stops the upgrade.
        $GLOBALS['forward_schema_pdo'] = self::bridgePdo([
            ['status' => true, 'value' => 'int|int(10) unsigned'],
            ['status' => true, 'value' => '0'],
            ['status' => false, 'exec' => true],
        ], $executed);
        try {
            upgrade_widen_tree_item_id_columns();
            self::fail('ALTER failure must stop the upgrade.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('Column automation_tree_rules.tree_item_id could not be widened.', $error->getMessage());
        }
    }

    public function testUpgradeWidensTheColumnsOnMySqlAndKeepsEveryRow(): void
    {
        $db = $this->database();
        foreach (self::OLD as $table => $ddl) {
            self::assertNotFalse($db->exec($ddl), $table);
        }
        self::assertNotFalse($db->exec("INSERT INTO automation_tree_rules (id, name, tree_id, tree_item_id, leaf_type, host_grouping_type, enabled) VALUES (1, 'Rule', 2, 16777215, 3, 1, 'on')"));
        self::assertNotFalse($db->exec("INSERT INTO reports_items (id, report_id, item_type, tree_id, branch_id) VALUES (1, 5, 2, 2, 4294967295)"));
        self::assertNotFalse($db->exec('INSERT INTO settings_tree (user_id, graph_tree_item_id, status) VALUES (7, 4294967295, 1)'));

        upgrade_to_1_2_44();

        self::assertNotContains(DB_STATUS_ERROR, $GLOBALS['forward_schema_status']);
        foreach (array_keys(self::COLUMNS) as $table) {
            self::assertMatchesRegularExpression('/^bigint(\(20\))? unsigned$/', $this->type($table), $table);
        }
        self::assertNotFalse($db->exec("INSERT INTO automation_tree_rules (name, tree_id, tree_item_id, leaf_type, host_grouping_type, enabled) VALUES ('Wide', 2, 5000000000, 3, 1, 'on')"));
        self::assertSame('5000000000', (string) $db->query("SELECT tree_item_id FROM automation_tree_rules WHERE name = 'Wide'")->fetchColumn());
        self::assertNotFalse($db->exec('INSERT INTO reports_items (report_id, item_type, tree_id, branch_id) VALUES (5, 2, 2, 5000000000)'));
        self::assertSame('5000000000', (string) $db->query('SELECT branch_id FROM reports_items WHERE id = 2')->fetchColumn());
        self::assertNotFalse($db->exec('INSERT INTO settings_tree (user_id, graph_tree_item_id, status) VALUES (7, 5000000000, 0)'));
        self::assertSame('0', (string) $db->query('SELECT status FROM settings_tree WHERE user_id = 7 AND graph_tree_item_id = 5000000000')->fetchColumn());

        $beforeCount = count($GLOBALS['forward_schema_status']);
        upgrade_to_1_2_44();
        self::assertSame([], array_slice($GLOBALS['forward_schema_status'], $beforeCount));
    }

    /**
     * @param list<array{status: bool, value?: string|false, exec?: bool}> $steps
     * @param list<string> $executed
     */
    private static function bridgePdo(array $steps, array &$executed): object
    {
        $executed = [];
        return new class ($steps, $executed) {
            private int $index = 0;

            /**
             * @param list<array{status: bool, value?: string|false, exec?: bool}> $steps
             * @param list<string> $executed
             */
            public function __construct(private array $steps, private array &$executed) {}

            public function prepare(string $sql): PDOStatement|false
            {
                $step = $this->steps[$this->index++] ?? ['status' => false];
                if (!empty($step['exec'])) {
                    $this->executed[] = $sql;
                }
                if (!$step['status']) {
                    return false;
                }
                $value = $step['value'] ?? false;
                return new class ($value) extends PDOStatement {
                    public function __construct(private string|false $result) {}

                    public function execute(?array $params = null): bool
                    {
                        return true;
                    }

                    public function fetchColumn(int $column = 0): mixed
                    {
                        return $this->result;
                    }
                };
            }
        };
    }

    private function type(string $table): string
    {
        $statement = $this->database()->prepare('SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
        $statement->execute([$table, self::COLUMNS[$table]]);

        return strtolower((string) $statement->fetchColumn());
    }

    private function database(): PDO
    {
        if ($this->db === null) {
            self::markTestSkipped('Set KADUPUL_TEST_MYSQL_DSN to a task-owned database; the MySQL 1.2.44 check was not run.');
        }

        return $this->db;
    }

    private function drop(): void
    {
        foreach (array_keys(self::COLUMNS) as $table) {
            $this->db?->exec('DROP TABLE IF EXISTS `' . $table . '`');
        }
    }

    private static function column(string $sql, string $table, string $column): string
    {
        self::assertSame(1, preg_match('/^CREATE TABLE `?' . $table . '`? \((.*?)^\)/ms', $sql, $body), $table);
        self::assertSame(1, preg_match('/^\s*`?' . $column . '`?\s+(.+?),?$/m', $body[1], $definition), $table . '.' . $column);

        return $definition[1];
    }

    private static function integerType(string $definition): string
    {
        preg_match('/^(tinyint|smallint|mediumint|int|bigint)\((\d+)\)( unsigned)?/i', $definition, $type);

        return strtolower($type[0] ?? '');
    }
}
