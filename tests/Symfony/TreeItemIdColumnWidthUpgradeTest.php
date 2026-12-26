<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\TreeItemIdColumnWidthUpgrade;

use PDO;
use PDOStatement;
use RuntimeException;

use function Kadupul\Tests\inIsolatedProcess;
use function Kadupul\Tests\isolated;

// automation_tree_rules.tree_item_id, reports_items.branch_id and
// settings_tree.graph_tree_item_id must match graph_tree_items.id
// (bigint(20) unsigned) in fresh installs and after the 1.2.44 upgrade.

/** @var array<string, string> pre-1.2.44 column definitions */
const OLD = [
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
const COLUMNS = [
    'automation_tree_rules' => 'tree_item_id',
    'reports_items' => 'branch_id',
    'settings_tree' => 'graph_tree_item_id',
];

beforeEach(function (): void {
    if (!inIsolatedProcess()) {
        return;
    }
    $this->db = null;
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

test('fresh install gives each column bigint unsigned', function (): void {
    isolated(function (): void {
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
        $target = integerType(column($sql, 'graph_tree_items', 'id'));

        expect($target)->toBe('bigint(20) unsigned');
        foreach (COLUMNS as $table => $column) {
            expect(integerType(column($sql, $table, $column)))->toBe($target, $table . '.' . $column);
        }

        $audit = (string) file_get_contents(dirname(__DIR__, 2) . '/docs/audit_schema.sql');
        expect($audit)->toContain("('automation_tree_rules',4,'tree_item_id','bigint(20) unsigned','NO','','0','',NULL);")
            ->toContain("('reports_items',5,'branch_id','bigint(20) unsigned','NO','','0','',NULL);")
            ->toContain("('settings_tree',2,'graph_tree_item_id','bigint(20) unsigned','NO','PRI','0','',NULL);");
    });
});

test('upgrade handles every bridge outcome deterministically', function (): void {
    isolated(function (): void {
        // Exercise the upgrade logic and failure guards against a deterministic bridge PDO
        // so every branch in install/upgrades/1_2_44.php is verified even without MariaDB.
        $executed = [];
        $GLOBALS['forward_schema_status'] = [];
        $GLOBALS['forward_schema_pdo'] = bridgePdo([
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
        expect($executed)->toHaveCount(1)
            ->and($executed[0])->toContain('ALTER TABLE `automation_tree_rules` MODIFY `tree_item_id` bigint(20) unsigned');

        // Metadata read failure stops the upgrade.
        $GLOBALS['forward_schema_pdo'] = bridgePdo([
            ['status' => false, 'value' => false],
        ], $executed);
        try {
            upgrade_widen_tree_item_id_columns();
            $this->fail('Metadata read failure must stop the upgrade.');
        } catch (RuntimeException $error) {
            expect($error->getMessage())->toContain('The type of automation_tree_rules.tree_item_id could not be read.');
        }

        // Negative-row read failure stops the upgrade.
        $GLOBALS['forward_schema_pdo'] = bridgePdo([
            ['status' => true, 'value' => 'int|int(10)'],
            ['status' => false, 'value' => false],
        ], $executed);
        try {
            upgrade_widen_tree_item_id_columns();
            $this->fail('Negative-count read failure must stop the upgrade.');
        } catch (RuntimeException $error) {
            expect($error->getMessage())->toContain('Table automation_tree_rules could not be read.');
        }

        // Negative value stops the upgrade before ALTER.
        $GLOBALS['forward_schema_pdo'] = bridgePdo([
            ['status' => true, 'value' => 'bigint|bigint(20)'],
            ['status' => true, 'value' => '2'],
        ], $executed);
        try {
            upgrade_widen_tree_item_id_columns();
            $this->fail('Negative IDs must stop the upgrade.');
        } catch (RuntimeException $error) {
            expect($error->getMessage())->toContain('Column automation_tree_rules.tree_item_id holds negative ids');
        }

        // Failed ALTER stops the upgrade.
        $GLOBALS['forward_schema_pdo'] = bridgePdo([
            ['status' => true, 'value' => 'int|int(10) unsigned'],
            ['status' => true, 'value' => '0'],
            ['status' => false, 'exec' => true],
        ], $executed);
        expect(fn() => upgrade_widen_tree_item_id_columns())->toThrow(function (RuntimeException $error): void {
            expect($error->getMessage())->toContain('Column automation_tree_rules.tree_item_id could not be widened.');
        }, message: 'ALTER failure must stop the upgrade.');
    });
});

test('upgrade widens the columns on my sql and keeps every row', function (): void {
    isolated(function (): void {
        $db = database();
        foreach (OLD as $table => $ddl) {
            expect($db->exec($ddl))->not->toBeFalse($table);
        }
        expect($db->exec("INSERT INTO automation_tree_rules (id, name, tree_id, tree_item_id, leaf_type, host_grouping_type, enabled) VALUES (1, 'Rule', 2, 16777215, 3, 1, 'on')"))->not->toBeFalse()
            ->and($db->exec("INSERT INTO reports_items (id, report_id, item_type, tree_id, branch_id) VALUES (1, 5, 2, 2, 4294967295)"))->not->toBeFalse()
            ->and($db->exec('INSERT INTO settings_tree (user_id, graph_tree_item_id, status) VALUES (7, 4294967295, 1)'))->not->toBeFalse();

        upgrade_to_1_2_44();

        expect($GLOBALS['forward_schema_status'])->not->toContain(DB_STATUS_ERROR);
        foreach (array_keys(COLUMNS) as $table) {
            expect(type($table))->toMatch('/^bigint(\(20\))? unsigned$/', $table);
        }
        expect($db->exec("INSERT INTO automation_tree_rules (name, tree_id, tree_item_id, leaf_type, host_grouping_type, enabled) VALUES ('Wide', 2, 5000000000, 3, 1, 'on')"))->not->toBeFalse()
            ->and((string) $db->query("SELECT tree_item_id FROM automation_tree_rules WHERE name = 'Wide'")->fetchColumn())->toBe('5000000000')
            ->and($db->exec('INSERT INTO reports_items (report_id, item_type, tree_id, branch_id) VALUES (5, 2, 2, 5000000000)'))->not->toBeFalse()
            ->and((string) $db->query('SELECT branch_id FROM reports_items WHERE id = 2')->fetchColumn())->toBe('5000000000')
            ->and($db->exec('INSERT INTO settings_tree (user_id, graph_tree_item_id, status) VALUES (7, 5000000000, 0)'))->not->toBeFalse()
            ->and((string) $db->query('SELECT status FROM settings_tree WHERE user_id = 7 AND graph_tree_item_id = 5000000000')->fetchColumn())->toBe('0');

        $beforeCount = count($GLOBALS['forward_schema_status']);
        upgrade_to_1_2_44();
        expect(array_slice($GLOBALS['forward_schema_status'], $beforeCount))->toBe([]);
    });
});

/**
 * @param list<array{status: bool, value?: string|false, exec?: bool}> $steps
 * @param list<string> $executed
 */
function bridgePdo(array $steps, array &$executed): object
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

function type(string $table): string
{
    $statement = database()->prepare('SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
    $statement->execute([$table, COLUMNS[$table]]);

    return strtolower((string) $statement->fetchColumn());
}

function database(): PDO
{
    if (test()->db === null) {
        test()->markTestSkipped('Set KADUPUL_TEST_MYSQL_DSN to a task-owned database; the MySQL 1.2.44 check was not run.');
    }

    return test()->db;
}

function drop(): void
{
    foreach (array_keys(COLUMNS) as $table) {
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
