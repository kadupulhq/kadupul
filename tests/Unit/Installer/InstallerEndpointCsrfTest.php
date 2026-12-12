<?php

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

test('installer JSON requires token-protected POST before dispatch', function ($method, $token, $expected) {
    $root = dirname(__DIR__, 3);
    $dir = sys_get_temp_dir() . '/installer-endpoint-' . bin2hex(random_bytes(8));
    foreach (array('install', 'lib', 'include') as $part) {
        mkdir($dir . '/' . $part, 0700, true);
    }
    // Execute an exact copy of the endpoint with an isolated bootstrap, no DB.
    copy($root . '/install/step_json.php', $dir . '/install/step_json.php');
    file_put_contents($dir . '/lib/functions.php', '<?php');
    file_put_contents($dir . '/lib/html_utility.php', '<?php function set_request_var($name, $value) {}');
    // The real bootstrap refuses first (the test below); this stub lets every
    // request through so that the endpoint's own check is what decides.
    file_put_contents($dir . '/include/auth.php', '<?php');
    file_put_contents($dir . '/install/functions.php', '<?php echo "DISPATCH"; exit;');
    $coverage = $this->getTestResultObject()->getCodeCoverage();
    $prelude = '';
    if ($coverage !== null) {
        $prelude = 'define("RRD_TEST_COVERAGE_DIRECTORY",' . var_export($dir, true) . ');'
            . 'define("RRD_TEST_CLI_COVERAGE_COPY",' . var_export($dir . '/install/step_json.php', true) . ');'
            . 'define("RRD_TEST_CLI_COVERAGE_SOURCE",' . var_export($root . '/install/step_json.php', true) . ');'
            . 'require ' . var_export($root . '/tests/Fixtures/rrd-process-coverage.php', true) . ';';
    }
    $program = <<<'PHP'
require $argv[1] . '/include/vendor/autoload.php';
require $argv[1] . '/include/csrf.php';
ini_set('session.use_cookies', '0');
session_save_path(sys_get_temp_dir());
session_id('installer-endpoint-test');
session_start();
register_shutdown_function(static function () { if (session_status() === PHP_SESSION_ACTIVE) session_destroy(); });
$_SESSION = array('sess_user_id' => 42);
$_SERVER['REQUEST_METHOD'] = $argv[3];
$_POST = $_GET = $_REQUEST = array();
if ($argv[4] === 'valid') $_POST['_csrf_token'] = kadupul_csrf_token();
if ($argv[4] === 'legacy') $_POST['__csrf_magic'] = kadupul_csrf_token();
if ($argv[4] === 'header') $_SERVER['HTTP_X_CSRF_TOKEN'] = kadupul_csrf_token();
if ($argv[4] === 'forged') $_POST['_csrf_token'] = 'forged-token';
if ($argv[4] === 'array') $_POST['_csrf_token'] = array(kadupul_csrf_token());
if ($argv[4] === 'nested') $_POST['_csrf_token'] = array(array(kadupul_csrf_token()));
if ($argv[4] === 'query') $_GET['_csrf_token'] = $_REQUEST['_csrf_token'] = kadupul_csrf_token();
register_shutdown_function(function () { echo 'STATUS:' . (http_response_code() ?: 200); });
require $argv[2] . '/install/step_json.php';
PHP;
    try {
        $process = proc_open(array(PHP_BINARY, '-d', 'pcov.directory=/', '-d', 'pcov.exclude=~/(include/vendor|tests)/~', '-r', $prelude . $program, $root, $dir, $method, $token), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        expect(proc_close($process))->toBe(0)->and($stderr)->toBe('')->and($stdout)->toBe($expected);
        if ($coverage !== null) {
            $reports = glob($dir . '/*.coverage');
            expect($reports)->toHaveCount(1);
            $coverage->merge(unserialize(file_get_contents($reports[0])));
        }
    } finally {
        foreach (glob($dir . '/*.coverage') as $report) {
            unlink($report);
        }
        foreach (array('install', 'lib', 'include') as $part) {
            foreach (glob($dir . '/' . $part . '/*') as $file) {
                unlink($file);
            }
            rmdir($dir . '/' . $part);
        }
        rmdir($dir);
    }
})->with(array(
    array('GET', 'missing', 'STATUS:405'),
    array('GET', 'valid', 'STATUS:405'),
    array('HEAD', 'missing', 'STATUS:405'),
    array('POST', 'missing', 'STATUS:403'),
    array('POST', 'forged', 'STATUS:403'),
    array('POST', 'array', 'STATUS:403'),
    array('POST', 'nested', 'STATUS:403'),
    array('POST', 'query', 'STATUS:403'),
    array('POST', 'valid', '{"status":"409","statusText":"Installer moved","responseText":"Reload install.php to review and run the current installation plan."}STATUS:409'),
    array('POST', 'legacy', '{"status":"409","statusText":"Installer moved","responseText":"Reload install.php to review and run the current installation plan."}STATUS:409'),
    array('POST', 'header', '{"status":"409","statusText":"Installer moved","responseText":"Reload install.php to review and run the current installation plan."}STATUS:409'),
));

test('application CSRF bootstrap rejects malformed token shapes', function ($token) {
    $root = dirname(__DIR__, 3);
    $dir = sys_get_temp_dir() . '/csrf-bootstrap-' . bin2hex(random_bytes(8));
    mkdir($dir, 0700);
    $coverage = $this->getTestResultObject()->getCodeCoverage();
    $prelude = '';
    if ($coverage !== null) {
        $prelude = 'define("RRD_TEST_COVERAGE_DIRECTORY",' . var_export($dir, true) . ');'
            . 'define("INSTALLER_CSRF_BOOTSTRAP_COVERAGE",true);'
            . 'require ' . var_export($root . '/tests/Fixtures/rrd-process-coverage.php', true) . ';';
    }
    $program = <<<'PHP'
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = array('_csrf_token' => json_decode($argv[2], true));
$config = array('include_path' => $argv[1] . '/include', 'is_web' => true, 'url_path' => '/');
$_SERVER['REQUEST_URI'] = '/install/step_json.php';
define('POLLER_VERBOSITY_DEBUG', 5);
function raise_message($name) { $GLOBALS['events'][] = $name; }
function validate_redirect_url($url) { return $url; }
function cacti_log(...$args) {}
register_shutdown_function(function () { echo implode(':', $GLOBALS['events'] ?? array()) . ':STATUS:' . (http_response_code() ?: 200); });
require $argv[1] . '/include/vendor/autoload.php';
require $argv[1] . '/include/csrf.php';
// Refused before dispatch: with nobody signed in, the visitor is sent to the login entry with a timeout message.
kadupul_csrf_enforce();
echo 'UNEXPECTED_DISPATCH';
PHP;
    try {
        $process = proc_open(array(PHP_BINARY, '-d', 'pcov.directory=' . $root, '-d', 'pcov.exclude=~/(include/vendor|tests)/~', '-r', $prelude . $program, $root, $token), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        expect(proc_close($process))->toBe(0)->and($stderr)->toBe('')->and($stdout)->toBe('csrf_timeout:STATUS:303');
        if ($coverage !== null) {
            $reports = glob($dir . '/*.coverage');
            expect($reports)->toHaveCount(1);
            $coverage->merge(unserialize(file_get_contents($reports[0])));
        }
    } finally {
        foreach (glob($dir . '/*.coverage') as $report) {
            unlink($report);
        }
        rmdir($dir);
    }
})->with(array('["token"]', '[["token"]]', '17', 'null'));

test('the installer page refuses a POST without a string token before its bootstrap', function ($method, $token, $expected) {
    $root = dirname(__DIR__, 3);
    $dir = sys_get_temp_dir() . '/installer-page-' . bin2hex(random_bytes(8));
    foreach (array('install', 'include') as $part) {
        mkdir($dir . '/' . $part, 0700, true);
    }
    // An exact copy of the page; the bootstrap stand-in only reports that it
    // was reached, because the bootstrap itself validates the token value.
    copy($root . '/install/install.php', $dir . '/install/install.php');
    file_put_contents($dir . '/include/auth.php', '<?php echo "BOOTSTRAP"; exit;');
    $coverage = $this->getTestResultObject()->getCodeCoverage();
    $prelude = '';
    if ($coverage !== null) {
        $prelude = 'define("RRD_TEST_COVERAGE_DIRECTORY",' . var_export($dir, true) . ');'
            . 'define("RRD_TEST_CLI_COVERAGE_COPY",' . var_export($dir . '/install/install.php', true) . ');'
            . 'define("RRD_TEST_CLI_COVERAGE_SOURCE",' . var_export($root . '/install/install.php', true) . ');'
            . 'require ' . var_export($root . '/tests/Fixtures/rrd-process-coverage.php', true) . ';';
    }
    $program = <<<'PHP'
$_SERVER['REQUEST_METHOD'] = $argv[2];
$_POST = $_GET = array();
if ($argv[3] === 'field') $_POST['_csrf_token'] = 'value checked by the bootstrap';
if ($argv[3] === 'legacy') $_POST['__csrf_magic'] = 'value checked by the bootstrap';
if ($argv[3] === 'header') $_SERVER['HTTP_X_CSRF_TOKEN'] = 'value checked by the bootstrap';
if ($argv[3] === 'array') $_POST['_csrf_token'] = array('token');
if ($argv[3] === 'query') $_GET['_csrf_token'] = 'token';
register_shutdown_function(function () { echo ':STATUS:' . (http_response_code() ?: 200); });
require $argv[1] . '/install/install.php';
PHP;
    try {
        $process = proc_open(array(PHP_BINARY, '-d', 'pcov.directory=/', '-d', 'pcov.exclude=~/(include/vendor|tests)/~', '-r', $prelude . $program, $dir, $method, $token), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        expect(proc_close($process))->toBe(0)->and($stderr)->toBe('')->and($stdout)->toBe($expected);
        if ($coverage !== null) {
            $reports = glob($dir . '/*.coverage');
            expect($reports)->toHaveCount(1);
            $coverage->merge(unserialize(file_get_contents($reports[0])));
        }
    } finally {
        foreach (glob($dir . '/*.coverage') as $report) {
            unlink($report);
        }
        foreach (array('install', 'include') as $part) {
            foreach (glob($dir . '/' . $part . '/*') as $file) {
                unlink($file);
            }
            rmdir($dir . '/' . $part);
        }
        rmdir($dir);
    }
})->with(array(
    array('PUT', 'field', ':STATUS:405'),
    array('POST', 'missing', ':STATUS:403'),
    array('POST', 'array', ':STATUS:403'),
    array('POST', 'query', ':STATUS:403'),
    array('POST', 'field', 'BOOTSTRAP:STATUS:200'),
    array('POST', 'legacy', 'BOOTSTRAP:STATUS:200'),
    array('POST', 'header', 'BOOTSTRAP:STATUS:200'),
    array('GET', 'missing', 'BOOTSTRAP:STATUS:200'),
));
