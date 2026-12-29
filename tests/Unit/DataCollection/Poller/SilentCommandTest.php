<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2026 The Kadupul project and contributors                 |
 |                                                                         |
 | This program is free software: you can redistribute it and/or modify    |
 | it under the terms of the GNU General Public License as published by    |
 | the Free Software Foundation, either version 3 of the License, or       |
 | (at your option) any later version.                                     |
 +-------------------------------------------------------------------------+
*/

// SPDX-License-Identifier: GPL-3.0-or-later

require_once dirname(__DIR__, 3) . '/Helpers/PhpSource.php';

test('a silent command gives an empty string when popen is not available', function ($call) {
	$source = file_get_contents(dirname(__DIR__, 4) . '/lib/poller.php');

	// shell_exec() returns null for a command that prints nothing.
	$program = 'namespace Probe;'
		. 'function function_exists($name) { return $name !== "popen" && \function_exists($name); }'
		. 'function read_config_option($name) { return escapeshellarg(PHP_BINARY); }'
		. test_php_function_source($source, 'exec_poll')
		. test_php_function_source($source, 'exec_poll_php')
		. '$output = ' . $call . '; echo json_encode(array("output" => $output, "trimmed" => trim($output)));';

	$process = proc_open(array(PHP_BINARY, '-d', 'error_reporting=-1', '-d', 'display_errors=stderr', '-r', $program), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
	$output  = stream_get_contents($pipes[1]);
	$errors  = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);

	expect(proc_close($process))->toBe(0);
	expect($errors)->toBe('');
	expect(json_decode($output, true))->toBe(array('output' => '', 'trimmed' => ''));
})->with(array(
	'command'    => array('exec_poll(escapeshellarg(PHP_BINARY) . " -r " . escapeshellarg("0;"))'),
	'PHP script' => array('exec_poll_php("-r " . escapeshellarg("0;"), false, array(), false)'),
));
