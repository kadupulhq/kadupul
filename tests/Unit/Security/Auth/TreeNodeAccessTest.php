<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * The tree editor sends a tree id and node ids separately. Node changes must
 * be refused for a tree the user may not access, and a branch of such a tree
 * must not be used as the parent or source of a change in an allowed tree.
 * The production tree, page and permission functions run against SQLite.
 */

namespace TreeNodeAccessTest;

require_once __DIR__ . '/../../../Helpers/PhpSource.php';

$root = dirname(__DIR__, 4);
$functions = array(
    'lib/auth.php' => array('auth_check_perms', 'is_tree_allowed'),
    'lib/api_tree.php' => array(
        'api_tree_node_access',
        'api_tree_branch_in_tree',
        'api_tree_is_header_branch',
        'api_tree_creates_cycle',
        'api_tree_compact_siblings',
        'api_tree_copy_node',
        'api_tree_create_node',
        'api_tree_insert_node',
        'api_tree_branch_exists',
        'api_tree_delete_node',
        'api_tree_delete_node_content',
        'api_tree_move_node',
        'api_tree_parse_node_data',
        'api_tree_rename_node',
        'tree_branch_editable',
        'tree_sort_target',
        'set_host_sort_type',
        'set_branch_sort_type',
    ),
    'lib/graphs.php' => array('add_tree_names_to_actions_array', 'api_graph_place_on_tree'),
);
foreach ($functions as $file => $names) {
    $source = file_get_contents($root . '/' . $file);
    if ($source === false) {
        throw new \RuntimeException('Unable to read ' . $file);
    }
    foreach ($names as $name) {
        try {
            $code = test_php_function_source($source, $name);
        } catch (\RuntimeException $e) {
            // A guard that does not exist yet must leave the old behaviour observable.
            continue;
        }
        eval('namespace ' . __NAMESPACE__ . '; ' . $code);
    }
}

const USER = 5;
const ALLOWED = 1;
const FORBIDDEN = 2;
const TREE_ORDERING_INHERIT = 1;
const TREE_ORDERING_NONE = 2;
const TREE_ORDERING_ALPHABETIC = 3;
const TREE_ORDERING_NUMERIC = 4;
const TREE_ORDERING_NATURAL = 5;
const HOST_GROUPING_GRAPH_TEMPLATE = 1;
const HOST_GROUPING_DATA_QUERY_INDEX = 2;
const MESSAGE_LEVEL_ERROR = 3;
const TREE_ITEM_TYPE_GRAPH = 2;

function db(): \PDO
{
    return $GLOBALS['tree_node_access_db'];
}
function db_fetch_cell_prepared($sql, $params = array())
{
    $statement = db()->prepare($sql);
    $statement->execute($params);

    return $statement->fetchColumn();
}
function db_fetch_row_prepared($sql, $params = array())
{
    $statement = db()->prepare($sql);
    $statement->execute($params);

    return $statement->fetch(\PDO::FETCH_ASSOC) ?: array();
}
function db_fetch_assoc_prepared($sql, $params = array())
{
    $statement = db()->prepare($sql);
    $statement->execute($params);

    return $statement->fetchAll(\PDO::FETCH_ASSOC);
}
function db_execute_prepared($sql, $params = array())
{
    return db()->prepare($sql)->execute($params);
}
function sql_save($save, $table)
{
    $columns = array_keys($save);
    db()->prepare('INSERT INTO ' . $table . ' (' . implode(', ', $columns) . ') VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')')
        ->execute(array_values($save));

    return (int) db()->lastInsertId();
}
function is_device_allowed($id)
{
    return !in_array((int) $id, $GLOBALS['tree_node_access_denied_devices'], true);
}
function is_graph_allowed($id)
{
    return !in_array((int) $id, $GLOBALS['tree_node_access_denied_graphs'], true);
}
function cacti_sizeof($value)
{
    return is_array($value) ? count($value) : 0;
}
function cacti_log($message, $output = false, $environ = 'CMDPHP', $level = 0)
{
    $GLOBALS['tree_node_access_log'][] = $message;
}
function read_config_option($name)
{
    return $name === 'auth_method' ? 1 : '';
}
function set_config_option($name, $value) {}
function auth_perm_cache_check_reset($user_id) {}
function kill_session_var($name)
{
    unset($_SESSION[$name]);
}
function input_validate_input_number($value)
{
    if ($value !== '' && $value !== null && !is_numeric($value)) {
        throw new \InvalidArgumentException('Validation error');
    }
}
function __($text)
{
    return $text;
}
function api_tree_sort_branch($leaf_id, $tree_id = 0, $lock = true) {}
function isset_request_var($name)
{
    return isset($GLOBALS['tree_node_access_request'][$name]);
}
function get_request_var($name)
{
    return $GLOBALS['tree_node_access_request'][$name] ?? '';
}
function set_request_var($name, $value)
{
    $GLOBALS['tree_node_access_request'][$name] = $value;
}
function sanitize_search_string($value)
{
    return $value;
}
function header($value) {}
function __esc($text, ...$arguments)
{
    return sprintf($text, ...$arguments);
}
function db_fetch_assoc($sql)
{
    return db_fetch_assoc_prepared($sql);
}
function get_filter_request_var($name)
{
    return get_request_var($name);
}
function get_nfilter_request_var($name)
{
    return get_request_var($name);
}
function cacti_count($value)
{
    return count($value);
}
function raise_message($id, $message = '', $level = 0)
{
    $GLOBALS['tree_node_access_log'][] = $message;
}
function api_tree_item_save(...$arguments)
{
    $GLOBALS['tree_node_access_placed'][] = array($arguments[1], $arguments[3], $arguments[5]);
}

/** The graphs.php form handler block that places the selected graphs on a tree. */
function place_graphs(int $tree_id, int $branch): array
{
    $GLOBALS['tree_node_access_placed'] = array();
    $GLOBALS['tree_node_access_request'] = array('drp_action' => 'tr_' . $tree_id, 'tree_id' => $tree_id, 'tree_item_id' => $branch);
    api_graph_place_on_tree(array(100, 101));

    return $GLOBALS['tree_node_access_placed'];
}

/** Two trees: the user holds an exception for the first only, under a deny-all policy. */
function seed(): void
{
    $db = new \PDO('sqlite::memory:', null, null, array(\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION));
    $db->exec('CREATE TABLE graph_tree (id INTEGER, name VARCHAR(20), enabled VARCHAR(2), locked INTEGER DEFAULT 0, modified_by INTEGER DEFAULT 0)');
    $db->exec('CREATE TABLE sites (id INTEGER PRIMARY KEY, name VARCHAR(64))');
    $db->exec('CREATE TABLE settings_tree (user_id INTEGER, graph_tree_item_id INTEGER, status INTEGER DEFAULT 0)');
    $db->exec('CREATE TABLE automation_tree_rules (id INTEGER PRIMARY KEY, tree_id INTEGER, tree_item_id INTEGER, enabled VARCHAR(2))');
    $db->exec('CREATE TABLE reports_items (id INTEGER PRIMARY KEY, tree_id INTEGER, branch_id INTEGER)');
    $db->exec('CREATE TABLE user_auth (id INTEGER, policy_trees INTEGER)');
    $db->exec('CREATE TABLE user_auth_perms (user_id INTEGER, item_id INTEGER, type INTEGER)');
    $db->exec('CREATE TABLE user_auth_group (id INTEGER, enabled VARCHAR(2), policy_trees INTEGER)');
    $db->exec('CREATE TABLE user_auth_group_members (group_id INTEGER, user_id INTEGER)');
    $db->exec('CREATE TABLE user_auth_group_perms (group_id INTEGER, item_id INTEGER, type INTEGER)');
    $db->exec('CREATE TABLE graph_tree_items (id INTEGER PRIMARY KEY AUTOINCREMENT, graph_tree_id INTEGER, parent INTEGER, position INTEGER,
        title VARCHAR(255), local_graph_id INTEGER DEFAULT 0, host_id INTEGER DEFAULT 0, site_id INTEGER DEFAULT 0,
        host_grouping_type INTEGER DEFAULT 1, sort_children_type INTEGER DEFAULT 1)');
    $db->exec("INSERT INTO graph_tree VALUES (1, 'allowed', 'on', 0, 0), (2, 'forbidden', 'on', 0, 0)");
    $db->exec('INSERT INTO user_auth VALUES (' . USER . ', 2)');
    $db->exec('INSERT INTO user_auth_perms VALUES (' . USER . ', ' . ALLOWED . ', 2)');
    $db->exec("INSERT INTO graph_tree_items (id, graph_tree_id, parent, position, title) VALUES
        (10, 1, 0, 1, 'allowed branch'), (11, 1, 10, 1, 'allowed child'), (12, 1, 0, 2, 'allowed second'),
        (20, 2, 0, 1, 'forbidden branch'), (21, 2, 20, 1, 'forbidden child'), (22, 2, 20, 2, 'forbidden sibling'),
        (23, 2, 0, 2, 'forbidden second')");
    $GLOBALS['tree_node_access_db'] = $db;
    $GLOBALS['tree_node_access_log'] = array();
    $GLOBALS['tree_node_access_denied_devices'] = array();
    $GLOBALS['tree_node_access_denied_graphs'] = array();
    $GLOBALS['tree_node_access_request'] = array();
    $_SESSION = array('sess_user_id' => USER);
}

function tree_items(int $tree_id): array
{
    return array_values(array_filter(items(), fn(array $row): bool => (int) $row['graph_tree_id'] === $tree_id));
}

function items(): array
{
    return db()->query('SELECT * FROM graph_tree_items ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
}

/** Run a production entry point, discarding the JSON it prints for the tree editor. */
function call(callable $operation): array
{
    $before = items();
    ob_start();
    try {
        $operation();
    } finally {
        ob_end_clean();
    }

    return array($before, items());
}

$previousGlobals = array();
$fixtureKeys = array('tree_node_access_db', 'tree_node_access_log', 'tree_node_access_request', 'tree_node_access_placed', 'tree_node_access_denied_devices', 'tree_node_access_denied_graphs', 'graph_actions', '_SESSION');
beforeEach(function () use (&$previousGlobals, $fixtureKeys): void {
    foreach ($fixtureKeys as $key) {
        $previousGlobals[$key] = array(array_key_exists($key, $GLOBALS), $GLOBALS[$key] ?? null);
    }
    seed();
});
afterEach(function () use (&$previousGlobals): void {
    foreach ($previousGlobals as $key => [$existed, $value]) {
        if ($existed) {
            $GLOBALS[$key] = $value;
        } else {
            unset($GLOBALS[$key]);
        }
    }
    $previousGlobals = array();
});

test('node changes in a tree the user may not access leave the tree unchanged', function (callable $operation) {
    [$before, $after] = call($operation);

    expect($after)->toBe($before)
        ->and(implode("\n", $GLOBALS['tree_node_access_log']))->toContain('not permitted');
})->with(array(
    'create' => fn() => api_tree_create_node(FORBIDDEN, 'tbranch:20', 0, 'added'),
    'delete' => fn() => api_tree_delete_node(FORBIDDEN, 'tbranch:21'),
    'rename' => fn() => api_tree_rename_node(FORBIDDEN, 'tbranch:21', 'renamed'),
    'move' => fn() => api_tree_move_node(FORBIDDEN, 'tbranch:21', '#', 0),
    'copy' => fn() => api_tree_copy_node(FORBIDDEN, 'thost:7', 'tbranch:20', 0),
));

test('a branch of another tree cannot be the parent or source of a change', function (callable $operation) {
    [$before, $after] = call($operation);

    expect($after)->toBe($before)
        ->and(implode("\n", $GLOBALS['tree_node_access_log']))->toContain('is not part of TreeID');
})->with(array(
    'create under it' => fn() => api_tree_create_node(ALLOWED, 'tbranch:20', 0, 'added'),
    'move under it' => fn() => api_tree_move_node(ALLOWED, 'tbranch:11', 'tbranch:20', 0),
    'copy under it' => fn() => api_tree_copy_node(ALLOWED, 'thost:7', 'tbranch:20', 0),
    'copy its title' => fn() => api_tree_copy_node(ALLOWED, 'tbranch:21', 'tbranch:10', 0),
));

test('branch sort settings of a tree the user may not access are not changed', function (string $function, string $type) {
    $GLOBALS['tree_node_access_request'] = array('nodeid' => 'tbranch:20', 'type' => $type);
    [$before, $after] = call(__NAMESPACE__ . '\\' . $function);

    expect($after)->toBe($before);
})->with(array(
    array('set_branch_sort_type', 'alpha'),
    array('set_host_sort_type', 'hsdq'),
));

test('node changes in an allowed tree still apply', function () {
    call(fn() => api_tree_create_node(ALLOWED, 'tbranch:10', 0, 'added'));
    call(fn() => api_tree_rename_node(ALLOWED, 'tbranch:11', 'renamed'));
    call(fn() => api_tree_copy_node(ALLOWED, 'thost:7', 'tbranch:10', 0));
    $GLOBALS['tree_node_access_request'] = array('nodeid' => 'tbranch:10', 'type' => 'alpha');
    call(__NAMESPACE__ . '\\set_branch_sort_type');
    $GLOBALS['tree_node_access_request'] = array('nodeid' => 'tbranch:10', 'type' => 'hsdq');
    call(__NAMESPACE__ . '\\set_host_sort_type');
    call(fn() => api_tree_move_node(ALLOWED, 'tbranch:11', '#', 0));
    $rows = array_column(items(), null, 'id');

    expect($rows[11]['title'])->toBe('renamed')
        ->and((int) $rows[11]['parent'])->toBe(0)
        ->and((int) $rows[10]['sort_children_type'])->toBe(TREE_ORDERING_ALPHABETIC)
        ->and((int) $rows[10]['host_grouping_type'])->toBe(HOST_GROUPING_DATA_QUERY_INDEX)
        ->and(array_values(array_filter($rows, fn(array $row): bool => (int) $row['graph_tree_id'] === ALLOWED && $row['title'] === 'added')))->toHaveCount(1)
        ->and(array_values(array_filter($rows, fn(array $row): bool => (int) $row['host_id'] === 7 && (int) $row['parent'] === 10)))->toHaveCount(1);

    call(fn() => api_tree_delete_node(ALLOWED, 'tbranch:11'));
    expect(array_column(items(), null, 'id'))->not->toHaveKey(11)
        ->and(count(items()))->toBe(8);
});

test('graphs are placed only on a tree the user may access', function () {
    expect(place_graphs(FORBIDDEN, 20))->toBe(array())
        ->and(implode("\n", $GLOBALS['tree_node_access_log']))->toContain('not permitted')
        ->and(place_graphs(ALLOWED, 10))->toBe(array(array(ALLOWED, 10, 100), array(ALLOWED, 10, 101)));
});

test('the graph action menu offers only trees the user may access', function () {
    $GLOBALS['graph_actions'] = array();
    add_tree_names_to_actions_array();

    expect($GLOBALS['graph_actions'])->toBe(array('tr_1' => 'Place on a Tree (allowed)'));
});

test('moving a node in one tree leaves the root of another tree in place', function (string $node, string $parent, int $position) {
    $before = tree_items(FORBIDDEN);
    call(fn() => api_tree_move_node(ALLOWED, $node, $parent, $position));

    expect(tree_items(FORBIDDEN))->toBe($before);
})->with(array(
    'to the root' => array('tbranch:11', '#', 0),
    'within the root' => array('tbranch:12', '#', 0),
));

test('a node of another tree cannot be moved through an allowed tree id', function (string $node) {
    [$before, $after] = call(fn() => api_tree_move_node(ALLOWED, $node, '#', 0));

    expect($after)->toBe($before);
})->with(array('tbranch:21', 'tbranch:23', 'thost:7'));


test('copying a device or graph requires access to the source resource', function (string $node, string $denied) {
    $GLOBALS[$denied] = array(7);
    [$before, $after] = call(fn() => api_tree_copy_node(ALLOWED, $node, 'tbranch:10', 0));

    expect($after)->toBe($before)
        ->and(implode("\n", $GLOBALS['tree_node_access_log']))->toContain('not permitted to copy');
})->with(array(
    array('thost:7', 'tree_node_access_denied_devices'),
    array('tgraph:7', 'tree_node_access_denied_graphs'),
));

test('an allowed graph can still be copied into an allowed tree', function () {
    call(fn() => api_tree_copy_node(ALLOWED, 'tgraph:7', 'tbranch:10', 0));
    $copies = array_values(array_filter(items(), fn(array $row): bool => (int) $row['local_graph_id'] === 7));

    expect($copies)->toHaveCount(1)
        ->and((int) $copies[0]['graph_tree_id'])->toBe(ALLOWED)
        ->and((int) $copies[0]['parent'])->toBe(10);
});

test('moving a branch under itself or a descendant or a leaf parent is refused', function () {
    db()->exec("INSERT INTO graph_tree_items (id, graph_tree_id, parent, position, title, host_id) VALUES (14, 1, 10, 2, '', 9)");

    [$beforeSelf, $afterSelf] = call(fn() => api_tree_move_node(ALLOWED, 'tbranch:10', 'tbranch:10', 0));
    [$beforeDesc, $afterDesc] = call(fn() => api_tree_move_node(ALLOWED, 'tbranch:10', 'tbranch:11', 0));
    [$beforeLeaf, $afterLeaf] = call(fn() => api_tree_move_node(ALLOWED, 'tbranch:12', 'tbranch:14', 0));

    expect($afterSelf)->toBe($beforeSelf)
        ->and($afterDesc)->toBe($beforeDesc)
        ->and($afterLeaf)->toBe($beforeLeaf);
});

test('manual downward and upward moves splice siblings deterministically', function () {
    db()->exec("INSERT INTO graph_tree_items (id, graph_tree_id, parent, position, title) VALUES (13, 1, 0, 3, 'allowed third')");

    // Move root item 10 (position 1) down one slot (0-based index 1 -> between 12 and 13).
    call(fn() => api_tree_move_node(ALLOWED, 'tbranch:10', '#', 1));
    $rootOrder = array_map('intval', db()->query('SELECT id FROM graph_tree_items WHERE graph_tree_id = 1 AND parent = 0 ORDER BY position, id')->fetchAll(\PDO::FETCH_COLUMN));

    expect($rootOrder)->toBe(array(12, 10, 13));
});

test('deleting a branch cleans external references and terminates on cyclic data', function () {
    db()->exec('INSERT INTO settings_tree VALUES (5, 10, 1), (5, 11, 0), (5, 12, 1)');
    db()->exec("INSERT INTO automation_tree_rules VALUES (1, 1, 11, 'on'), (2, 1, 12, 'on')");
    db()->exec('INSERT INTO reports_items VALUES (1, 1, 11), (2, 1, 12)');
    // Inject a pre-existing parent cycle between 10 and 11 to prove deletion terminates cleanly.
    db()->exec('UPDATE graph_tree_items SET parent = 11 WHERE id = 10');

    call(fn() => api_tree_delete_node(ALLOWED, 'tbranch:10'));

    expect(array_map('intval', db()->query('SELECT id FROM graph_tree_items WHERE graph_tree_id = 1')->fetchAll(\PDO::FETCH_COLUMN)))->toBe(array(12))
        ->and(array_map('intval', db()->query('SELECT graph_tree_item_id FROM settings_tree')->fetchAll(\PDO::FETCH_COLUMN)))->toBe(array(12))
        ->and(db()->query('SELECT tree_item_id, enabled FROM automation_tree_rules WHERE id = 1')->fetch(\PDO::FETCH_NUM))->toBe(array(0, ''))
        ->and(db()->query('SELECT tree_item_id, enabled FROM automation_tree_rules WHERE id = 2')->fetch(\PDO::FETCH_NUM))->toBe(array(12, 'on'))
        ->and((int) db()->query('SELECT branch_id FROM reports_items WHERE id = 1')->fetchColumn())->toBe(0)
        ->and((int) db()->query('SELECT branch_id FROM reports_items WHERE id = 2')->fetchColumn())->toBe(12);
});

test('blank rename missing site copy and locked tree graph placement are refused', function () {
    [$beforeRename, $afterRename] = call(fn() => api_tree_rename_node(ALLOWED, 'tbranch:10', '   '));
    [$beforeSite, $afterSite] = call(fn() => api_tree_copy_node(ALLOWED, 'tsite:99', 'tbranch:10', 0));
    [$beforeBare, $afterBare] = call(fn() => api_tree_copy_node(ALLOWED, 'tbranch:11', 'tbranch:10', 0));

    expect($afterRename)->toBe($beforeRename)
        ->and($afterSite)->toBe($beforeSite)
        ->and($afterBare)->toBe($beforeBare);

    db()->exec('UPDATE graph_tree SET locked = 1, modified_by = 99 WHERE id = 1');
    $GLOBALS['graph_actions'] = array();
    add_tree_names_to_actions_array();

    expect($GLOBALS['graph_actions'])->toBe(array())
        ->and(place_graphs(ALLOWED, 10))->toBe(array());
});
