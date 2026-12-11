<?php

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

test('realtime controller validates permissions and identifiers before using shell-free poller arguments', function ($id, $step, $hash, $status, $expected, $action = 'init', $stepSource = 'setting', $realmAllowed = true, $graphAllowed = true, $userId = 42, $imageFormat = null, $guestId = 0) {
    $root = dirname(__DIR__, 3);
    $dir = sys_get_temp_dir() . '/realtime-exec-' . bin2hex(random_bytes(8));
    mkdir($dir . '/include', 0700, true);
    mkdir($dir . '/lib', 0700);
    mkdir($dir . '/cache', 0700);
    file_put_contents($dir . '/cache/user_abc123_lgi_7.png', 'authorized-cache-sentinel');
    file_put_contents($dir . '/include/auth.php', '<?php');
    file_put_contents($dir . '/lib/rrd.php', '<?php');
    $program = <<<'PHP'
$_SERVER['SCRIPT_FILENAME'] = $argv[1] . '/graph_realtime.php';
$_SERVER['SCRIPT_NAME'] = '/graph_realtime.php';
$_SERVER['REQUEST_URI'] = '/graph_realtime.php';
require $argv[1] . '/include/global_constants.php';
require $argv[1] . '/lib/html_utility.php';
function cacti_sizeof($value) { return is_array($value) ? count($value) : 0; }
function die_html_input_error(...$args) { http_response_code(400); exit; }
function read_user_setting($name, $default = null) {
    return $name === 'realtime_interval' ? $GLOBALS['step'] : $default;
}
function read_config_option($name) {
    return $name === 'path_php_binary' ? '/php path/php' : getcwd() . '/cache';
}
function db_fetch_row_prepared(...$args) { return array(); }
function db_fetch_cell_prepared(...$args) { return '1'; }
function get_guest_account() { return $GLOBALS['guestId']; }
function is_realm_allowed($realm) { return $realm === 25 && $GLOBALS['realmAllowed']; }
function is_graph_allowed($id, $user) { return $id === 7 && $user === $GLOBALS['userId'] && $GLOBALS['graphAllowed']; }
function __($message) { return $message; }
function cacti_log(...$args) {}
function cacti_exec($binary, $args, &$output, $timeout) {
    if ($binary !== '/php path/php' || $timeout !== null || $args !== array(
        '-q', '/application path/poller_realtime.php', '--graph=7', '--interval=' . (int) $GLOBALS['step'],
        '--poller_id=' . $_SESSION['sess_realtime_hash'])) {
        throw new RuntimeException('Unexpected poller command');
    }
    $GLOBALS['called'] = true;
    $output = array('poller diagnostic must not leak into response');
    return $GLOBALS['status'];
}
function rrdtool_function_graph(...$args) { $GLOBALS['rendered'] = true; $GLOBALS['format'] = $args[2]['image_format']; exit; }
$config = array('base_path' => '/application path', 'include_path' => $argv[1] . '/include', 'is_web' => false);
$_SERVER['REQUEST_METHOD'] = 'GET';
require $argv[1] . '/include/csrf.php';
$step = json_decode($argv[3], true);
$status = (int) $argv[5];
$realmAllowed = json_decode($argv[8], true);
$graphAllowed = json_decode($argv[9], true);
$userId = (int) $argv[10];
$guestId = (int) $argv[12];
$action = $argv[6];
$_SESSION = array('sess_user_id' => $userId, 'sess_realtime_hash' => json_decode($argv[4], true));
$_REQUEST = array('action' => $argv[6], 'local_graph_id' => json_decode($argv[2], true));
if ($argv[7] === 'request') $_REQUEST['ds_step'] = $step;
if ($argv[7] === 'session') $_SESSION['sess_realtime_ds_step'] = $step;
if ($argv[11] !== 'null') $_REQUEST['image_format'] = json_decode($argv[11], true);
$called = false;
$rendered = false;
register_shutdown_function(function () {
    $body = '';
    while (ob_get_level()) $body = ob_get_clean() . $body;
    echo json_encode(array('status' => http_response_code() ?: 200, 'called' => $GLOBALS['called'], 'rendered' => $GLOBALS['rendered']) + (isset($_REQUEST['image_format']) ? array('format' => $GLOBALS['format'] ?? null) : array()) + ($GLOBALS['action'] === 'view' ? array('cache' => $body) : array()));
});
ob_start();
require $argv[1] . '/graph_realtime.php';
PHP;
    $coverage = $this->getTestResultObject()->getCodeCoverage();
    if ($coverage !== null) {
        $program = 'define("REALTIME_EXEC_TEST_COVERAGE", true);'
            . 'define("RRD_TEST_COVERAGE_DIRECTORY",' . var_export($dir, true) . ');'
            . 'require ' . var_export($root . '/tests/Fixtures/rrd-process-coverage.php', true) . ';' . $program;
    }
    try {
        $process = proc_open(
            array(PHP_BINARY, '-d', 'pcov.directory=' . $root,
                '-d', 'pcov.exclude=~/(include/vendor|tests)/~', '-r', $program, $root,
                json_encode($id), json_encode($step), json_encode($hash), (string) $status, $action, $stepSource,
                json_encode($realmAllowed), json_encode($graphAllowed), (string) $userId, json_encode($imageFormat), (string) $guestId),
            array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')),
            $pipes,
            $dir
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Unable to start realtime controller probe');
        }
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($process) !== 0 || $stderr !== '') {
            throw new RuntimeException($stderr . $stdout);
        }
        expect(json_decode($stdout, true, 512, JSON_THROW_ON_ERROR))->toBe(array(
            'status' => $expected,
            'called' => in_array($expected, array(200, 503), true) && $action !== 'view',
            'rendered' => $expected === 200 && $action !== 'view',
        ) + ($imageFormat !== null ? array('format' => strtolower($imageFormat) === 'svg' ? 'svg+xml' : 'png') : array())
            + ($action === 'view' ? array('cache' => $expected === 200 ? base64_encode('authorized-cache-sentinel') : '') : array()));
        if ($coverage !== null) {
            foreach (glob($dir . '/*.coverage') as $file) {
                $coverage->merge(unserialize(file_get_contents($file)));
            }
        }
    } finally {
        unlink($dir . '/include/auth.php');
        unlink($dir . '/lib/rrd.php');
        rmdir($dir . '/include');
        rmdir($dir . '/lib');
        unlink($dir . '/cache/user_abc123_lgi_7.png');
        rmdir($dir . '/cache');
        foreach (glob($dir . '/*.coverage') as $file) {
            unlink($file);
        }
        rmdir($dir);
    }
})->with(array(
    'guest denied realm before poller' => array('7', '10', 'abc123', 0, 403, 'init', 'setting', false, true, 42, null, 42),
    'guest denied graph before poller' => array('7', '10', 'abc123', 0, 403, 'init', 'setting', true, false, 42, null, 42),
    'guest denied realm before cache' => array('7', '10', 'abc123', 0, 403, 'view', 'setting', false, true, 42, null, 42),
    'guest denied graph before cache' => array('7', '10', 'abc123', 0, 403, 'view', 'setting', true, false, 42, null, 42),
    'guest denied default page' => array('7', '10', 'abc123', 0, 403, '', 'setting', false, true, 42, null, 42),
    'authorized guest poller' => array('7', '10', 'abc123', 0, 200, 'init', 'setting', true, true, 42, null, 42),
    'authorized guest cache' => array('7', '10', 'abc123', 0, 200, 'view', 'setting', true, true, 42, null, 42),
    'missing identity cannot start poller' => array('7', '10', 'abc123', 0, 403, 'init', 'setting', true, true, 0),
    'missing guest never bypasses realm' => array('7', '10', 'abc123', 0, 403, 'init', 'setting', false, true, 42, null, 0),
    array('7', '10', 'abc123', 0, 200, 'init', 'setting', true, true, 42, 'unexpected'),
    array('7', '10', 'abc123', 0, 200, 'init', 'setting', true, true, 42, 'svg'),
    array('7', '10', 'abc123', 0, 200, 'init', 'setting', true, true, 42, 'PNG'),
    array('7', '10', 'abc123', 0, 200, 'init', 'setting', true, true, 42, 'png'),
    array('7', '10', 'abc_123-DEF', 0, 200),
    array('7', '1', str_repeat('a', 64), 0, 200),
    array('7', '120', 'abc123', 0, 200),
    array('7', '10', 'abc123', 0, 200, 'init', 'request'),
    array('7', '10', 'abc123', 0, 200, 'init', 'session'),
    array('7', '10; echo injected', 'abc123', 0, 400, 'init', 'request'),
    array('7', '10; echo injected', 'abc123', 0, 400, 'init', 'session'),
    array('7', '10', 'abc123', 0, 200, 'timespan'),
    array('7', '10', 'abc123', 0, 200, 'interval'),
    array('7', '10', 'abc123', 0, 200, 'countdown'),
    array('7', '10', 'abc123', 0, 403, 'init', 'setting', true, false),
    array('7', '10', 'abc123', 0, 403, 'init', 'setting', false, true, 2),
    array('7', '10', 'abc123', 0, 403, 'view', 'setting', true, false),
    array('7', '10', 'abc123', 7, 503),
    array('7', '10', 'abc123', 255, 503),
    array('7', '10', 'abc123', 1, 503),
    array('', '10', 'abc123', 0, 400),
    array(null, '10', 'abc123', 0, 400),
    array('0', '10', 'abc123', 0, 400),
    array('-1', '10', 'abc123', 0, 400),
    array(array('7'), '10', 'abc123', 0, 400),
    array('7; echo injected', '10', 'abc123', 0, 400),
    array('7', '10; echo injected', 'abc123', 0, 400),
    array('7', '$(echo injected)', 'abc123', 0, 400),
    array('7', array('10'), 'abc123', 0, 400),
    array('7', '0', 'abc123', 0, 400),
    array('7', '-1', 'abc123', 0, 400),
    array('7', '10', '../outside', 0, 400),
    array('7', '10', '../outside', 0, 400, 'view'),
    array('7', '10', array('abc'), 0, 400, 'view'),
    array(null, '10', 'abc123', 0, 400, 'view'),
    array(array(), '10', 'abc123', 0, 400, 'view'),
    array('7', '10', 'abc123', 0, 200, 'view'),
    array('7', '10', 'abc; echo injected', 0, 400),
    array('7', '10', "abc\n", 0, 400),
    array('7', '10', array('abc'), 0, 400),
    array('7', '10', '', 0, 400),
    array('7', '10', str_repeat('a', 65), 0, 400),
));

test('standalone realtime poller propagates cache and worker outcomes', function ($mode, $expected) {
    $root = dirname(__DIR__, 3);
    $dir = sys_get_temp_dir() . '/realtime-cache-' . bin2hex(random_bytes(8));
    mkdir($dir . '/include', 0700, true);
    mkdir($dir . '/lib', 0700);
    mkdir($dir . '/cache', 0700);
    $dir = realpath($dir);
    copy($root . '/poller_realtime.php', $dir . '/poller_realtime.php');
    copy($root . '/cmd_realtime.php', $dir . '/cmd_realtime.php');
    foreach (array('poller', 'data_query', 'rrd', 'snmp', 'ping') as $library) {
        file_put_contents($dir . '/lib/' . $library . '.php', '<?php');
    }
    $bootstrap = <<<'PHP'
<?php
$config = array('base_path' => dirname(__DIR__), 'library_path' => dirname(__DIR__) . '/lib');
function cacti_sizeof($value) { return is_array($value) ? count($value) : 0; }
function cacti_count($value) { return cacti_sizeof($value); }
function read_config_option($key) {
    if ($key === 'realtime_cache_path') return dirname(__DIR__) . '/' . (getenv('REALTIME_CACHE_FIXTURE') === 'missing' ? 'missing' : 'cache');
    if ($key === 'path_php_binary') return PHP_BINARY;
    return 1;
}
function cacti_log($message) { echo $message; }
function db_fetch_assoc_prepared(...$args) { return array(); }
function db_close() { echo 'DB_CLOSED'; }
function rrd_close(...$args) { echo 'RRD_CLOSED'; }
function rrd_init(...$args) {
    if (getenv('REALTIME_CACHE_FIXTURE') !== 'worker_success') throw new RuntimeException('Failed poller reached RRD initialization');
    echo 'RRD_STARTED';
    return true;
}
function cacti_exec($binary, $arguments, &$output, $timeout) {
    if ($binary !== PHP_BINARY || $arguments !== array('-q', dirname(__DIR__) . '/cmd_realtime.php', 'abc123', '7', '10') || $timeout !== null) {
        throw new RuntimeException('Wrong worker invocation');
    }
    if (getenv('REALTIME_CACHE_FIXTURE') === 'worker_success') return 0;
    $child = proc_open(array_merge(array($binary), $arguments), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
    if (!is_resource($child)) throw new RuntimeException('Cannot launch real cmd_realtime');
    $output = array(stream_get_contents($pipes[1]));
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($child);
    if ($error !== '' || strpos($output[0], 'No local_graph_id found') === false) throw new RuntimeException($error . implode('', $output));
    echo 'WORKER_STATUS:' . $status;
    return $status;
}
PHP;
    $coverage = $this->getTestResultObject()->getCodeCoverage();
    if ($coverage !== null) {
        $bootstrap .= "\n" . 'if (basename($_SERVER["argv"][0]) === "poller_realtime.php") {'
            . 'define("RRD_TEST_CLI_COVERAGE_COPY", ' . var_export($dir . '/poller_realtime.php', true) . ');'
            . 'define("RRD_TEST_CLI_COVERAGE_SOURCE", ' . var_export($root . '/poller_realtime.php', true) . ');'
            . 'define("RRD_TEST_COVERAGE_DIRECTORY", ' . var_export($dir, true) . ');'
            . 'require ' . var_export($root . '/tests/Fixtures/rrd-process-coverage.php', true) . ';}';
    }
    file_put_contents($dir . '/include/cli_check.php', $bootstrap);
    try {
        if ($mode === 'cache') {
            chmod($dir . '/cache', 0500);
            clearstatcache(true, $dir . '/cache');
            if (is_writable($dir . '/cache')) {
                $this->markTestSkipped('This execution user can write a read-only directory');
            }
        }
        $environment = getenv();
        $environment['REALTIME_CACHE_FIXTURE'] = $mode;
        $process = proc_open(
            array(PHP_BINARY, '-d', 'pcov.directory=' . dirname($dir),
                '-d', 'pcov.exclude=~/(include/vendor|tests)/~', $dir . '/poller_realtime.php',
                '--graph=7', '--interval=10', '--poller_id=abc123'),
            array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')),
            $pipes,
            $dir,
            $environment
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Unable to start standalone realtime poller');
        }
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        expect(proc_close($process))->toBe($expected);
        expect($stderr)->toBe('');
        if ($mode === 'worker_failure') {
            expect($stdout)->toContain('WORKER_STATUS:255', 'Realtime worker failed with exit status 255', 'DB_CLOSED');
            expect($stdout)->not->toContain('RRD_STARTED');
        } elseif ($mode === 'worker_success') {
            expect($stdout)->toBe('RRD_STARTEDRRD_CLOSEDDB_CLOSED');
        } else {
            expect($stdout)->toContain($mode === 'cache' ? 'is Not Writable!' : 'Does Not Exist!');
        }
        if ($coverage !== null) {
            foreach (glob($dir . '/*.coverage') as $file) {
                $coverage->merge(unserialize(file_get_contents($file)));
            }
        }
    } finally {
        chmod($dir . '/cache', 0700);
        rmdir($dir . '/cache');
        unlink($dir . '/poller_realtime.php');
        unlink($dir . '/cmd_realtime.php');
        unlink($dir . '/include/cli_check.php');
        foreach (array('poller', 'data_query', 'rrd', 'snmp', 'ping') as $library) {
            unlink($dir . '/lib/' . $library . '.php');
        }
        foreach (glob($dir . '/*.coverage') as $file) {
            unlink($file);
        }
        rmdir($dir . '/include');
        rmdir($dir . '/lib');
        rmdir($dir);
    }
})->with(array(array('missing', 1), array('cache', 2), array('worker_failure', 1), array('worker_success', 0)));
