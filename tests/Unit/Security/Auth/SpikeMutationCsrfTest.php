<?php

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

test('spike removal requires explicit POST intent before RRD access', function ($method, $token, $spikeMethod, $expected, $dryrun = false, $graph = '2') {
    $root = dirname(__DIR__, 4);
    $dir = sys_get_temp_dir() . '/spike-csrf-' . bin2hex(random_bytes(8));
    mkdir($dir . '/include', 0700, true);
    mkdir($dir . '/lib', 0700);
    file_put_contents($dir . '/include/auth.php', '<?php');
    file_put_contents($dir . '/lib/spikekill.php', '<?php');
    // This request never reaches RRDtool; the path check is the unit under test in RrdPathContainmentTest.
    file_put_contents($dir . '/lib/rrd.php', '<?php function rrd_check_path($path, $rra_base = null, $logopt = null) { return true; }');
    $program = <<<'PHP'
require $argv[1] . '/include/vendor/autoload.php';
require $argv[1] . '/include/csrf.php';
require $argv[1] . '/lib/html_utility.php';
require $argv[1] . '/include/global_constants.php';
function __($text, ...$args) { return $args ? vsprintf($text, $args) : $text; }
function read_config_option($name) { return ''; }
function cacti_sizeof($value) { return is_array($value) ? count($value) : 0; }
function is_realm_allowed($realm) { return true; }
// Keep the positive-ID guard independent of the authorization decision.
function is_graph_allowed($id) { return (int) $id !== 3; }
function db_fetch_assoc_prepared(...$args) { return array(array('local_data_id' => 2)); }
function get_data_source_path(...$args) { return '/isolated/fixture.rrd'; }
class spikekill {
    public $dryrun;
    public $html;
    public function __construct(...$args) {}
    public function remove_spikes() { echo $this->dryrun ? 'DRYRUN' : 'MUTATION'; exit; }
}
$config = array('base_path' => getcwd());
ini_set('session.use_cookies', '0');
session_save_path(sys_get_temp_dir());
session_id('spike-csrf-test');
session_start();
register_shutdown_function(static function () { if (session_status() === PHP_SESSION_ACTIVE) session_destroy(); });
$_SESSION = array('sess_user_id' => 42);
$_SERVER['REQUEST_METHOD'] = $argv[2];
$_REQUEST = array('local_graph_id' => $argv[6]);
if ($argv[5] === 'true') $_REQUEST['dryrun'] = 'true';
$spikeMethod = json_decode($argv[4], true);
if ($spikeMethod !== null) $_REQUEST['method'] = $spikeMethod;
$_POST = $argv[2] === 'POST' ? $_REQUEST : array();
if ($argv[3] === 'valid') $_POST['_csrf_token'] = kadupul_csrf_token();
if ($argv[3] === 'legacy') $_POST['__csrf_magic'] = kadupul_csrf_token();
if ($argv[3] === 'query') $_GET['_csrf_token'] = $_REQUEST['_csrf_token'] = kadupul_csrf_token();
if ($argv[3] === 'array') $_POST['_csrf_token'] = array('bad');
if ($argv[3] === 'forged') $_POST['_csrf_token'] = 'forged-token';
register_shutdown_function(function () { echo 'STATUS:' . (http_response_code() ?: 200); });
require $argv[1] . '/spikekill.php';
PHP;
    $coverage = $this->getTestResultObject()->getCodeCoverage();
    if ($coverage !== null) {
        $program = 'define("SPIKE_CSRF_TEST_COVERAGE",true);'
            . 'define("RRD_TEST_COVERAGE_DIRECTORY",' . var_export($dir, true) . ');'
            . 'require ' . var_export($root . '/tests/Fixtures/rrd-process-coverage.php', true) . ';' . $program;
    }
    try {
        $process = proc_open(array(PHP_BINARY, '-d', 'pcov.directory=' . $root, '-d', 'pcov.exclude=~/(include/vendor|tests)/~', '-r', $program, $root, $method, $token, json_encode($spikeMethod, JSON_THROW_ON_ERROR), json_encode($dryrun, JSON_THROW_ON_ERROR), $graph), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, $dir);
        if (!is_resource($process)) {
            throw new RuntimeException('Unable to start the isolated spike-removal request process.');
        }
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($process) !== 0 || $stderr !== '') {
            throw new RuntimeException($stderr . $stdout);
        }
        $denied = $graph !== '2' && $token === 'valid' && $method === 'POST'
            ? json_encode(array('local_graph_id' => $graph === '0' ? '0' : (int) $graph, 'results' => 'Graph access denied'))
            : '';
        expect($stdout)->toBe(($expected === 200 ? ($dryrun ? 'DRYRUN' : 'MUTATION') : $denied) . 'STATUS:' . $expected);
        if ($coverage !== null) {
            foreach (glob($dir . '/*.coverage') as $file) {
                $coverage->merge(unserialize(file_get_contents($file)));
            }
        }
    } finally {
        unlink($dir . '/include/auth.php');
        unlink($dir . '/lib/spikekill.php');
        rmdir($dir . '/include');
        rmdir($dir . '/lib');
        foreach (glob($dir . '/*.coverage') as $file) {
            unlink($file);
        }
        rmdir($dir);
    }
})->with(array(
    array('GET', 'missing', 'stddev', 405),
    array('GET', 'valid', 'stddev', 405),
    array('GET', 'missing', null, 405),
    array('HEAD', 'missing', 'stddev', 405),
    array('PUT', 'missing', 'stddev', 405),
    array('', 'missing', 'stddev', 405),
    array('POST', 'missing', 'stddev', 403),
    array('POST', 'query', 'stddev', 403),
    array('POST', 'array', 'stddev', 403),
    array('POST', 'forged', 'stddev', 403),
    array('POST', 'valid', array('stddev'), 400),
    array('POST', 'valid', 'stddev', 200),
    array('POST', 'valid', 'float', 200),
    array('POST', 'valid', 'variance', 200),
    array('POST', 'valid', 'fill', 200),
    array('POST', 'valid', null, 200),
    array('GET', 'missing', 'stddev', 405, true),
    array('POST', 'missing', 'stddev', 403, true),
    array('POST', 'valid', 'stddev', 200, true),
    array('POST', 'valid', 'stddev', 403, false, '3'),
    array('POST', 'valid', 'stddev', 403, true, '3'),
    array('POST', 'valid', 'stddev', 403, false, '0'),
    array('POST', 'valid', 'stddev', 403, false, '-1'),
));
