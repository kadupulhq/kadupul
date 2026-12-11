<?php

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

$authSource = file_get_contents(dirname(__DIR__, 2) . '/lib/auth.php');
$authLoginSource = file_get_contents(dirname(__DIR__, 2) . '/auth_login.php');

test('auth_process_lockout delegates to the lockout failure command', function () use ($authSource) {
    $start = strpos($authSource, 'function auth_process_lockout(');
    expect($start)->not->toBeFalse();

    $body = substr($authSource, $start, 2000);
    expect(str_contains($body, 'RecordLocalLoginFailure('))->toBeTrue()
        ->and(str_contains($body, 'NativeAccountLockoutFailure()'))->toBeTrue();
});

test('the lockout failure adapter increments failed_attempts atomically', function () {
    // The increment must stay a single UPDATE, not SELECT-then-UPDATE.
    $source = file_get_contents(dirname(__DIR__, 2) . '/src/IdentityAccess/Infrastructure/Legacy/NativeAccountLockoutFailure.php');
    $start = strpos($source, 'public function increment(');
    expect($start)->not->toBeFalse();

    $body = substr($source, $start, 600);
    expect(str_contains($body, 'failed_attempts = failed_attempts + 1'))->toBeTrue();
});

test('set_auth_cookie does not use mt_rand', function () use ($authSource) {
    // Extract set_auth_cookie function body
    $start = strpos($authSource, 'function set_auth_cookie(');
    expect($start)->not->toBeFalse();

    $body = substr($authSource, $start, 1000);
    expect(str_contains($body, 'mt_rand'))
        ->toBeFalse();
});

test('set_auth_cookie does not use md5 with REQUEST_TIME', function () use ($authSource) {
    $start = strpos($authSource, 'function set_auth_cookie(');
    expect($start)->not->toBeFalse();

    $body = substr($authSource, $start, 1000);
    expect(str_contains($body, "md5(\$_SERVER['REQUEST_TIME']"))
        ->toBeFalse();
});

test('set_auth_cookie uses random_bytes for CSPRNG', function () use ($authSource) {
    $start = strpos($authSource, 'function set_auth_cookie(');
    expect($start)->not->toBeFalse();

    $body = substr($authSource, $start, 1000);
    expect(str_contains($body, 'random_bytes('))
        ->toBeTrue();
});

test('set_auth_cookie fails closed on CSPRNG failure', function () use ($authSource) {
    $start = strpos($authSource, 'function set_auth_cookie(');
    expect($start)->not->toBeFalse();

    $body = substr($authSource, $start, 1000);
    // Must catch Exception from random_bytes and return false
    expect(str_contains($body, 'catch (Exception'))
        ->toBeTrue();
    expect(str_contains($body, 'return false'))
        ->toBeTrue();
});

function auth_hardening_contract_run(string $mode, array $input): array
{
    $program = <<<'PHP'
namespace AuthHardeningNative;
set_time_limit(15);
$root = $argv[1];
$mode = $argv[2];
$input = json_decode($argv[3], true, 512, JSON_THROW_ON_ERROR);
$config = array('url_path' => '/app/');
$_SESSION = array('sess_user_id' => 42);
$_REQUEST = array('action' => $input['action'] ?? '');
$_SERVER = array('SERVER_NAME' => 'app.example', 'SERVER_PORT' => '443');
$GLOBALS['logout_count'] = 0;
function read_config_option($name) { return $name === 'auth_method' ? 2 : ($GLOBALS['input']['custom'] ?? ''); }
function cacti_cookie_logout() { $GLOBALS['logout_count']++; }
function html_common_header($title) { print '<title>Login failure</title>'; }
function __($text) { return $text; }
function user_setting_exists(...$args) { return false; }
function is_realm_allowed($realm) { return true; }
function api_user_realm_auth($page) { return true; }
function cacti_log(...$args) {}
function header($value) { $GLOBALS['redirect'] = $value; }
require $root . '/include/global_constants.php';
require $root . '/lib/auth.php';
require $root . '/lib/functions.php';
require $root . '/lib/html.php';
require $root . '/lib/html_utility.php';
require $root . '/tests/Helpers/PhpSource.php';
$source = file_get_contents($root . '/lib/auth.php');
if ($source === false) { throw new \RuntimeException('Cannot read authentication source.'); }
// Isolate only cookie transport, page chrome and header emission. Escaping,
// URL validation, basename handling and complete auth functions are production.
$name = $mode === 'display' ? 'auth_display_custom_error_message' : 'auth_login_redirect';
eval('namespace AuthHardeningNative; ' . \test_php_function_source($source, $name));
if ($mode === 'display') {
    ob_start();
    auth_display_custom_error_message($input['message']);
    echo json_encode(array('html' => ob_get_clean(), 'logout_count' => $GLOBALS['logout_count']), JSON_THROW_ON_ERROR);
} else {
    $_SERVER[$input['source']] = $input['url'];
    if (isset($input['current_action'])) {
        $_REQUEST['action'] = $input['current_action'];
        $GLOBALS['_CACTI_REQUEST']['action'] = $input['current_action'];
    }
    register_shutdown_function(static function () {
        echo json_encode(array('redirect' => $GLOBALS['redirect'] ?? null), JSON_THROW_ON_ERROR);
    });
    auth_login_redirect('1');
}
PHP;
    $process = proc_open(array(PHP_BINARY, '-d', 'auto_prepend_file=', '-r', $program, dirname(__DIR__, 2), $mode, json_encode($input, JSON_THROW_ON_ERROR)), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot start authentication contract fixture.');
    }
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    expect(proc_close($process))->toBe(0, $error)->and($error)->toBe('');
    return json_decode($output, true, 512, JSON_THROW_ON_ERROR);
}

test('authentication failure renders both message fields as text', function (string $field, string $payload) {
    $input = array('message' => 'Normal failure', 'custom' => 'Contact the administrator');
    $input[$field] = $payload;
    $result = auth_hardening_contract_run('display', $input);
    $document = new DOMDocument();
    expect($document->loadHTML($result['html'], LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET))->toBeTrue();
    $xpath = new DOMXPath($document);
    expect($xpath->query('//script|//img|//*[@onerror]')->length)->toBe(0)
        ->and($xpath->query('//p')->item(0)->textContent)->toBe($input['message'])
        ->and($xpath->query('//p')->item(1)->textContent)->toBe($input['custom'])
        ->and($result['logout_count'])->toBe(1);
})->with(array(
    array('message', '<script>alert("x")</script><img src=x onerror="x"> & "quotes" `'),
    array('custom', '<script>alert("x")</script><img src=x onerror="x"> & "quotes" `'),
    array('message', 'A normal message'),
    array('custom', 'A normal custom message'),
));

test('login referer and server redirect keep safe local destinations', function (string $source, string $url, string $expected) {
    $result = auth_hardening_contract_run('redirect', array('source' => $source, 'url' => $url));
    expect($result['redirect'])->toBe('Location: ' . $expected);
})->with(array(
    array('HTTP_REFERER', '//elsewhere.example/app/graph_view.php', '/app/index.php'),
    array('REDIRECT_URL', '//elsewhere.example/app/graph_view.php', 'index.php'),
    array('HTTP_REFERER', 'https://elsewhere.example/app/graph_view.php', '/app/index.php'),
    array('REDIRECT_URL', 'https://elsewhere.example/app/graph_view.php', 'index.php'),
    array('REQUEST_URI', '//elsewhere.example/app/graph_view.php', '/app/index.php'),
    array('REQUEST_URI', '/app/host.php?id=2', '/app/host.php?id=2'),
    // Redirect destinations preserve their own query without inheriting a source action.
    array('HTTP_REFERER', '/app/graph_view.php?id=2', '/app/graph_view.php?id=2'),
    array('REDIRECT_URL', '/app/graph_view.php?id=2', '/app/graph_view.php?id=2'),
    array('HTTP_REFERER', '/app/host.php?id=2', '/app/host.php?id=2'),
    array('REDIRECT_URL', '/app/host.php?id=2', '/app/host.php?id=2'),
));

test('login redirects preserve destination graph actions despite a source action', function (string $source, string $url) {
    $result = auth_hardening_contract_run('redirect', array('source' => $source, 'url' => $url, 'action' => 'zoom'));
    expect($result['redirect'])->toBe('Location: ' . $url);
})->with(array(
    array('HTTP_REFERER', '/app/graph_view.php?id=2'),
    array('REDIRECT_URL', '/app/graph_view.php?id=2'),
    array('HTTP_REFERER', '/app/graph_view.php?id=2&action=tree'),
    array('REDIRECT_URL', '/app/graph_view.php?id=2&action=tree'),
));

test('login destinations keep their own graph action while the current URI retains its context', function (string $source, string $url, string $currentAction, string $expected) {
    $result = auth_hardening_contract_run('redirect', array('source' => $source, 'url' => $url, 'current_action' => $currentAction));
    expect($result['redirect'])->toBe('Location: ' . $expected);
})->with(array(
    array('HTTP_REFERER', '/app/graph_view.php?id=2', 'login', '/app/graph_view.php?id=2'),
    array('REDIRECT_URL', '/app/graph_view.php?id=2', 'login', '/app/graph_view.php?id=2'),
    array('HTTP_REFERER', '/app/graph_view.php?id=2&action=preview', 'edit', '/app/graph_view.php?id=2&action=preview'),
    array('REDIRECT_URL', '/app/graph_view.php?id=2&action=preview', 'edit', '/app/graph_view.php?id=2&action=preview'),
    array('HTTP_REFERER', '/app/graph_view.php?id=2&action=', 'preview', '/app/graph_view.php?id=2&action='),
    array('REDIRECT_URL', '/app/graph_view.php?id=2&action=', 'preview', '/app/graph_view.php?id=2&action='),
    array('REQUEST_URI', '/app/graph_view.php?id=2', 'tree', '/app/graph_view.php?id=2&action=tree'),
    array('REQUEST_URI', '/app/graph_view.php?id=2&action=preview', 'tree', '/app/graph_view.php?id=2&action=preview'),
));

test('auth_login performs auth transition hardening on successful login', function () use ($authLoginSource) {
    $tokens = array_filter(token_get_all($authLoginSource), static fn($token) => !is_array($token) || !in_array($token[0], array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT), true));
    $normalized = implode('', array_map(static fn($token) => is_array($token) ? $token[1] : $token, $tokens));
    expect(str_contains($normalized, "cacti_auth_transition((int)\$user['id'],'login')"))
        ->toBeTrue();
});

/*
 * The shipped auth_login_redirect() in lib/auth.php, not an extracted copy, so
 * the REQUEST_URI branch is measured. The function logs the destination it
 * settled on before sending it, and only that line is read back.
 */
function auth_hardening_request_uri_native(string $uri): ?string
{
    require_once dirname(__DIR__) . '/Helpers/ChildProcessCoverage.php';
    $root = dirname(__DIR__, 2);
    $program = <<<'PHP'
$root = $argv[1];
$config = array('url_path' => '/app/');
$_SESSION = array('sess_user_id' => 42);
$_SERVER = array('SERVER_NAME' => 'app.example', 'SERVER_PORT' => '443', 'REQUEST_URI' => $argv[2]);
function user_setting_exists($name, $user) { return false; }
function read_config_option($name, $force = false) { return ''; }
function read_user_setting($name, $default = false, $force = false, $user = 0) { return ''; }
function get_nfilter_request_var($name, $default = '') { return $default; }
function api_user_realm_auth($filename = '') { return true; }
function api_plugin_hook_function($name, $data = '') { return $data; }
function cacti_log($message, ...$args) {
    if (preg_match("/^DEBUG: Referer from REQUEST_URI with Value: '.*', Effective: '(.*)'\\z/s", $message, $match)) {
        $GLOBALS['effective'] = $match[1];
    }
}
require $root . '/tests/Helpers/PhpSource.php';
foreach (array('lib/functions.php' => array('sanitize_uri', 'is_urlencoded'), 'lib/html_utility.php' => array('validate_redirect_url')) as $file => $names) {
    $source = file_get_contents($root . '/' . $file);
    foreach ($names as $name) {
        // test-only eval of source read from this repository, not external input
        eval(test_php_function_source($source, $name)); // nosemgrep: php.lang.security.eval-use.eval-use
    }
}
require $root . '/include/global_constants.php';
require $root . '/lib/auth.php';
register_shutdown_function(static function () {
    if (isset($GLOBALS['effective'])) {
        $GLOBALS['nativeChildCoverageMarkers'][] = 'request-uri-destination';
    }
    echo json_encode(array('effective' => $GLOBALS['effective'] ?? null), JSON_THROW_ON_ERROR);
});
auth_login_redirect('1');
PHP;
    $process = proc_open(
        child_coverage_command(array(PHP_BINARY, '-d', 'auto_prepend_file=', '-r', $program, $root, $uri), $coverage_dir, child_coverage_registration(__FILE__, 'login-request-uri-destination', array($uri), array('request-uri-destination'), array('lib/auth.php'))),
        array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')),
        $pipes
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot start the login destination fixture.');
    }
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    expect(proc_close($process))->toBe(0, $error . $output)->and($error)->toBe('');
    child_coverage_collect($coverage_dir);

    return json_decode($output, true, 512, JSON_THROW_ON_ERROR)['effective'];
}

test('the shipped login redirect keeps a request address only when it is a local path', function (string $uri, string $expected) {
    expect(auth_hardening_request_uri_native($uri))->toBe($expected);
})->with(array(
    'another host' => array('//elsewhere.example/app/graph_view.php', '/app/index.php'),
    'absolute URL' => array('https://elsewhere.example/app/host.php', '/app/index.php'),
    'local page' => array('/app/host.php?id=2', '/app/host.php?id=2'),
    'logout page' => array('/app/logout.php', '/app/index.php'),
));
