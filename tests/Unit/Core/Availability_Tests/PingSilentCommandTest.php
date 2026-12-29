<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/*
 * A ping that prints only to stderr gives null from shell_exec(). The whole
 * of Net_Ping::ping_icmp() runs in a child process whose namespace names the
 * operating system and answers for the command.
 */

require_once dirname(__DIR__, 3) . '/Helpers/PhpSource.php';

test('a ping that prints nothing is reported as down', function ($system, $address) {
	$method = test_php_function_source(file_get_contents(dirname(__DIR__, 4) . '/lib/ping.php'), 'ping_icmp');

	$program = 'namespace Probe; const PHP_OS = ' . var_export($system, true) . '; $commands = 0;'
		. 'function shell_exec($command) { $GLOBALS["commands"]++; return null; }'
		. 'function cacti_escapeshellarg($value) { return escapeshellarg($value); }'
		. 'function __($text) { return $text; }'
		. 'class Ping { public $timeout = 400; public $retries = 1; public $ping_status; public $ping_response; public $host = array("hostname" => ' . var_export($address, true) . ');'
		. 'function strip_ip_address($address) { return $address; } function is_ipaddress($address) { return true; } ' . $method . '}'
		. '$ping = new Ping(); $result = $ping->ping_icmp();'
		. 'echo json_encode(array($result, $ping->ping_status, $ping->ping_response, $commands));';

	$process = proc_open(array(PHP_BINARY, '-d', 'error_reporting=-1', '-d', 'display_errors=stderr', '-r', $program), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
	$output  = stream_get_contents($pipes[1]);
	$errors  = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);

	expect(proc_close($process))->toBe(0);
	expect($errors)->toBe('');
	expect(json_decode($output, true))->toBe(array(false, 'down', 'ICMP ping Timed out', 1));
})->with(array(
	'macOS'      => array('Darwin', '192.0.2.10'),
	'Linux'      => array('Linux', '192.0.2.10'),
	'Linux IPv6' => array('Linux', '2001:db8::10'),
	'Windows'    => array('WINNT', '192.0.2.10'),
));
