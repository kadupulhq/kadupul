<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/*
 * rrdtool_function_create() compared the maximum against the minimum with
 * (float), and (float)'U' is 0.0, so an unbounded minimum read as a floor of
 * zero and a negative maximum was rewritten to 1. Everything above 1 then
 * stored as UNKNOWN for the life of the file.
 *
 * rrdtool_function_update() also wrote INF and NAN straight out, because both
 * satisfy is_numeric(). Measured against rrdtool 1.11, a COUNTER rejects 'NAN'
 * and fails the entire update, taking the other data sources in it with it,
 * while INF is accepted and stores infinity. Unknown is correct for both.
 *
 * Note on what is deliberately NOT changed here: (string) on a float applies
 * the `precision` ini setting and does round a large counter. Writing it at
 * full precision is worse, not better. rrdtool 1.11 accepts the rounded
 * '1.844674407371E+19' on a COUNTER and rejects var_export's exact
 * '1.8446744073709552E+19', and an integral float becomes '12345.0', which a
 * COUNTER also rejects. The fix belongs where hexdec() produces the float, in
 * lib/poller.php, not at the formatting site.
 */

namespace RrdNumericCorrectnessTest;

require_once dirname(__DIR__, 3) . '/Helpers/PhpSource.php';

function rrd_source() : string {
	$source = file_get_contents(dirname(__DIR__, 4) . '/lib/rrd.php');

	expect($source)->not->toBeFalse();

	return $source;
}

it('writes unknown for a non-finite update value', function () {
	$body = \test_php_function_source(rrd_source(), 'rrdtool_function_update');

	expect($body)->toContain('!is_finite((float) $value)');

	// Both reach the branch, because is_numeric accepts them.
	expect(is_numeric(INF))->toBeTrue();
	expect(is_numeric(NAN))->toBeTrue();
	expect(is_finite(INF))->toBeFalse();
	expect(is_finite(NAN))->toBeFalse();
});

it('leaves a numeric string formatting unchanged', function () {
	$body = \test_php_function_source(rrd_source(), 'rrdtool_function_update');

	// Deliberately still (string): see the note in this file's header.
	expect($body)->toContain("str_replace(',', '.', (string)\$value)");
	expect($body)->not->toContain('var_export($value, true)');
});

if (!function_exists(__NAMESPACE__ . '\\cacti_rrd_corrected_maximum')) {
	$functions = file_get_contents(dirname(__DIR__, 4) . '/lib/functions.php');

	if ($functions === false) {
		throw new \RuntimeException('Cannot read lib/functions.php for the bound helper.');
	}

	// test-only eval of source read from this repository, not external input
	eval('namespace ' . __NAMESPACE__ . '; ' . \test_php_function_source($functions, 'cacti_rrd_corrected_maximum'));
}

it('leaves the maximum alone when either bound is unbounded', function () {
	// (float)'U' is 0.0, which read as a floor of zero and rewrote a negative
	// maximum to 1; every later sample above 1 then stored as UNKNOWN.
	expect(cacti_rrd_corrected_maximum('U', '-1', 3))->toBe('-1');
	expect(cacti_rrd_corrected_maximum('0', 'U', 3))->toBe('U');
});

it('trims the bounds before comparing them', function () {
	// cacti_rrdtool_valid_bound() tolerates surrounding whitespace, so a stored
	// ' U ' reached the comparison and cast to 0.
	expect(cacti_rrd_corrected_maximum(' U ', '-1', 3))->toBe('-1');
	expect(cacti_rrd_corrected_maximum(' 10 ', ' 5 ', 3))->toBe('11');
});

it('still corrects a maximum that is not above a numeric minimum', function () {
	expect(cacti_rrd_corrected_maximum('10', '5', 3))->toBe('11');

	// Every branch returns a string, so callers see one type.
	expect(cacti_rrd_corrected_maximum('10', '5', 3))->toBeString();
});

it('makes GAUGE and ABSOLUTE unbounded instead of min plus one', function () {
	expect(cacti_rrd_corrected_maximum('10', '5', 1))->toBe('U');
	expect(cacti_rrd_corrected_maximum('10', '5', 4))->toBe('U');
});

it('leaves a maximum already above the minimum untouched', function () {
	expect(cacti_rrd_corrected_maximum('0', '100', 2))->toBe('100');
});

/**
 * Run the bound chain as the source writes it and report the maximum.
 *
 * There is one chain now: both creators call rrd_create_definition() in
 * lib/rrd.php, so a case only has to be run once. What each creator does with
 * the result is asserted separately below.
 */
function chain_result(string $min, string $max, int $type) : string {
	$source = file_get_contents(dirname(__DIR__, 4) . '/lib/rrd.php');

	expect($source)->not->toBeFalse();

	// The chain from the trim through the correction, lifted verbatim.
	$start = strpos($source, '// Trim the data source maximum');

	expect($start)->not->toBeFalse();

	$end = strpos($source, "/* min==max==0 won't work with rrdtool */", $start);

	expect($end)->not->toBeFalse();

	$chain = substr($source, $start, $end - $start);

	$functions = file_get_contents(dirname(__DIR__, 4) . '/lib/functions.php');

	expect($functions)->not->toBeFalse();

	// The real helper, not a copy: a hand-written stub drifts from the source
	// and lets a change to it pass under a green test.
	$code = \test_php_function_source($functions, 'cacti_rrd_corrected_maximum')
		. ' function substitute_snmp_query_data(...$a) { return "0"; }'
		. ' function rrdtool_function_interface_speed(...$a) { return "0"; }'
		. ' function db_fetch_row_prepared(...$a) { return array(); }'
		. ' $speed = "0"; $local_data_id = 1; $data_local = array();'
		. ' $data_source = array('
		. '   "rrd_minimum" => ' . var_export($min, true) . ','
		. '   "rrd_maximum" => ' . var_export($max, true) . ','
		. '   "data_source_type_id" => ' . $type . ');'
		. ' ' . $chain
		. ' echo (string) $data_source["rrd_maximum"];';

	$out = array();
	exec(escapeshellarg(PHP_BINARY) . ' -d error_reporting=0 -r ' . escapeshellarg($code) . ' 2>/dev/null', $out);

	return implode('', $out);
}

it('answers every bound pair from the one chain', function () {
	// A stored maximum of '0' is the case that diverged: empty('0') is true, so
	// the Boost copy called it unbounded before the shared correction ran. The
	// expected values are what lib/rrd.php has always produced.
	$cases = array(
		array('0', '0', 3, 'U'), array('0', '0', 1, 'U'),
		array('U', '-1', 3, '-1'), array(' U ', '-1', 3, '-1'),
		array('0', '100', 2, '100'), array('10', '5', 3, '11'), array('10', '5', 1, 'U'),
		array('0', '', 3, 'U'), array('0', 'U', 3, 'U'),
	);

	foreach ($cases as $case) {
		list($min, $max, $type, $expected) = $case;

		expect(chain_result($min, $max, $type))->toBe($expected);
	}
});

it('keeps no second copy of the chain in the Boost creator', function () {
	$boost = file_get_contents(dirname(__DIR__, 4) . '/lib/boost.php');

	expect($boost)->not->toBeFalse();

	// The copies drifted three ways before they were merged, and two of those
	// cost data, so the check is that the copy is gone rather than that it
	// agrees.
	expect($boost)->not->toContain("\$data_source['rrd_maximum']");
	expect($boost)->not->toContain('cacti_rrd_corrected_maximum(');
	expect($boost)->not->toContain('RRA:');

	foreach (array('lib/rrd.php', 'lib/boost.php') as $file) {
		$source = file_get_contents(dirname(__DIR__, 4) . '/' . $file);

		expect($source)->not->toBeFalse();
		expect($source)->toContain('rrd_create_definition($local_data_id,');
	}
});

it('goes unbounded when the minimum cannot be raised', function () {
	// Above about 1e16 a float cannot represent min+1, so the sum equals the
	// minimum. Measured against rrdtool 1.11, a DS with min == max is refused:
	// "min must be less than max in DS definition", so the file is never made.
	expect((float) '1e20' + 1 > (float) '1e20')->toBeFalse();

	expect(cacti_rrd_corrected_maximum('1e20', '1e20', 3))->toBe('U');
	expect(cacti_rrd_corrected_maximum('1e16', '5', 3))->toBe('U');

	// A minimum small enough to raise still gets the raise.
	expect(cacti_rrd_corrected_maximum('100', '50', 2))->toBe('101');
});

it('leaves a zero-zero pair unbounded for every data source type', function () {
	// The schema default for rrd_maximum is '0' and the 1.2.3 upgrade rewrote
	// only types 1, 3, 4 and 7, so COUNTER rows still carry 0/0. Answering
	// min+1 there caps the file at 1 and stores every larger rate as UNKNOWN.
	foreach (array(1, 2, 3, 4) as $type) {
		expect(cacti_rrd_corrected_maximum('0', '0', $type))->toBe('U');
		expect(chain_result('0', '0', $type))->toBe('U');
	}
});

it('writes unknown for a numeric string that parses to infinity', function () {
	$body = \test_php_function_source(rrd_source(), 'rrdtool_function_update');

	// is_numeric('1e999') is true and is_float() is false, so a float-only
	// guard let it through to rrdtool, which reads it as infinity.
	expect($body)->toContain('!is_finite((float) $value)');
	expect(is_numeric('1e999'))->toBeTrue();
	expect(is_float('1e999'))->toBeFalse();
	expect(is_finite((float) '1e999'))->toBeFalse();
});

it('treats only an empty value or the marker as unbounded', function () {
	// '0' is a real ceiling and must survive into the correction.
	expect(chain_result('-5', '0', 3))->toBe('0');
});

it('renders empty query fields for graph labels but keeps missing fields and suggested value fallbacks', function () {
	$lib = dirname(__DIR__, 4) . '/lib/';
	$functions = file_get_contents($lib . 'functions.php');
	$variables = file_get_contents($lib . 'variables.php');
	$code = <<<'PHP'
	namespace GraphLabelFixture;
	const SQL_NO_CACHE = '';
	const VALID_HOST_FIELDS = 'description';
	function db_fetch_row_prepared($sql, $params) { return array(); }
	function db_fetch_assoc_prepared($sql, $params) {
		return array(
			array('field_name' => 'name', 'field_value' => 'Ethernet'),
			array('field_name' => 'blank', 'field_value' => '   '),
			array('field_name' => 'alias', 'field_value' => ''),
			array('field_name' => 'speed', 'field_value' => '0')
		);
	}
	function read_config_option($name, $force = false) { return 4; }
	function api_plugin_hook_function($name, $data) { return $data; }
	PHP;
	foreach (array('cacti_sizeof', 'stri_replace') as $name) {
		$code .= \test_php_function_source($functions, $name);
	}
	foreach (array('substitute_snmp_query_data', 'substitute_host_data', 'null_out_substitutions', 'expand_title') as $name) {
		$code .= \test_php_function_source($variables, $name);
	}
	eval($code . \test_php_function_source(rrd_source(), 'rrd_substitute_host_query_data'));

	$graph = array('host_id' => 7, 'snmp_query_id' => 9, 'snmp_index' => 'eth0');
	$label = '|query_name|/|QUERY_BLANK|/|query_alias|/|query_speed|/|query_missing|';
	expect(\GraphLabelFixture\expand_title(7, 9, 'eth0', $label))->toBe('Ethe///0/|query_missing|')
		->and(\GraphLabelFixture\rrd_substitute_host_query_data($label, $graph, array()))->toBe('Ethernet///0/|query_missing|')
		->and(\GraphLabelFixture\rrd_substitute_host_query_data('port |QUERY_ALIAS|', array('host_id' => 7), $graph))->toBe('port ')
		->and(\GraphLabelFixture\substitute_snmp_query_data('|query_alias|', 7, 9, 'eth0'))->toBe('|query_alias|');
});

test('automatic graph windows follow successive poller runs while explicit ends stay fixed', function () {
	require_once dirname(__DIR__, 3) . '/Helpers/PhpSource.php';
	$source = file_get_contents(dirname(__DIR__, 4) . '/lib/rrd.php');
	$block = \test_php_block_source($source, "if (empty(\$graph_data_array['graph_end']))", 'function rrdtool_function_graph(');
	$fixture = <<<'PHP'
	namespace GraphWindowFixture;
	function time() { return 1700000000; }
	function read_config_option($key, $force = false) {
		static $cached = 1699999600;
		if ($key === 'poller_interval') {
			return 300;
		}
		if ($force) {
			$cached = $GLOBALS['graph_fixture_last_run'];
		}
		return $cached;
	}
	function windowEnd($end) {
		$graph_data_array = array('graph_start' => -86400, 'graph_end' => $end);
	PHP;
	eval($fixture . $block . 'return $graph_data_array["graph_end"]; }');

	try {
		$GLOBALS['graph_fixture_last_run'] = 1699999900;
		expect(\GraphWindowFixture\windowEnd(0))->toBe(-100);
		$GLOBALS['graph_fixture_last_run'] = 1699999990;
		expect(\GraphWindowFixture\windowEnd(0))->toBe(-10)
			->and(\GraphWindowFixture\windowEnd(1699999400))->toBe(1699999400);
	} finally {
		unset($GLOBALS['graph_fixture_last_run']);
	}
});
