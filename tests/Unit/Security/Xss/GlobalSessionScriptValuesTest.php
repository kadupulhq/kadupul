<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * include/global_session.php writes the refresh destination and the page
 * action into the shared session script. Both must arrive in JavaScript as
 * the exact string value, inside the one script element, whatever text the
 * value contains. The shipped file runs in a child process with its
 * collaborators stubbed.
 */

function global_session_script_run(array $refresh, string $action): array
{
	$program = <<<'PHP'
$options = json_decode($argv[2], true);
$refresh = $options['refresh'];
$_SERVER['REQUEST_URI'] = '/kadupul/host.php';
$_SERVER['SCRIPT_NAME'] = '/kadupul/host.php';
$_SESSION = array();
$config = array('url_path' => '/kadupul/', 'cacti_version' => '1.2.33', 'cacti_server_os' => 'unix');
ini_set('session.gc_maxlifetime', '1440');
function kill_session_var($name) { unset($_SESSION[$name]); }
function isset_request_var($name) { return false; }
function get_nfilter_request_var($name, $default = '') { return $default; }
function get_filter_request_var($name, $filter = 0, $filter_options = array()) { global $options; return $name === 'action' ? $options['action'] : ''; }
function api_plugin_hook_function($name, $arg = null) { return $arg; }
function read_user_setting($name, $default = false) { return 0; }
function read_config_option($name, $force = false) { return $name === 'auth_method' ? 1 : ''; }
function is_realm_allowed($realm) { return false; }
function sanitize_uri($uri) { return $uri; }
function appendHeaderSuppression($uri) { return $uri; }
function get_selected_theme() { return 'modern'; }
function display_output_messages($refresh = false) { return "''"; }
function csrf_get_tokens() { return 'token'; }
class CactiSecureHeaders {
	public static function getNonceAttribute() { return ''; }
	public static function getNonce() { return ''; }
}
require $argv[1] . '/include/global_session.php';
PHP;

	$process = proc_open(
		array(PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_reporting=' . E_ALL, '-r', $program, dirname(__DIR__, 4), json_encode(array('refresh' => $refresh, 'action' => $action), JSON_THROW_ON_ERROR)),
		array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')),
		$pipes
	);
	expect(is_resource($process))->toBeTrue();
	$stdout = stream_get_contents($pipes[1]);
	$stderr = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);

	expect(proc_close($process))->toBe(0)
		->and($stderr)->toBe('');

	return array('script' => $stdout,
		'page' => preg_match('/var refreshPage=("(?:[^"\\\\]|\\\\.)*");/', $stdout, $page) ? json_decode($page[1], true, 2, JSON_THROW_ON_ERROR) : null,
		'action' => preg_match('/var cactiAction=("(?:[^"\\\\]|\\\\.)*");/', $stdout, $match) ? json_decode($match[1], true, 2, JSON_THROW_ON_ERROR) : null,
	);
}

test('an ordinary destination and action keep their values', function (): void {
	$result = global_session_script_run(array('seconds' => 30, 'page' => '/kadupul/host.php?action=edit&id=3'), 'edit');

	expect($result['page'])->toBe('/kadupul/host.php?action=edit&id=3')
		->and($result['action'])->toBe('edit');
});

test('script values stay JavaScript string data whatever the destination contains', function (): void {
	$page = "/kadupul/host.php?a='b\"c\\d</script><b>&x=1";
	$result = global_session_script_run(array('seconds' => 30, 'page' => $page), "edit\n");

	expect($result['page'])->toBe($page)
		->and($result['action'])->toBe("edit\n");

	$document = new DOMDocument();
	expect(@$document->loadHTML($result['script'], LIBXML_NONET))->toBeTrue();
	$scripts = $document->getElementsByTagName('script');
	expect($scripts->length)->toBe(1)
		->and($document->getElementsByTagName('b')->length)->toBe(0)
		->and($scripts->item(0)->textContent)->not->toContain('</');
});
