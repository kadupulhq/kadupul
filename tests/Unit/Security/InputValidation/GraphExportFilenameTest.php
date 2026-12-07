<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/*
 * graph_xport.php names the download after the graph title, which carries
 * template text and device and query substitutions, inside a quoted
 * Content-Disposition filename. The title must not end that quoted string or
 * add control characters. The page's own filename code runs in a child
 * process on a given title.
 */

function graph_export_filename(?string $title) : string {
	$page  = file_get_contents(dirname(__DIR__, 4) . '/graph_xport.php');
	$start = strpos($page, '/* Make graph title the suggested file name */');
	$end   = strpos($page, "header('Content-type", (int) $start);

	expect($start)->not->toBeFalse()->and($end)->not->toBeFalse();

	$program = '$title = json_decode($argv[1], true);'
		. '$xport_array = $title === null ? false : array("meta" => array("title_cache" => $title));'
		. substr($page, $start, $end - $start)
		. 'echo json_encode($filename);';

	$process = proc_open(array(PHP_BINARY, '-d', 'display_errors=stderr', '-r', $program, json_encode($title)), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
	$out     = stream_get_contents($pipes[1]);
	$err     = stream_get_contents($pipes[2]);

	fclose($pipes[1]);
	fclose($pipes[2]);

	expect(proc_close($process))->toBe(0, $err)->and($err)->toBe('');

	return json_decode($out, true);
}

test('the export filename keeps a quote, backslash or control character out of the header', function () {
	expect(graph_export_filename("core\"; filename*=x\\ \r\nrouter\t\x7f"))->toBe('core; filename*=x router.csv');
});

test('an ordinary title, including UTF-8, names the export unchanged', function () {
	expect(graph_export_filename('Traffic - router-1 (eth0) é'))->toBe('Traffic - router-1 (eth0) é.csv')
		->and(graph_export_filename(null))->toBe('graph_export.csv');
});
