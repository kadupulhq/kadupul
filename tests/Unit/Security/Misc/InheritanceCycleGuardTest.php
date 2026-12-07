<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/*
 * A CDEF or VDEF can include another one, and a tree branch can be moved under
 * another branch. A loop in either must not make graph rendering, template
 * export or a tree walk run without end, and moving a branch under itself or
 * its own descendant must be refused. The production functions run in a child
 * process against in-memory rows, with a small memory limit so a runaway
 * recursion fails fast.
 */

require_once dirname(__DIR__, 3) . '/Helpers/PhpSource.php';

function cycle_guard_run(string $program, array $scenario) : array {
	$process = proc_open(
		array(PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'memory_limit=64M', '-r', '$scenario = json_decode($argv[1], true);' . $program, json_encode($scenario)),
		array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')),
		$pipes
	);

	if (!is_resource($process)) {
		throw new RuntimeException('unable to start the PHP child process');
	}

	$out = stream_get_contents($pipes[1]);
	$err = stream_get_contents($pipes[2]);

	fclose($pipes[1]);
	fclose($pipes[2]);

	return array(proc_close($process), json_decode((string) $out, true), $err);
}

function cycle_guard_function(string $file, string $name) : string {
	return test_php_function_source(file_get_contents(dirname(__DIR__, 4) . '/' . $file), $name) . "\n";
}

/* cdef_items/vdef_items rows as id => list of [type, value] */
function cycle_guard_def_program(string $kind) : string {
	$source = file_get_contents(dirname(__DIR__, 4) . '/lib/' . $kind . '.php');

	return cycle_guard_function('lib/' . $kind . '.php', 'get_' . $kind)
		. (strpos($source, 'function get_' . $kind . '_resolve(') !== false ? cycle_guard_function('lib/' . $kind . '.php', 'get_' . $kind . '_resolve') : '')
		. 'function cacti_log($m) { $GLOBALS["logged"][] = $m; }'
		. 'function cacti_sizeof($a) { return is_array($a) ? count($a) : 0; }'
		. 'function get_' . $kind . '_item_name($id) { return $GLOBALS["names"][$id]; }'
		. 'function db_fetch_assoc_prepared($sql, $params) {'
		. '  $rows = array();'
		. '  foreach ($GLOBALS["scenario"]["items"][$params[0]] ?? array() as $item) {'
		. '    $id = count($GLOBALS["names"]);'
		. '    $GLOBALS["names"][$id] = $item[1];'
		. '    $rows[] = array("id" => $id, "type" => $item[0], "value" => $item[1]);'
		. '  }'
		. '  return $rows;'
		. '}'
		. '$GLOBALS["names"] = array(); $GLOBALS["logged"] = array();'
		. 'echo json_encode(array("text" => get_' . $kind . '($scenario["start"]), "logged" => $GLOBALS["logged"]));';
}

test('a CDEF that includes itself through another resolves instead of recursing', function () {
	list($exit, $result, $err) = cycle_guard_run(cycle_guard_def_program('cdef'), array(
		'start' => 1,
		'items' => array(1 => array(array(4, 'a'), array(5, 2)), 2 => array(array(4, 'b'), array(5, 1))),
	));

	expect($exit)->toBe(0, $err)
		->and($result['text'])->toBe('a,b,')
		->and($result['logged'])->toBe(array('ERROR: CDEF 1 includes itself'));
});

test('a CDEF included twice without a loop resolves both times', function () {
	list($exit, $result, $err) = cycle_guard_run(cycle_guard_def_program('cdef'), array(
		'start' => 1,
		'items' => array(1 => array(array(5, 2), array(5, 2)), 2 => array(array(4, 'x'))),
	));

	expect($exit)->toBe(0, $err)
		->and($result['text'])->toBe('x,x')
		->and($result['logged'])->toBe(array());
});

test('a VDEF that includes itself resolves instead of recursing', function () {
	list($exit, $result, $err) = cycle_guard_run(cycle_guard_def_program('vdef'), array(
		'start' => 7,
		'items' => array(7 => array(array(4, 'v'), array(5, 7))),
	));

	expect($exit)->toBe(0, $err)
		->and($result['text'])->toBe('v,')
		->and($result['logged'])->toBe(array('ERROR: VDEF 7 includes itself'));
});

test('template export follows inherited CDEFs to the end of a loop', function () {
	$program = cycle_guard_function('lib/export.php', 'resolve_dependencies')
		. cycle_guard_function('lib/database.php', 'array_to_sql_or')
		. cycle_guard_function('lib/functions.php', 'array_rekey')
		/* PDO::quote() takes a string, as db_qstr() passes it on */
		. 'function db_qstr(string $s) { return "\'" . $s . "\'"; }'
		. 'function cacti_sizeof($a) { return is_array($a) ? count($a) : 0; }'
		. 'function db_fetch_row_prepared($sql, $params = array()) { return array(); }'
		. 'function api_plugin_hook_function($name, $data) { return $data; }'
		. 'function db_fetch_assoc_prepared($sql, $params = array()) {'
		. '  return strpos($sql, "SELECT cdef_id") !== false ? array(array("cdef_id" => 1)) : array();'
		. '}'
		. 'function db_fetch_assoc($sql) {'
		. '  $GLOBALS["queries"]++;'
		. '  if ($GLOBALS["queries"] > 20) { exit(3); }'
		. '  preg_match("/IN\\((.*)\\)\\)/", $sql, $m);'
		. '  $rows = array();'
		. '  foreach (explode(",", $m[1]) as $id) {'
		. '    foreach ($GLOBALS["scenario"]["inherits"][trim($id, "\'")] ?? array() as $child) { $rows[] = array("cdef_id" => $child); }'
		. '  }'
		. '  return $rows;'
		. '}'
		. '$GLOBALS["queries"] = 0;'
		. '$deps = resolve_dependencies("graph_template", 10, array());'
		. 'echo json_encode(array_map("strval", array_keys($deps["cdef"] ?? array())));';

	list($exit, $result, $err) = cycle_guard_run($program, array('inherits' => array(1 => array(2), 2 => array(1, 3), 3 => array(2))));

	expect($exit)->toBe(0, $err);

	sort($result);

	expect($result)->toBe(array('1', '2', '3'));
});

function cycle_guard_move(array $parents, int $node, string $new_parent) : array {
	$program = cycle_guard_function('lib/api_tree.php', 'api_tree_move_node')
		. (strpos(file_get_contents(dirname(__DIR__, 4) . '/lib/api_tree.php'), 'function api_tree_leaf_is_within(') !== false ? cycle_guard_function('lib/api_tree.php', 'api_tree_leaf_is_within') : '')
		. cycle_guard_function('lib/api_tree.php', 'api_tree_leaf_in_tree')
		. 'function input_validate_input_number($v) {}'
		. 'function is_tree_allowed($id) { return true; }'
		. 'function cacti_log($m) { $GLOBALS["logged"][] = $m; }'
		. 'function cacti_sizeof($a) { return is_array($a) ? count($a) : 0; }'
		. 'function api_tree_parse_node_data($node) {'
		. '  $id = (int) substr($node, strrpos($node, "-") + 1);'
		. '  return array("leaf_id" => $id, "parent" => $GLOBALS["scenario"]["parents"][$id] ?? 0);'
		. '}'
		. 'function api_tree_sort_branch($leaf, $tree, $lock = true) {}'
		. 'function set_config_option($n, $v) {}'
		. 'function api_tree_get_lock($n, $t) { return true; }'
		. 'function api_tree_release_lock($n) {}'
		. 'function db_fetch_cell_prepared($sql, $params) {'
		. '  $id = $params[0];'
		. '  if (!array_key_exists($id, $GLOBALS["scenario"]["parents"])) { return false; }'
		. '  return strpos($sql, "SELECT parent") !== false ? $GLOBALS["scenario"]["parents"][$id] : $id;'
		. '}'
		. 'function db_fetch_assoc_prepared($sql, $params = array()) { return array(); }'
		. 'function db_fetch_row_prepared($sql, $params = array()) { return array(); }'
		. 'function db_execute_prepared($sql, $params = array()) { if (strpos($sql, "SET parent") !== false) { $GLOBALS["moved"] = true; } return true; }'
		. '$GLOBALS["moved"] = false; $GLOBALS["logged"] = array();'
		. 'api_tree_move_node(1, "tbranch-" . $scenario["node"], $scenario["new_parent"], 0);'
		. 'echo json_encode(array("moved" => $GLOBALS["moved"]));';

	list($exit, $result, $err) = cycle_guard_run($program, array('parents' => $parents, 'node' => $node, 'new_parent' => $new_parent));

	expect($exit)->toBe(0, $err);

	return $result;
}

test('a branch can not be moved under itself or its own descendant', function () {
	/* 5 is the root branch, 6 is under 5, and 7 is under 6 */
	$parents = array(5 => 0, 6 => 5, 7 => 6);

	expect(cycle_guard_move($parents, 5, 'tbranch-5')['moved'])->toBeFalse()
		->and(cycle_guard_move($parents, 5, 'tbranch-7')['moved'])->toBeFalse()
		->and(cycle_guard_move($parents, 6, 'tbranch-7')['moved'])->toBeFalse();
});

test('a branch still moves to another branch or to the root', function () {
	$parents = array(5 => 0, 6 => 5, 7 => 6, 8 => 0);

	expect(cycle_guard_move($parents, 7, 'tbranch-8')['moved'])->toBeTrue()
		->and(cycle_guard_move($parents, 6, '#')['moved'])->toBeTrue()
		->and(cycle_guard_move($parents, 8, 'tbranch-7')['moved'])->toBeTrue();
});
