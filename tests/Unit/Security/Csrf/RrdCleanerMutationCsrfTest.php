<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/*
 * The RRD Cleaner's rescan, Delete All and Archive All change state, and
 * csrf-magic checks tokens on POST only, so they must refuse a GET. The real
 * request guards from rrdcleaner.php and include/csrf.php run in a child
 * process; the handlers are stand-ins that report whether they were reached.
 */

require_once dirname(__DIR__, 3) . '/Helpers/PhpSource.php';

function rrdcleaner_csrf_run(string $method, array $request, string $site = 'same-origin') : array {
	$root   = dirname(__DIR__, 4);
	$page   = file_get_contents($root . '/rrdcleaner.php');
	$csrf   = file_get_contents($root . '/include/csrf.php');
	/* every request guard between the default action and the dispatch */
	$start = strpos($page, 'set_default_action();');
	$end   = strpos($page, 'if (!rrd_maintenance_cleanup_supported())');

	if ($start === false || $end === false || $end < $start) {
		throw new RuntimeException('rrdcleaner.php request guards not found');
	}

	$guards = substr($page, $start + strlen('set_default_action();'), $end - $start - strlen('set_default_action();'));

	$helpers = '';

	foreach (array('csrf_require_post', 'csrf_request_is_cross_site', 'csrf_request_host_matches', 'csrf_strip_host_port') as $name) {
		if (strpos($csrf, "function $name(") !== false) {
			$helpers .= test_php_function_source($csrf, $name) . "\n";
		}
	}

	$program = <<<'PHP'
namespace RrdCleanerCsrfRuntime;

$scenario = json_decode($argv[1], true);
$_SERVER['REQUEST_METHOD']      = $scenario['method'];
$_SERVER['SERVER_NAME']         = 'cacti.example';
$_SERVER['HTTP_SEC_FETCH_SITE'] = $scenario['site'];
$GLOBALS['request']             = $scenario['request'];

function isset_request_var($name) { return array_key_exists($name, $GLOBALS['request']); }
function get_request_var($name) { return $GLOBALS['request'][$name] ?? ''; }
function set_request_var($name, $value) { $GLOBALS['request'][$name] = $value; }
function header($value) { echo 'HEADER:' . $value . "\n"; }
function http_response_code($code) { echo 'STATUS:' . $code . "\n"; }

eval('namespace RrdCleanerCsrfRuntime; ' . $scenario['helpers']);
eval('namespace RrdCleanerCsrfRuntime; ' . $scenario['guards']);

echo 'REACHED:' . get_request_var('action') . "\n";
PHP;

	$scenario = json_encode(array(
		'method'  => $method,
		'site'    => $site,
		'request' => $request,
		'helpers' => $helpers,
		'guards'  => $guards,
	));

	$process = proc_open(array(PHP_BINARY, '-r', $program, $scenario), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, $root);

	if (!is_resource($process)) {
		throw new RuntimeException('unable to start the PHP child process');
	}

	$stdout = stream_get_contents($pipes[1]);
	$stderr = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);

	return array(proc_close($process), $stdout, $stderr);
}

dataset('rrdcleaner state changes', array(
	'rescan'      => array(array('rescan' => '1', 'clear' => '1')),
	'restart'     => array(array('action' => 'restart')),
	'delete all'  => array(array('action' => 'remall', 'raction' => '1')),
	'archive all' => array(array('action' => 'arcall', 'raction' => '3')),
));

test('a state change refuses GET from any site', function (array $request) {
	foreach (array('same-origin', 'none', 'cross-site') as $site) {
		list($exit, $stdout, $stderr) = rrdcleaner_csrf_run('GET', $request, $site);

		expect($exit)->toBe(0, $stderr)
			->and($stdout)->toContain('HEADER:Allow: POST')
			->and($stdout)->toContain('STATUS:405')
			->and($stdout)->not->toContain('REACHED:');
	}
})->with('rrdcleaner state changes');

test('a state change still runs on POST', function (array $request) {
	list($exit, $stdout, $stderr) = rrdcleaner_csrf_run('POST', $request);

	expect($exit)->toBe(0, $stderr)
		->and($stdout)->toContain('REACHED:')
		->and($stdout)->not->toContain('Allow: POST');
})->with('rrdcleaner state changes');

test('listing and filtering stay available on GET', function () {
	foreach (array(array(), array('filter' => 'x', 'clear' => '1'), array('action' => 'actions')) as $request) {
		list($exit, $stdout, $stderr) = rrdcleaner_csrf_run('GET', $request);

		expect($exit)->toBe(0, $stderr)
			->and($stdout)->toContain('REACHED:')
			->and($stdout)->not->toContain('Allow: POST');
	}
});

test('the page buttons send the state changes as POST with the token helper', function () {
	$page = file_get_contents(dirname(__DIR__, 4) . '/rrdcleaner.php');

	expect($page)->not->toContain("$.get('rrdcleaner.php?header=false&rescan")
		->and($page)->not->toContain("$.get('rrdcleaner.php?header=false&action=")
		->and(substr_count($page, "rrdcleanPost('rrdcleaner.php?header=false&"))->toBe(3)
		->and($page)->toContain('cactiPreparePostRequestFromUrl(href)');
});

test('the RRD Cleaner breadcrumbs link only to GET-safe pages', function () {
	$source = file_get_contents(dirname(__DIR__, 4) . '/include/global_arrays.php');
	$start  = strpos($source, '$navigation = array(');

	expect($start)->not->toBeFalse();

	/* the statement runs to the parenthesis that closes its array( */
	$depth = 0;
	$end   = null;

	foreach (token_get_all('<?php ' . substr($source, $start)) as $index => $token) {
		$text = is_array($token) ? $token[1] : $token;

		if ($text === '(') {
			$depth++;
		} elseif ($text === ')' && --$depth === 0) {
			$end = $index;

			break;
		}
	}

	expect($end)->not->toBeNull();

	$statement = '';

	foreach (array_slice(token_get_all('<?php ' . substr($source, $start)), 1, $end) as $token) {
		$statement .= is_array($token) ? $token[1] : $token;
	}

	/* titles are the only calls in the array; a namespace gives them a stub __() */
	$navigation = (function (string $statement) : array {
		eval('namespace RrdCleanerNavigation; if (!function_exists(__NAMESPACE__ . "\\__")) { function __(...$args) { return $args[0]; } }');

		$config = array("url_path" => "/");

		return eval('namespace RrdCleanerNavigation;' . $statement . '; return $navigation;');
	})($statement);

	$urls = array();

	foreach ($navigation as $key => $entry) {
		if (strpos($key, 'rrdcleaner.php:') === 0) {
			$urls[$key] = $entry['url'];
		}
	}

	expect($urls)->toHaveKey('rrdcleaner.php:restart');

	foreach ($urls as $key => $url) {
		expect($url)->not->toMatch('/action=(restart|remall|arcall)\b/', $key);
	}
});
