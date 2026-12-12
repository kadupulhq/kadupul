<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/*
 * The log exclusion filter hides lines from users who are not log
 * administrators. When the pattern fails on a line instead of matching or
 * not matching, the line stays hidden.
 */

namespace ClogExcludeFailureTest;

require_once dirname(__DIR__, 3) . '/Helpers/PhpSource.php';

if (!function_exists(__NAMESPACE__ . '\clog_line_is_excluded')) {
    $source = file_get_contents(dirname(__DIR__, 4) . '/lib/clog_webapi.php');

    // test-only eval of source read from this repository, not external input
    eval('namespace ' . __NAMESPACE__ . '; ' . \test_php_function_source($source, 'clog_line_is_excluded')); // nosemgrep: php.lang.security.eval-use.eval-use
    // test-only eval of source read from this repository, not external input
    // the shipped validator, not a stand-in: it returns true or an error message, never false
    // test-only eval of source read from this repository, not external input
    eval('namespace ' . __NAMESPACE__ . '; ' . \test_php_function_source(file_get_contents(dirname(__DIR__, 4) . '/lib/html_utility.php'), 'validate_is_regex')); // nosemgrep: php.lang.security.eval-use.eval-use
    // test-only eval of source read from this repository, not external input
    eval('namespace ' . __NAMESPACE__ . '; ' . \test_php_function_source(file_get_contents(dirname(__DIR__, 4) . '/lib/html_utility.php'), 'regex_usable_error')); // nosemgrep: php.lang.security.eval-use.eval-use
    // test-only eval of source read from this repository, not external input
    eval('namespace ' . __NAMESPACE__ . '; ' . \test_php_function_source(file_get_contents(dirname(__DIR__, 4) . '/lib/html_utility.php'), 'bounded_preg_match')); // nosemgrep: php.lang.security.eval-use.eval-use
}

function __($text, ...$arguments)
{
    return $arguments ? vsprintf($text, $arguments) : $text;
}

beforeEach(function () {
    $this->savedIni = array('pcre.jit' => ini_get('pcre.jit'), 'pcre.backtrack_limit' => ini_get('pcre.backtrack_limit'));
});

afterEach(function () {
    foreach ($this->savedIni as $name => $value) {
        ini_set($name, $value);
    }
});

test('the exclusion filter hides matching lines and keeps the rest', function () {
    expect(clog_line_is_excluded('/SNMP community/', 'SNMP community changed'))->toBeTrue()
        ->and(clog_line_is_excluded('/SNMP community/', 'Poller finished'))->toBeFalse();
});

test('a line the exclusion pattern fails on stays hidden', function () {
    ini_set('pcre.jit', '0');
    ini_set('pcre.backtrack_limit', '10');

    expect(clog_line_is_excluded('/(a+)+c$/', str_repeat('a', 30) . 'bc'))->toBeTrue()
        ->and(preg_last_error())->toBe(PREG_BACKTRACK_LIMIT_ERROR);
});

test('the shipped validator reports a problem as a message, so the filter must compare with true', function () {
    expect(validate_is_regex('/SNMP community/'))->toBeTrue()
        ->and(validate_is_regex('Admin|Login'))->toBeTrue()
        ->and(validate_is_regex('/a;b/'))->toBeString()
        ->and(validate_is_regex(str_repeat('a', 51)))->toBeString();
});

test('an exclusion pattern that validates but can not be applied is reported', function (string $pattern, ?string $needle) {
    /* the exclusion pattern is applied as written */
    $error = regex_usable_error($pattern, '');

    $needle === null ? expect($error)->toBeNull() : expect($error)->toBeString()->toContain($needle);
})->with(array(
    'delimited' => array('/SNMP community/', null),
    'delimited with an alternation' => array('/(Admin|Login)/', null),
    /* validates without delimiters, but is applied as written and does not compile */
    'undelimited' => array('Admin|Login', 'compiled'),
    'semicolon' => array('/a;b/', 'semicolon'),
    'too long' => array('/' . str_repeat('a', 60) . '/', '50 characters'),
));

/*
 * The shipped clog_view_logfile() for a user who is not a log administrator,
 * so the exclusion branch runs where it ships. Page chrome, request storage
 * and the log reader are replaced at their boundary.
 */
function clog_exclude_native_view(string $exclude, array $lines, bool $admin = false): array
{
    require_once dirname(__DIR__, 3) . '/Helpers/ChildProcessCoverage.php';
    $root = dirname(__DIR__, 4);
    $program = <<<'PHP'
$scenario = json_decode($argv[2], true, 512, JSON_THROW_ON_ERROR);
$config = array('url_path' => '/app/');
$_REQUEST = array('page' => 1, 'tail_lines' => 50, 'message_type' => -1, 'filename' => 'cacti.log', 'refresh' => 0, 'reverse' => 0, 'matches' => 1, 'rfilter' => '');
function __($text, ...$arguments) { return $arguments ? vsprintf($text, $arguments) : $text; }
function __esc($text, ...$arguments) { return htmlspecialchars(__($text, ...$arguments), ENT_QUOTES); }
function clog_admin() { global $scenario; return $scenario['admin']; }
function read_config_option($name, $force = false) {
    global $scenario;
    return array('path_cactilog' => sys_get_temp_dir() . '/cacti.log', 'clog_exclude' => $scenario['exclude'])[$name] ?? '';
}
function validate_store_request_vars($filters, $session = '') {}
function kill_session_var($name) {}
function set_request_var($name, $value) { $_REQUEST[$name] = $value; }
function load_current_session_value($name, $session, $default) {}
function get_request_var($name) { return $_REQUEST[$name] ?? ''; }
function get_nfilter_request_var($name, $default = '') { return $_REQUEST[$name] ?? $default; }
function isset_request_var($name) { return isset($_REQUEST[$name]); }
function html_escape_request_var($name) { return htmlspecialchars((string) get_request_var($name), ENT_QUOTES); }
function set_page_refresh($refresh) {}
function general_header() {}
function bottom_footer() {}
function html_start_box(...$arguments) {}
function html_end_box(...$arguments) {}
function html_nav_bar(...$arguments) { return ''; }
function api_plugin_is_enabled($plugin) { return false; }
function api_plugin_hook_function($name, $data = null) { return $data; }
function cacti_sizeof($value) { return is_countable($value) ? count($value) : 0; }
function cacti_count($value) { return cacti_sizeof($value); }
function db_fetch_assoc($sql) { return array(); }
function html_escape($text) { return htmlspecialchars((string) $text, ENT_QUOTES); }
$GLOBALS['logged'] = array();
function cacti_log($message, ...$arguments) { $GLOBALS['logged'][] = $message; }
require_once $argv[1] . '/tests/Helpers/PhpSource.php';
// test-only eval of source read from this repository, not external input
eval(test_php_function_source(file_get_contents($argv[1] . '/lib/html_utility.php'), 'validate_is_regex'));
// test-only eval of source read from this repository, not external input
eval(test_php_function_source(file_get_contents($argv[1] . '/lib/html_utility.php'), 'regex_usable_error'));
// test-only eval of source read from this repository, not external input
eval(test_php_function_source(file_get_contents($argv[1] . '/lib/html_utility.php'), 'bounded_preg_match'));
class CactiSecureHeaders { public static function getNonceAttribute() { return ''; } }
$log_tail_lines = array(50 => '50 Lines');
$page_refresh_interval = array(0 => 'Never');
function tail_file($file, $lines, $type, $filter, &$page, &$total) {
    global $scenario;
    $total = count($scenario['lines']);
    return $scenario['lines'];
}
require $argv[1] . '/include/global_constants.php';
require $argv[1] . '/lib/clog_webapi.php';
ini_set('pcre.jit', '0');
/* low enough for the nested quantifier to fail, high enough for the log line parser */
ini_set('pcre.backtrack_limit', '1000');
ob_start();
clog_view_logfile();
$html = ob_get_clean();
/* the view ran to its end; a filter that fails closed renders no line, so no line can be the proof */
$GLOBALS['nativeChildCoverageMarkers'][] = 'clog-exclusion-rendered';
print json_encode(array('html' => $html, 'log' => $GLOBALS['logged']), JSON_THROW_ON_ERROR);
PHP;
    $scenario = array('exclude' => $exclude, 'lines' => $lines, 'admin' => $admin);
    $process = proc_open(
        child_coverage_command(array(PHP_BINARY, '-d', 'auto_prepend_file=', '-d', 'display_errors=stderr', '-r', $program, $root, json_encode($scenario, JSON_THROW_ON_ERROR)), $coverage_dir, child_coverage_registration(__FILE__, 'clog-exclusion-view', $scenario, array('clog-exclusion-rendered'), array('lib/clog_webapi.php'))),
        array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')),
        $pipes
    );
    expect(is_resource($process))->toBeTrue();
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    expect(proc_close($process))->toBe(0, $error . $output)->and($error)->toBe('');
    child_coverage_collect($coverage_dir);

    return json_decode($output, true, 8, JSON_THROW_ON_ERROR);
}

test('the log view hides excluded lines and lines the exclusion pattern fails on', function () {
    $view = clog_exclude_native_view('/(a+)+c$|SNMP community/', array('SNMP community changed', str_repeat('a', 30) . 'bc', 'Poller finished'));
    $html = $view['html'];

    expect($view['log'])->toBe(array())
        ->and($html)->toContain('Poller finished')
        ->and($html)->not->toContain('SNMP community')
        ->and($html)->not->toContain(str_repeat('a', 30));
});

test('a pattern that validates but does not compile hides every line and is logged once', function (string $pattern, string $reason) {
    $lines = array('SNMP community changed', 'Poller finished', 'Admin login', 'Second line');
    $view  = clog_exclude_native_view($pattern, $lines);

    /* an unusable filter fails closed; the empty result is the filter's, not a warning for each line */
    expect($view['html'])->not->toContain('Poller finished')
        ->and($view['html'])->not->toContain('Admin login')
        ->and($view['log'])->toHaveCount(1)
        ->and($view['log'][0])->toContain('can not be used', $reason, 'hidden from users who are not log administrators');
})->with(array(
    /* the validator accepts it as a pattern body, but it is applied with its own delimiters */
    'undelimited' => array('Admin|Login', 'delimiters'),
    'semicolon' => array('/a;b/', 'semicolon'),
    'over the length limit' => array('/' . str_repeat('a', 60) . '/', '50 characters'),
));

test('a log administrator sees every line and the pattern is not checked or reported', function () {
    $view = clog_exclude_native_view('Admin|Login', array('Poller finished', 'Admin login'), true);

    expect($view['html'])->toContain('Poller finished', 'Admin login')
        ->and($view['log'])->toBe(array());
});
