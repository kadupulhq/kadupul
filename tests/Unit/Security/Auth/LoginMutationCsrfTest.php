<?php

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

test('form login validates method and token before reading credentials', function ($authMethod, $method, $query, $token, $status) {
    $root = dirname(__DIR__, 4);
    $dir = sys_get_temp_dir() . '/login-csrf-' . bin2hex(random_bytes(8));
    mkdir($dir, 0700);
    $coverage = $this->getTestResultObject()->getCodeCoverage();
    $prelude = '';
    if ($coverage !== null) {
        $prelude = 'define("PROFILE_SECURITY_TEST_COVERAGE",true);'
            . 'define("RRD_TEST_COVERAGE_DIRECTORY",' . var_export($dir, true) . ');'
            . 'require ' . var_export($root . '/tests/Fixtures/rrd-process-coverage.php', true) . ';';
    }
    $program = <<<'PHP'
require $argv[1] . '/lib/html_utility.php';
require $argv[1] . '/include/vendor/autoload.php';
require $argv[1] . '/include/csrf.php';
function read_config_option($key) { return $key === 'auth_method' ? $GLOBALS['argv'][2] : '0'; }
// Stop at the credential boundary: this test cannot log in or contact LDAP.
function auth_get_username() { echo 'CREDENTIAL_BOUNDARY:'; exit; }
$_SERVER['HTTP_HOST'] = $_SERVER['SERVER_NAME'] = 'kadupul.test';
$_SERVER['REQUEST_METHOD'] = $argv[3];
parse_str($argv[4], $_REQUEST);
$_GET = $argv[3] === 'GET' ? $_REQUEST : array();
$_POST = $argv[3] === 'POST' ? $_REQUEST : array();
// The login form's token is the stateless 'authenticate' token: it needs
// same-origin evidence from the browser and no signed-in session.
$login = in_array($argv[5], array('valid', 'origin', 'referer', 'cross', 'cross-origin', 'no-evidence', 'signed-in'), true);
if ($login) {
    if ($argv[5] === 'valid') $_SERVER['HTTP_SEC_FETCH_SITE'] = 'same-origin';
    if ($argv[5] === 'origin') $_SERVER['HTTP_ORIGIN'] = 'http://kadupul.test';
    if ($argv[5] === 'referer') $_SERVER['HTTP_REFERER'] = 'http://kadupul.test/index.php';
    if ($argv[5] === 'cross') $_SERVER['HTTP_SEC_FETCH_SITE'] = 'cross-site';
    if ($argv[5] === 'cross-origin') $_SERVER['HTTP_ORIGIN'] = 'http://attacker.example';
    if ($argv[5] === 'signed-in') { $_SERVER['HTTP_SEC_FETCH_SITE'] = 'same-origin'; $_SESSION = array('sess_user_id' => 42); }
    // The request object is built from $_SERVER on the first token call.
    $_POST['_csrf_token'] = kadupul_csrf_login_token();
} elseif ($argv[5] === 'invalid') {
    $_POST['_csrf_token'] = 'invalid';
    $_SERVER['HTTP_SEC_FETCH_SITE'] = 'same-origin';
} elseif ($argv[5] === 'legacy') {
    $_SERVER['HTTP_SEC_FETCH_SITE'] = 'same-origin';
    $_POST['__csrf_magic'] = kadupul_csrf_login_token();
} elseif ($argv[5] === 'query') {
    $_SERVER['HTTP_SEC_FETCH_SITE'] = 'same-origin';
    $_GET['_csrf_token'] = $_REQUEST['_csrf_token'] = kadupul_csrf_login_token();
}
register_shutdown_function(function () { echo http_response_code() ?: 200; });
require $argv[1] . '/auth_login.php';
PHP;
    try {
        $process = proc_open(
            array(PHP_BINARY, '-d', 'pcov.directory=' . $root, '-d', 'pcov.exclude=~/(include/vendor|tests)/~', '-r', $prelude . $program, $root, $authMethod, $method, $query, $token),
            array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')),
            $pipes
        );
        expect(is_resource($process))->toBeTrue();
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        expect(proc_close($process))->toBe(0)
            ->and($stderr)->toBe('')
            ->and($stdout)->toBe(($status === 200 ? 'CREDENTIAL_BOUNDARY:' : '') . $status);
        if ($coverage !== null) {
            $reports = glob($dir . '/*.coverage');
            expect($reports)->toHaveCount(1);
            $coverage->merge(unserialize(file_get_contents($reports[0])));
        }
    } finally {
        foreach (glob($dir . '/*') as $file) {
            unlink($file);
        }
        rmdir($dir);
    }
})->with(array(
    'local GET' => array('1', 'GET', 'action=login', 'missing', 405),
    'LDAP GET' => array('3', 'GET', 'action=login', 'missing', 405),
    'domains GET' => array('4', 'GET', 'action=login', 'missing', 405),
    'array GET' => array('1', 'GET', 'action[]=login', 'missing', 400),
    'nested GET' => array('1', 'GET', 'action[x][]=login', 'missing', 400),
    'array POST' => array('1', 'POST', 'action[]=login', 'valid', 400),
    'HEAD' => array('1', 'HEAD', 'action=login', 'missing', 405),
    'PUT' => array('1', 'PUT', 'action=login', 'valid', 405),
    'missing token' => array('1', 'POST', 'action=login', 'missing', 403),
    'invalid token' => array('1', 'POST', 'action=login', 'invalid', 403),
    'query token' => array('1', 'POST', 'action=login', 'query', 403),
    'referer evidence' => array('1', 'POST', 'action=login', 'referer', 200),
    'origin evidence' => array('1', 'POST', 'action=login', 'origin', 200),
    'deprecated __csrf_magic field' => array('1', 'POST', 'action=login', 'legacy', 200),
    'cross-site Sec-Fetch-Site' => array('1', 'POST', 'action=login', 'cross', 403),
    'cross-site Origin' => array('1', 'POST', 'action=login', 'cross-origin', 403),
    'no same-origin evidence' => array('1', 'POST', 'action=login', 'no-evidence', 403),
    'signed-in session' => array('1', 'POST', 'action=login', 'signed-in', 403),
    'valid local POST' => array('1', 'POST', 'action=login', 'valid', 200),
    'valid LDAP POST' => array('3', 'POST', 'action=login', 'valid', 200),
    'valid domains POST' => array('4', 'POST', 'action=login', 'valid', 200),
    'login page GET' => array('1', 'GET', '', 'missing', 200),
    'server Basic GET' => array('2', 'GET', '', 'missing', 200),
    'server Basic explicit action' => array('2', 'GET', 'action=login', 'missing', 200),
));
