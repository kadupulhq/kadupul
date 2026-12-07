<?php

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * The new graph save uses posted field names as column names. Only the fields
 * the creation form offers for the chosen templates may pass: template fields
 * whose t_ flag is on, and graph item columns reached through one of the
 * template's graph template inputs.
 */

require_once dirname(__DIR__, 2) . '/Helpers/PhpSource.php';

function new_graph_form_values_run(string $program): string
{
	$root = dirname(__DIR__, 2);
	$prelude = 'require ' . var_export($root . '/Helpers/PhpSource.php', true) . ';'
		. '$lib = ' . var_export(dirname($root) . '/lib', true) . ';'
		. 'foreach (array("template.php" => array("create_save_graph", "create_save_graph_form_values"), "graph_template_input.php" => array("graph_template_input_column_is_allowed")) as $file => $functions) {'
		. ' foreach ($functions as $function) { eval(test_php_function_source(file_get_contents($lib . "/" . $file), $function)); } }';
	$process = proc_open(array(PHP_BINARY, '-d', 'display_errors=stderr', '-r', $prelude . $program), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
	if (!is_resource($process)) {
		throw new RuntimeException('Cannot start the graph form fixture');
	}
	$out = stream_get_contents($pipes[1]);
	$err = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	expect(proc_close($process))->toBe(0, $err . $out)->and($err)->toBe('');

	return (string) $out;
}

test('the new graph save passes on only the fields its form offers', function () {
	$program = <<<'PROBE'
// Graph template 5 offers its title; data template 9 its name; template RRD 31 its maximum.
function db_fetch_row_prepared($sql, $params) {
	if (strpos($sql, 'graph_templates_graph') !== false) { return array('t_title' => 'on', 't_height' => ''); }
	if (strpos($sql, 'data_template_data') !== false) { return array('t_name' => 'on', 'data_source_path' => '', 't_rrd_step' => ''); }
	return array('t_rrd_maximum' => 'on', 't_rrd_minimum' => '');
}
// Item 21 is reached through a color input, and a stored input names a column no item has.
function db_fetch_cell_prepared($sql, $params) { return in_array($params, array(array(5, 21, 'color_id'), array(5, 21, 'unknown_column')), true) ? 1 : 0; }
function input_validate_input_number($value) {}
function test_data_sources($template, $host, $query, $index, $params = array()) { return true; }
function create_complete_graph_from_template($template, $host, $query, $params) { echo json_encode($params); return false; }
function debug_log_insert(...$args) {}
function __esc($value, ...$args) { return vsprintf($value, $args); }
create_save_graph(3, 'cg', 5, array(), array('cg' => array(5 => array(
	'graph_template' => array('title' => 'Offered', 'height' => '120', 'local_graph_id' => '1'),
	'graph_template_item' => array(21 => array('color_id' => '7', 'text_format' => 'x', 'unknown_column' => 'x')),
	'data_template' => array(9 => array('name' => 'Offered', 'data_source_path' => 'x', 'rrd_step' => '1', 'local_data_id' => '1')),
	'data_template_item' => array(31 => array('rrd_maximum' => '100', 'rrd_minimum' => '1', 'local_data_id' => '1')),
	'custom_data' => array(9 => array(4 => 'kept')),
))));
PROBE;

	expect(json_decode(new_graph_form_values_run($program), true, 512, JSON_THROW_ON_ERROR))->toBe(array(5 => array(
		'graph_template' => array('title' => 'Offered'),
		'graph_template_item' => array(21 => array('color_id' => '7')),
		'data_template' => array(9 => array('name' => 'Offered')),
		'data_template_item' => array(31 => array('rrd_maximum' => '100')),
		'custom_data' => array(9 => array(4 => 'kept')),
	)));
});
