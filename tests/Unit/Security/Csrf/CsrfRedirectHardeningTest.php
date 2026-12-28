<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Regression test for csrf.php open redirect fix.
 *
 * Fix: csrf timeout handler replaced sanitize_uri (substring blacklist)
 * with validate_redirect_url (scheme/host validation) on REQUEST_URI
 * before emitting the Location: header.
 */

$src = file_get_contents(__DIR__ . '/../../../../include/csrf.php');

test('csrf timeout handler uses validate_redirect_url not sanitize_uri for Location header', function () use ($src) {
    $timeoutPos = strpos($src, 'function csrf_timeout_handler(');
    if ($timeoutPos === false) {
        // Alternative: the fix may be in a non-function block
        $timeoutPos = strpos($src, 'csrf_timeout');
    }
    expect($timeoutPos)->not->toBeFalse();

    $body = substr($src, $timeoutPos, 600);
    expect($body)->toContain('validate_redirect_url(');
    expect($body)->not->toContain("sanitize_uri(\$_SERVER['REQUEST_URI'])");
});

test('csrf.php Location header does not use sanitize_uri on REQUEST_URI', function () use ($src) {
    // sanitize_uri on REQUEST_URI must not appear in any header() call.
    preg_match_all("/header\s*\(\s*['\"]Location:[^;]+;/", $src, $matches);
    foreach ($matches[0] as $header) {
        expect($header)->not->toContain('sanitize_uri(');
    }
});

test('csrf.php uses validate_redirect_url in log call too', function () use ($src) {
    expect($src)->toContain('validate_redirect_url($_SERVER[\'REQUEST_URI\'])');
});

test('expired installer steps require a fresh page without replaying the request', function ($scenario, $expected) {
    $script = <<<'CHILD'
$config = array('is_web' => true, 'include_path' => getcwd() . '/include', 'url_path' => '/');
function read_config_option($key, $fresh) { return bin2hex(random_bytes(32)); }
function __($message, ...$values) { return sprintf($message, ...$values); }
function raise_message($key) {}
function validate_redirect_url($url) { return '/index.php'; }

$scenario = $argv[1];
if ($scenario !== 'other-json') {
    define('IN_CACTI_INSTALL', 1);
}
$auth_json = $scenario !== 'page';
session_id(bin2hex(random_bytes(16)));
if ($scenario !== 'no-cookie') {
    $_COOKIE[session_name()] = session_id();
}
$_SERVER['REQUEST_URI'] = '/install/step_json.php';
$_SERVER['REQUEST_METHOD'] = 'GET';
ob_start();
require 'include/csrf.php';
http_response_code(200);
register_shutdown_function(function () { echo ' status=', http_response_code(); });
$_SERVER['REQUEST_METHOD'] = 'POST';
$age = $scenario === 'fresh' ? 0 : 7201;
$_POST['__csrf_magic'] = 'sid:' . csrf_hash(session_id(), time() - $age);
csrf_check();
echo 'applied';
CHILD;
    $process = proc_open(array(PHP_BINARY, '-r', $script, $scenario), array(
        1 => array('pipe', 'w'), 2 => array('pipe', 'w'),
    ), $pipes, dirname(__DIR__, 4));
    $body = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    expect(proc_close($process))->toBe(0)
        ->and($errors)->toBe('')
        ->and($body)->toContain($expected)
        ->and(str_contains($body, 'applied'))->toBe($scenario === 'fresh');
    if ($scenario === 'expired') {
        expect($body)->toContain('Reload this page in your browser');
    }
})->with(array(
    array('expired', 'status=403'),
    array('fresh', 'applied status=200'),
    array('page', 'status=302'),
    array('other-json', 'status=302'),
    array('no-cookie', 'Ensure cookies are enabled'),
));
