<?php

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

test('profile mutations require unambiguous actions and a valid POST token', function ($action, $method, $shape, $token, $status) {
    $root = dirname(__DIR__, 4);
    $dir = sys_get_temp_dir() . '/profile-csrf-' . bin2hex(random_bytes(8));
    mkdir($dir . '/include', 0700, true);
    // Isolate authentication/database setup, not the controller or CSRF validator.
    file_put_contents($dir . '/include/auth.php', '<?php');
    file_put_contents($dir . '/include/global.php', '<?php');
    $coverage = $this->getTestResultObject()->getCodeCoverage();
    $prelude = '';
    if ($coverage !== null) {
        $prelude = 'define("PROFILE_SECURITY_TEST_COVERAGE",true);'
            . 'define("RRD_TEST_COVERAGE_DIRECTORY",' . var_export($dir, true) . ');'
            . 'require ' . var_export($root . '/tests/Fixtures/rrd-process-coverage.php', true) . ';';
    }
    $program = <<<'PHP'
$root = $argv[1];
require $root . '/include/vendor/autoload.php';
require $root . '/include/csrf.php';
require $root . '/lib/html_utility.php';
function read_config_option($key) { return '0'; }
function db_execute_prepared(...$args) { echo 'MUTATION'; exit; }
function auth_logout_everywhere(...$args) { echo 'MUTATION'; exit; }
function db_fetch_row_prepared(...$args) { return array('id' => 42, 'realm' => 0, 'password_change' => 'on', 'enabled' => 'on', 'locked' => '', 'password' => '', 'username' => 'test', 'locked' => ''); }
function get_cacti_version() { return 'test'; }
function cacti_sizeof($value) { return count($value); }
function get_guest_account() { return 0; }
function secpass_check_pass($value) { return 'ok'; }
function secpass_check_history(...$args) { return true; }
function compat_password_verify(...$args) { return false; }
function get_client_addr() { return '127.0.0.1'; }
function settings_value_passes_filter(...$args) { return true; }
function auth_session_credentials_valid(...$args) { return true; }
$config = array('url_path' => '/');
ini_set('session.use_cookies', '0');
session_save_path(sys_get_temp_dir());
session_id('profile-csrf-test-session');
session_start();
register_shutdown_function(static function () { if (session_status() === PHP_SESSION_ACTIVE) session_destroy(); });
$_SESSION = array('sess_user_id' => 42);
$_SERVER['REQUEST_METHOD'] = $argv[3];
$field = $argv[4] === 'scalar' ? 'action' : ($argv[4] === 'array' ? 'action[]' : 'action[x][]');
parse_str($field . '=' . $argv[2] . '&tab=general&name=full_name&value=test&full_name=test&email_address=test&password=test&password_confirm=test', $_REQUEST);
$_GET = $_SERVER['REQUEST_METHOD'] === 'GET' ? $_REQUEST : array();
$_POST = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_REQUEST : array();
if ($argv[5] === 'valid') {
    $_POST['_csrf_token'] = kadupul_csrf_token();
} elseif ($argv[5] === 'legacy') {
    $_POST['__csrf_magic'] = kadupul_csrf_token();
} elseif ($argv[5] === 'forged') {
    $_POST['_csrf_token'] = 'forged-token';
} elseif ($argv[5] === 'query') {
    $_GET['_csrf_token'] = $_REQUEST['_csrf_token'] = kadupul_csrf_token();
} elseif ($argv[5] === 'array') {
    $_POST['_csrf_token'] = array('invalid');
}
register_shutdown_function(function () { echo 'STATUS:' . (http_response_code() ?: 200); });
require $root . '/auth_changepassword.php';
PHP;
    try {
        $process = proc_open(
            array(PHP_BINARY, '-d', 'pcov.directory=' . $root, '-d', 'pcov.exclude=~/(include/vendor|tests)/~', '-r', $prelude . $program, $root, $action, $method, $shape, $token),
            array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')),
            $pipes,
            $dir
        );
        expect(is_resource($process))->toBeTrue();
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        expect(proc_close($process))->toBe(0, $stderr . $stdout)
            ->and($stderr)->toBe('')
            ->and($stdout)->toBe(($status === 200 ? 'MUTATION' : '') . 'STATUS:' . $status);
        if ($coverage !== null) {
            $reports = glob($dir . '/*.coverage');
            expect($reports)->toHaveCount(1);
            $coverage->merge(unserialize(file_get_contents($reports[0])));
        }
    } finally {
        unlink($dir . '/include/auth.php');
        unlink($dir . '/include/global.php');
        rmdir($dir . '/include');
        foreach (glob($dir . '/*') as $file) {
            unlink($file);
        }
        rmdir($dir);
    }
})->with(array('changepassword'))
    ->with(array(
        'GET' => array('GET', 'scalar', 'missing', 405),
        'GET with body token' => array('GET', 'scalar', 'valid', 405),
        'HEAD' => array('HEAD', 'scalar', 'missing', 405),
        'PUT' => array('PUT', 'scalar', 'valid', 405),
        'missing method' => array('', 'scalar', 'missing', 405),
        'array GET' => array('GET', 'array', 'missing', 400),
        'nested array GET' => array('GET', 'nested', 'missing', 400),
        'array POST' => array('POST', 'array', 'valid', 400),
        'missing token' => array('POST', 'scalar', 'missing', 403),
        'forged token' => array('POST', 'scalar', 'forged', 403),
        'query token' => array('POST', 'scalar', 'query', 403),
        'array token' => array('POST', 'scalar', 'array', 403),
        'valid POST' => array('POST', 'scalar', 'valid', 200),
        'deprecated __csrf_magic field' => array('POST', 'scalar', 'legacy', 200),
    ));

test('profile browser mutations send explicit POST tokens', function () {
    $shim = file_get_contents(dirname(__DIR__, 4) . '/auth_profile.php');
    $template = file_get_contents(dirname(__DIR__, 4) . '/templates/identity_access/account_profile.html.twig');
    expect($shim)->toContain("LegacyPageForwarder::run(\$kernel, __DIR__, 'app.php/account/profile/legacy');")
        ->and($template)->toContain("csrf_token('account_profile_edit')")
        ->and($template)->toContain("csrf_token('account_profile_reset')")
        ->and($template)->toContain("csrf_token('account_profile_logout_everywhere')");
});

test('default action never coerces arrays into executable actions', function ($query, $expected) {
    $root = dirname(__DIR__, 4);
    $program = <<<'PHP'
require $argv[1] . '/lib/html_utility.php';
parse_str($argv[2], $_REQUEST);
register_shutdown_function(function () { echo 'STATUS:' . (http_response_code() ?: 200); });
set_default_action('view');
echo $_REQUEST['action'] . ':';
PHP;
    $process = proc_open(array(PHP_BINARY, '-r', $program, $root, $query), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
    expect(is_resource($process))->toBeTrue();
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    expect(proc_close($process))->toBe(0)->and($stderr)->toBe('')->and($stdout)->toBe($expected);
})->with(array(
    array('action[]=save', 'STATUS:400'),
    array('action[x][]=update_data', 'STATUS:400'),
    array('action[99]=save', 'STATUS:400'),
    array('action=save', 'save:STATUS:200'),
    array('', 'view:STATUS:200'),
));

test('global bootstrap checks action shape and generic mutations before controller dispatch', function () {
    $source = file_get_contents(dirname(__DIR__, 4) . '/include/global.php');
    expect($source)->toContain("cacti_require_post_actions(array('save', 'update_data', 'changepassword'));");
});

test('normal form posts retain the middleware timeout callback before the action guard', function ($token) {
    $root = dirname(__DIR__, 4);
    $program = <<<'PHP'
$config = array('include_path' => $argv[1] . '/include', 'is_web' => true, 'url_path' => '/');
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['REQUEST_URI'] = '/auth_profile.php';
$_REQUEST = array('action' => 'save');
$_POST = $argv[2] === 'missing' ? array() : array('_csrf_token' => 'invalid');
$events = array();
function raise_message($name) { $GLOBALS['events'][] = $name; }
function is_urlencoded($value) { return urldecode($value) !== $value; }
function sanitize_uri($value) { return $value; }
function read_config_option($name, $force = false) { return ''; }
function set_config_option($name, $value, $remote = false) {}
function cacti_log($message, $output = false, $environ = 'CMDPHP', $level = '') {}
session_start();
require $argv[1] . '/lib/html_utility.php';
register_shutdown_function(function () { echo json_encode($GLOBALS['events']); session_destroy(); });
define('POLLER_VERBOSITY_DEBUG', 5);
require $argv[1] . '/include/vendor/autoload.php';
require $argv[1] . '/include/csrf.php';
kadupul_csrf_enforce();
$events[] = 'guard-reached';
cacti_require_post_actions(array('save'));
$events[] = 'mutation-reached';
PHP;
    $process = proc_open(array(PHP_BINARY, '-r', $program, $root, $token), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
    expect(is_resource($process))->toBeTrue();
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);
    if ($exit !== 0) {
        throw new RuntimeException($stderr . $stdout);
    }
    expect($exit)->toBe(0)
        ->and($stderr)->toBe('')
        ->and(json_decode($stdout, true))->toBe(array('csrf_timeout'));
})->with(array('missing', 'invalid'));
