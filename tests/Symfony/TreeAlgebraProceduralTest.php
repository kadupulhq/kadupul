<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Graphing\Application\Command\AddTreeNode;
use Kadupul\Graphing\Application\Command\GraphCommandAccess;
use Kadupul\Graphing\Application\Command\TreeNodeCreation;
use Kadupul\Graphing\Application\Port\TreeCatalog;
use Kadupul\Graphing\Application\Port\TreeWriter;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Contract\CollectorTopology;
use Kadupul\IdentityAccess\Contract\ConsoleOperator;
use Kadupul\IdentityAccess\Contract\OperatorDatabase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class TreeAlgebraProceduralTest extends TestCase
{
    public function testAddTreeNodeRejectsOverflowedParentDigitStringBeforeCatalogLookup(): void
    {
        $operator = $this->createMock(ConsoleOperator::class);
        $operator->method('actor')->willReturn(new Actor(1, 'admin'));
        $operator->method('canManageTrees')->willReturn(true);
        $access = new GraphCommandAccess($operator, $this->createMock(CollectorTopology::class), $this->createMock(AuditTrail::class));

        $catalog = $this->createMock(TreeCatalog::class);
        $catalog->method('treeExists')->willReturn(true);
        $catalog->expects(self::never())->method('findItem');

        $writer = $this->createMock(TreeWriter::class);
        $writer->expects(self::never())->method('createNode');

        $command = new AddTreeNode($access, $catalog, $writer);
        $result = $command(false, 'admin', 'header', 'manual', '1', '999999999999999999999999', 'Overflow', '0', '0', '0', '1');

        self::assertSame(TreeNodeCreation::BAD_PARENT, $result->status);
        self::assertSame(OperatorDatabase::Local, $result->database);
    }

    public function testProceduralTreeSortingOrphanCompactionCycleGuardsAndAutomationIsolation(): void
    {
        $root = dirname(__DIR__, 2);
        require_once $root . '/include/global_constants.php';
        require_once $root . '/tests/Helpers/PhpSource.php';

        $db = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $db->exec("CREATE TABLE graph_tree (id INTEGER PRIMARY KEY, name TEXT, enabled TEXT DEFAULT 'on', sort_type INTEGER DEFAULT 2, sequence INTEGER DEFAULT 1)");
        $db->exec("CREATE TABLE graph_tree_items (id INTEGER PRIMARY KEY AUTOINCREMENT, graph_tree_id INTEGER, parent INTEGER DEFAULT 0, position INTEGER DEFAULT 0,
            title TEXT DEFAULT '', local_graph_id INTEGER DEFAULT 0, host_id INTEGER DEFAULT 0, site_id INTEGER DEFAULT 0,
            host_grouping_type INTEGER DEFAULT 1, sort_children_type INTEGER DEFAULT 0)");
        $db->exec('CREATE TABLE sites (id INTEGER PRIMARY KEY, name TEXT)');
        $db->exec('CREATE TABLE host (id INTEGER PRIMARY KEY, description TEXT, site_id INTEGER DEFAULT 0)');
        $db->exec('CREATE TABLE graph_templates_graph (local_graph_id INTEGER PRIMARY KEY, title_cache TEXT)');
        $db->exec('CREATE TABLE settings_tree (user_id INTEGER, graph_tree_item_id INTEGER, status INTEGER, PRIMARY KEY (user_id, graph_tree_item_id))');
        $db->exec('CREATE TABLE automation_tree_rules (id INTEGER PRIMARY KEY, name TEXT, tree_id INTEGER, tree_item_id INTEGER, leaf_type INTEGER, host_grouping_type INTEGER, enabled TEXT)');

        $GLOBALS['proc_tree_db'] = $db;
        $GLOBALS['proc_tree_req'] = [];
        $GLOBALS['current_user'] = ['graph_settings' => 'on'];
        $_SESSION = ['sess_user_id' => 7];

        eval(<<<'PHP'
namespace TreeProceduralHarness;

function db_fetch_cell_prepared(string $sql, array $params = []): mixed {
    $s = $GLOBALS['proc_tree_db']->prepare(str_replace(' FOR UPDATE', '', $sql));
    $s->execute($params);
    return $s->fetchColumn();
}
function db_fetch_cell(string $sql): mixed { return db_fetch_cell_prepared($sql); }
function db_fetch_row_prepared(string $sql, array $params = []): array {
    $s = $GLOBALS['proc_tree_db']->prepare(str_replace(' FOR UPDATE', '', $sql));
    $s->execute($params);
    return $s->fetch(\PDO::FETCH_ASSOC) ?: [];
}
function db_fetch_assoc_prepared(string $sql, array $params = []): array {
    $s = $GLOBALS['proc_tree_db']->prepare(str_replace(' FOR UPDATE', '', $sql));
    $s->execute($params);
    return $s->fetchAll(\PDO::FETCH_ASSOC);
}
function db_fetch_assoc(string $sql): array { return db_fetch_assoc_prepared($sql); }
function db_execute_prepared(string $sql, array $params = []): bool {
    return $GLOBALS['proc_tree_db']->prepare($sql)->execute($params);
}
function array_rekey(array $rows, string $key, string $value): array {
    $out = [];
    foreach ($rows as $row) {
        $out[$row[$key]] = $row[$value];
    }
    return $out;
}
function cacti_sizeof(mixed $v): int { return is_array($v) ? count($v) : 0; }
function cacti_log(mixed ...$args): void {}
function html_escape(string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }
function isset_request_var(string $k): bool { return array_key_exists($k, $GLOBALS['proc_tree_req']); }
function get_nfilter_request_var(string $k): mixed { return $GLOBALS['proc_tree_req'][$k] ?? null; }
function is_tree_allowed(int $id, int $user = 0, bool $enabledOnly = false): bool { return $id === 1; }
function get_simple_graph_perms(int $u): bool { return false; }
function get_allowed_graphs(string $where): array { return []; }
function get_allowed_devices(string $where, string $order, string $limit, int &$total): array { return []; }
function reports_tree_has_graphs(mixed ...$args): bool { return false; }
function reports_expand_tree(mixed ...$args): string { return ''; }
function automation_function_with_pid(string $fn): string { return $fn; }
function get_matching_hosts(array $rule, int $type, string $where): array { return [['id' => 5]]; }
function get_matching_graphs(array $rule, int $type, string $where): array { return [['id' => 9]]; }
function create_all_header_nodes(int $id, array $rule): int|false {
    return (int) $rule['tree_id'] === 999 ? false : (int) $rule['tree_item_id'];
}
function create_device_node(int $hostId, int $parent, array $rule): int {
    $GLOBALS['proc_tree_db']->prepare('INSERT INTO graph_tree_items (graph_tree_id, parent, host_id) VALUES (?, ?, ?)')->execute([$rule['tree_id'], $parent, $hostId]);
    return (int) $GLOBALS['proc_tree_db']->lastInsertId();
}
function create_graph_node(int $graphId, int $parent, array $rule): int {
    $GLOBALS['proc_tree_db']->prepare('INSERT INTO graph_tree_items (graph_tree_id, parent, local_graph_id) VALUES (?, ?, ?)')->execute([$rule['tree_id'], $parent, $graphId]);
    return (int) $GLOBALS['proc_tree_db']->lastInsertId();
}
PHP);

        $extract = [
            'lib/api_tree.php' => ['api_tree_get_branch_ordering', 'api_tree_order_elements', 'api_tree_store_order', 'api_tree_sort_branch', 'api_tree_sort_recursive', 'api_tree_leaves_exist', 'api_tree_parse_node_data'],
            'lib/html_tree.php' => ['process_tree_settings', 'grow_dropdown_tree'],
            'lib/auth.php' => ['is_tree_branch_empty'],
            'lib/reports.php' => ['expand_branch'],
            'lib/api_automation.php' => ['automation_execute_device_create_tree', 'automation_execute_graph_create_tree'],
        ];
        foreach ($extract as $file => $names) {
            $source = (string) file_get_contents($root . '/' . $file);
            foreach ($names as $fn) {
                eval('namespace TreeProceduralHarness; ' . test_php_function_source($source, $fn)); // nosemgrep: php.lang.security.eval-use.eval-use
            }
        }

        // 1. api_tree_sort_recursive from root (0) sorts root headers AND orphaned site/host/graph leaves without skipping them.
        $db->exec("INSERT INTO graph_tree VALUES (1, 'Primary', 'on', 2, 1)");
        $db->exec("INSERT INTO sites VALUES (1, 'Berlin')");
        $db->exec("INSERT INTO graph_tree_items (id, graph_tree_id, parent, position, title, site_id, host_id, local_graph_id, sort_children_type) VALUES
            (1, 1, 0, 10, 'Zulu', 0, 0, 0, 0),
            (2, 1, 0, 20, 'Alpha', 0, 0, 0, 0),
            (3, 1, 0, 30, '', 999, 0, 0, 0),
            (4, 1, 0, 40, '', 1, 0, 0, 0),
            (5, 1, 0, 50, '', 0, 999, 0, 0),
            (6, 1, 0, 60, '', 0, 0, 999, 0)");

        \TreeProceduralHarness\api_tree_sort_recursive(0, 1);
        $positions = $db->query('SELECT id, position FROM graph_tree_items WHERE graph_tree_id = 1 ORDER BY position')->fetchAll(\PDO::FETCH_KEY_PAIR);
        // Alpha (2) -> 1, Zulu (1) -> 2, Orphan site '' (3) -> 3, Berlin site (4) -> 4, Orphan host (5) -> 5, Orphan graph (6) -> 6.
        self::assertSame([2 => 1, 1 => 2, 3 => 3, 4 => 4, 5 => 5, 6 => 6], array_map('intval', $positions));

        // 2. Cycle guards terminate cleanly across ordering, dropdowns, emptiness checks and report expansion.
        $db->exec("INSERT INTO graph_tree VALUES (2, 'Cyclic', 'on', 2, 2)");
        $db->exec("INSERT INTO graph_tree_items (id, graph_tree_id, parent, position, title, sort_children_type) VALUES
            (20, 2, 21, 1, 'Cycle A', 0),
            (21, 2, 20, 1, 'Cycle B', 0)");
        self::assertSame(1, \TreeProceduralHarness\api_tree_get_branch_ordering(20));
        self::assertTrue(\TreeProceduralHarness\is_tree_branch_empty(2, 20));
        $report = ['user_id' => 7];
        $reportItem = ['tree_id' => 2, 'graph_name_regexp' => ''];
        self::assertSame('', \TreeProceduralHarness\expand_branch($report, $reportItem, 20, 1, true));

        ob_start();
        \TreeProceduralHarness\grow_dropdown_tree(1, 0, 'parent_id', '');
        $dropdown = (string) ob_get_clean();
        // Dropdown includes only titled headers Alpha and Zulu, excluding site/host/graph rows.
        self::assertStringContainsString('Alpha', $dropdown);
        self::assertStringContainsString('Zulu', $dropdown);
        self::assertStringNotContainsString("value='4'", $dropdown);

        // 3. process_tree_settings rejects invalid/missing/foreign branch_id and persists valid branch_id.
        foreach ([['hide' => '1'], ['hide' => '1', 'branch_id' => '0'], ['hide' => '1', 'branch_id' => 'bad'], ['hide' => '1', 'branch_id' => '20']] as $badReq) {
            $GLOBALS['proc_tree_req'] = $badReq;
            \TreeProceduralHarness\process_tree_settings();
        }
        self::assertSame(0, (int) $db->query('SELECT COUNT(*) FROM settings_tree')->fetchColumn());

        $GLOBALS['proc_tree_req'] = ['hide' => '1', 'branch_id' => '2'];
        \TreeProceduralHarness\process_tree_settings();
        self::assertSame('1', (string) $db->query('SELECT status FROM settings_tree WHERE user_id = 7 AND graph_tree_item_id = 2')->fetchColumn());

        // 4. Tree automation rules isolate per-rule failures so subsequent active rules still execute.
        $db->exec("INSERT INTO automation_tree_rules VALUES
            (1, 'Broken Device Rule', 999, 0, 3, 1, 'on'),
            (2, 'Healthy Device Rule', 1, 2, 3, 1, 'on'),
            (3, 'Broken Graph Rule', 999, 0, 2, 1, 'on'),
            (4, 'Healthy Graph Rule', 1, 2, 2, 1, 'on')");

        self::assertFalse(\TreeProceduralHarness\automation_execute_device_create_tree(5));
        self::assertSame(1, (int) $db->query('SELECT COUNT(*) FROM graph_tree_items WHERE graph_tree_id = 1 AND parent = 2 AND host_id = 5')->fetchColumn());

        self::assertFalse(\TreeProceduralHarness\automation_execute_graph_create_tree(9));
        self::assertSame(1, (int) $db->query('SELECT COUNT(*) FROM graph_tree_items WHERE graph_tree_id = 1 AND parent = 2 AND local_graph_id = 9')->fetchColumn());
    }
}
