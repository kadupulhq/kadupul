<?php

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

function runBulkMutationRequest($test, $controller, $method, $token, $action = 'actions')
{
    $root = dirname(__DIR__, 4);
    $dir = sys_get_temp_dir() . '/bulk-csrf-' . bin2hex(random_bytes(8));
    mkdir($dir . '/include', 0700, true);
    file_put_contents($dir . '/include/auth.php', '<?php');
    $program = <<<'PHP'
require $argv[1] . '/include/vendor/autoload.php';
require $argv[1] . '/include/csrf.php';
require $argv[1] . '/lib/html_utility.php';
require $argv[1] . '/include/global_constants.php';
function __($value) { return $value; }
function read_config_option($name) { return ''; }
function cacti_sizeof($value) { return is_array($value) ? count($value) : 0; }
function sanitize_unserialize_selected_items($value) { echo 'SELECTION'; exit; }
function top_header() { echo 'READ'; exit; }
ini_set('session.use_cookies', '0');
session_save_path(sys_get_temp_dir());
session_id('bulk-csrf-test');
session_start();
register_shutdown_function(static function () { if (session_status() === PHP_SESSION_ACTIVE) session_destroy(); });
$_SESSION = array('sess_user_id' => 42);
$_SERVER['REQUEST_METHOD'] = $argv[3];
$_REQUEST = array('action' => json_decode($argv[5], true), 'selected_items' => 'fixture', 'drp_action' => '1');
$_POST = $argv[3] === 'POST' ? $_REQUEST : array();
$_GET = $argv[3] === 'GET' ? $_REQUEST : array();
if ($argv[4] === 'valid') $_POST['_csrf_token'] = kadupul_csrf_token();
if ($argv[4] === 'legacy') $_POST['__csrf_magic'] = kadupul_csrf_token();
if ($argv[4] === 'query') $_GET['_csrf_token'] = $_REQUEST['_csrf_token'] = kadupul_csrf_token();
if ($argv[4] === 'array') $_POST['_csrf_token'] = array('bad');
if ($argv[4] === 'forged') $_POST['_csrf_token'] = 'forged-token';
register_shutdown_function(function () { echo 'STATUS:' . (http_response_code() ?: 200); });
require $argv[1] . '/' . $argv[2];
PHP;
    $coverage = $test->getTestResultObject()->getCodeCoverage();
    if ($coverage !== null) {
        $program = 'define("BULK_CSRF_CONTROLLER",' . var_export($root . '/' . $controller, true) . ');'
            . 'define("RRD_TEST_COVERAGE_DIRECTORY",' . var_export($dir, true) . ');'
            . 'require ' . var_export($root . '/tests/Fixtures/rrd-process-coverage.php', true) . ';' . $program;
    }
    try {
        $process = proc_open(array(PHP_BINARY, '-d', 'pcov.directory=' . $root, '-d', 'pcov.exclude=~/(include/vendor|tests)/~', '-r', $program, $root, $controller, $method, $token, json_encode($action)), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, $dir);
        if (!is_resource($process)) {
            throw new RuntimeException('Unable to start the isolated bulk request process.');
        }
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($process) !== 0 || $stderr !== '') {
            throw new RuntimeException($stderr . $stdout);
        }
        if ($coverage !== null) {
            foreach (glob($dir . '/*.coverage') as $file) {
                $coverage->merge(unserialize(file_get_contents($file)));
            }
        }
        return $stdout;
    } finally {
        unlink($dir . '/include/auth.php');
        rmdir($dir . '/include');
        foreach (glob($dir . '/*.coverage') as $file) {
            unlink($file);
        }
        rmdir($dir);
    }
}

// sites.php, host.php, links.php, color.php, color_templates.php,
// gprint_presets.php, vdef.php, cdef.php, automation_templates.php,
// automation_snmp.php and data_source_profiles.php use Symfony; their framework and HTTP tests
// cover POST/CSRF rejection and GET navigation.
test('bulk controllers reject unprotected confirmation requests before dispatch', function ($controller, $method, $token, $action, $status) {
    expect(runBulkMutationRequest($this, $controller, $method, $token, $action))->toBe('STATUS:' . $status);
})->with(array(
    'aggregate_graphs.php', 'aggregate_templates.php', 'automation_devices.php',
    'automation_graph_rules.php', 'automation_networks.php',
    'automation_tree_rules.php',
    'data_debug.php', 'data_queries.php',
    'data_sources.php', 'data_templates.php',
    'graphs.php', 'host_templates.php', 'managers.php',
    'pollers.php', 'tree.php', 'user_domains.php',
))->with(array(
    array('GET', 'missing', 'actions', 405),
    array('GET', 'valid', 'actions', 405),
    array('HEAD', 'missing', 'actions', 405),
    array('PUT', 'missing', 'actions', 405),
    array('', 'missing', 'actions', 405),
    array('GET', 'missing', array('actions'), 400),
    array('POST', 'valid', array(array('actions')), 400),
    array('POST', 'missing', 'actions', 403),
    array('POST', 'query', 'actions', 403),
    array('POST', 'array', 'actions', 403),
    array('POST', 'forged', 'actions', 403),
));

// Palette selection and navigation now run through the actual Symfony forms.
// tests/Symfony/palette_color_review_http.py checks Origin/CSRF and expired POST.
