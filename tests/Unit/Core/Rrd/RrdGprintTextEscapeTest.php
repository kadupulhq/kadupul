<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/*
 * Graph item text reaches RRDtool through rrdtool_escape_string(). The text of
 * a GPRINT that uses a preset (AVERAGE, LAST, MAX or MIN) is joined to the
 * preset's format, so a '%' in it must be doubled as it is for a plain GPRINT.
 * RRDtool only reads '\:' as an escape, so a text ending in a backslash must
 * not escape the separator that follows it. The commands are built by the
 * shipped functions in a child process and drawn by the real rrdtool.
 */

require_once dirname(__DIR__, 3) . '/Helpers/PhpSource.php';
require_once dirname(__DIR__, 3) . '/Helpers/RrdGraphHarness.php';

/* each text escaped, then with $suffix quoted as one rrdtool argument */
function rrd_gprint_escape(array $texts, bool $percent, string $suffix = '') : array {
	$root    = dirname(__DIR__, 4);
	$rrd     = file_get_contents($root . '/lib/rrd.php');
	$program = '$config = array("cacti_server_os" => "unix");'
		. 'require ' . var_export($root . '/include/global_constants.php', true) . ';'
		. 'require ' . var_export($root . '/lib/functions.php', true) . ';'
		. test_php_function_source($rrd, 'rrdtool_escape_string') . "\n"
		. test_php_function_source($rrd, 'rrdtool_quote_argument') . "\n"
		. '$out = array();'
		. 'foreach (json_decode($argv[1], true) as $text) {'
		. '  $out[] = array("escaped" => rrdtool_escape_string($text, ' . ($percent ? 'true' : 'false') . '), "quoted" => rrdtool_quote_argument(rrdtool_escape_string($text, ' . ($percent ? 'true' : 'false') . ') . $argv[2]));'
		. '}'
		. 'echo json_encode($out);';

	$process = proc_open(array(PHP_BINARY, '-d', 'display_errors=stderr', '-r', $program, json_encode($texts), $suffix), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
	$out     = stream_get_contents($pipes[1]);
	$err     = stream_get_contents($pipes[2]);

	fclose($pipes[1]);
	fclose($pipes[2]);

	expect(proc_close($process))->toBe(0, $err)->and($err)->toBe('');

	return json_decode($out, true);
}

test('a trailing backslash is dropped and other text is escaped as before', function () {
	$result = rrd_gprint_escape(array('ends\\', 'ends\\\\', 'a\\b:c"d', '50% done', ''), true);

	expect(array_column($result, 'escaped'))->toBe(array('ends', 'ends', 'a\\b\\:c\\"d', '50% done', ''));
});

test('the GPRINT preset branches double a percent sign in the item text', function () {
	$rrd = file_get_contents(dirname(__DIR__, 4) . '/lib/rrd.php');

	foreach (array('AVERAGE', 'LAST', 'MAX', 'MIN') as $cf) {
		$start  = strpos($rrd, 'case GRAPH_ITEM_TYPE_GPRINT_' . $cf . ":\n\t\t\t\t\tif (!isset(\$graph_data_array['graph_nolegend']))");

		expect($start)->not->toBeFalse();

		$branch = substr($rrd, $start, strpos($rrd, 'break;', $start) - $start);

		expect($branch)->toContain("rrdtool_escape_string(html_escape(\$graph_variables['text_format'][\$graph_item_id]), false)");
	}
});

test('rrdtool draws a GPRINT preset text with a percent sign and a text ending in a backslash', function () {
	$dir = cacti_test_rrdtool_workdir();

	cacti_test_rrdtool_batch('update t.rrd 1700000300:5 1700000600:7', $dir);

	list($gprint) = rrd_gprint_escape(array('Avg 50% done'), false, '%8.2lf');
	list($legend) = rrd_gprint_escape(array('ends\\'), true);

	/* as the AVERAGE branch builds it, with the preset format after the text */
	$output = cacti_test_rrdtool_batch('graphv - --start 1700000000 --end 1700000900 DEF:a=t.rrd:a:AVERAGE'
		. ' GPRINT:a:AVERAGE:' . $gprint['quoted']
		. ' LINE1:a#ff0000:' . $legend['quoted'] . ':STACK', $dir);

	expect($output)->not->toContain('ERROR')
		->and($output)->toMatch('/legend\[0\] = "Avg 50% done +5\.67"/')
		->and($output)->toContain('legend[1] = "  ends"');
})->skip(cacti_test_rrdtool_binary() === '', 'rrdtool is not installed');
