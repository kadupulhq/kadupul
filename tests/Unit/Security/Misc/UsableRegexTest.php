<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/*
 * validate_is_regex() returns true or an error message, never false. Every
 * caller asks is_usable_regex() instead, which also compiles the expression
 * the way the caller applies it. The tail filter runs in this namespace; the
 * automation CLI and the settings save run the shipped files in a child
 * process.
 */

namespace UsableRegexTest;

require_once dirname(__DIR__, 3) . '/Helpers/PhpSource.php';
require_once dirname(__DIR__, 3) . '/Helpers/ChildProcessCoverage.php';

if (!function_exists(__NAMESPACE__ . '\is_usable_regex')) {
    $root = dirname(__DIR__, 4);

    foreach (array(array('lib/html_utility.php', array('validate_is_regex', 'regex_usable_error', 'is_usable_regex', 'bounded_preg_match')), array('lib/functions.php', array('determine_display_log_entry'))) as [$file, $names]) {
        foreach ($names as $name) {
            // test-only eval of source read from this repository, not external input
            eval('namespace ' . __NAMESPACE__ . '; ' . \test_php_function_source(file_get_contents($root . '/' . $file), $name)); // nosemgrep: php.lang.security.eval-use.eval-use
        }
    }
}

function __($text, ...$arguments)
{
    return $arguments ? vsprintf($text, $arguments) : $text;
}

function api_plugin_is_enabled($plugin)
{
    return false;
}

test('an expression is usable only when it validates and compiles as it is applied', function (string $regex, ?string $open, string $close, bool $usable) {
    expect(is_usable_regex($regex, $open, $close))->toBe($usable);
})->with(array(
    'empty' => array('', '/', '/i', true),
    'plain pattern body' => array('Admin|Login', null, '', true),
    'pattern body wrapped by the caller' => array('Admin|Login', '/', '/i', true),
    /* the wrapper's own delimiter inside the body does not compile */
    'delimiter inside the wrapped body' => array('a/b', '/', '/i', false),
    'applied as written without delimiters' => array('Admin|Login', '', '', false),
    'applied as written with delimiters' => array('/(Admin|Login)/', '', '', true),
    'semicolon' => array('a;b', null, '', false),
    'too long' => array(str_repeat('a', 51), null, '', false),
));

test('the message is a string for each refusal and never leaks a warning', function () {
    expect(regex_usable_error('a;b'))->toBeString()->toContain('semicolon')
        ->and(regex_usable_error('Admin|Login', ''))->toBeString()->toContain('compiled')
        ->and(regex_usable_error('/ok/', ''))->toBeNull();
});

test('the log tail filter treats an expression it can not apply as plain text', function (bool $matches, string $filter, string $line, bool $shown) {
    expect(determine_display_log_entry(99, $line, $filter, $matches) !== false)->toBe($shown);
})->with(array(
    /* a semicolon makes it unusable: before, the error message counted as valid and the pattern ran as a regex */
    'unusable expression is not a regex' => array(true, 'a.c;', 'abc; found', false),
    'unusable expression is found as text' => array(true, 'a.c;', 'a.c; found', true),
    'usable expression is a regex' => array(true, 'a.c', 'abc found', true),
    /* the wrapper's delimiter inside the filter: before, the failed compile showed every line */
    'excluding with an unapplicable expression' => array(false, 'a/b', 'xa/by', false),
    'excluding with a usable expression' => array(false, 'a.c', 'abc', false),
));

/**
 * Run $program in a child that measures $registration's sources when the
 * parent collects coverage, and return what it printed.
 */
function usable_regex_child(array $command, array $registration, string $directory, string $input = ''): string
{
    $process = proc_open(
        child_coverage_command($command, $coverage_dir, $registration),
        array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')),
        $pipes,
        $directory
    );
    expect(is_resource($process))->toBeTrue();
    fwrite($pipes[0], $input);
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    expect(proc_close($process))->toBe(0, $stderr . $stdout)->and($stderr)->toBe('');
    child_coverage_collect($coverage_dir);

    return $stdout;
}

function usable_regex_functions(): string
{
    $root = dirname(__DIR__, 4);
    $source = file_get_contents($root . '/lib/html_utility.php');
    $code = '';

    foreach (array('validate_is_regex', 'regex_usable_error', 'is_usable_regex', 'bounded_preg_match') as $name) {
        $code .= \test_php_function_source($source, $name) . "\n";
    }

    return $code;
}

function usable_regex_cli(string $argument): string
{
    $root = dirname(__DIR__, 4);
    $directory = realpath(sys_get_temp_dir()) . '/usable-regex-cli-' . bin2hex(random_bytes(6));
    mkdir($directory . '/include', 0700, true);
    mkdir($directory . '/lib', 0700);
    mkdir($directory . '/cli', 0700);
    foreach (array('api_automation_tools', 'api_automation', 'api_data_source', 'api_graph', 'api_device', 'api_tree', 'data_query', 'functions', 'poller', 'reports', 'template', 'utility') as $library) {
        file_put_contents($directory . '/lib/' . $library . '.php', '<?php');
    }
    copy($root . '/cli/apply_automation_rules.php', $directory . '/cli/apply_automation_rules.php');
    file_put_contents($directory . '/include/cli_check.php', '<?php' . "\n"
        . '$config = array("base_path" => ' . var_export($directory, true) . ', "poller_id" => 1);' . "\n"
        . 'function __($text, ...$arguments) { return $text; }' . "\n"
        . 'function cacti_sizeof($value) { return is_array($value) ? count($value) : 0; }' . "\n"
        . 'function db_qstr($value) { return "\'" . addslashes($value) . "\'"; }' . "\n"
        . 'function db_qstr_rlike($value) { return "RLIKE " . db_qstr($value); }' . "\n"
        . 'function array_rekey($array, ...$arguments) { return array(); }' . "\n"
        /* the device query follows the filter, so reaching it means the filter ran */
        . 'function db_fetch_assoc($sql) { $GLOBALS["nativeChildCoverageMarkers"][] = "automation-device-query"; print $sql; return array(); }' . "\n"
        . usable_regex_functions());

    $copy = $directory . '/cli/apply_automation_rules.php';
    $registration = child_coverage_registration(__FILE__, 'usable-regex-cli', array($argument), array('automation-device-query'), array('cli/apply_automation_rules.php'), array('cli/apply_automation_rules.php'));
    /* the byte-identical copy is measured and reported as the shipped CLI */
    $registration['collectorPrelude'] = 'define("RRD_TEST_CLI_COVERAGE_COPY", ' . var_export($copy, true) . ');'
        . 'define("RRD_TEST_CLI_COVERAGE_SOURCE", ' . var_export($root . '/cli/apply_automation_rules.php', true) . ');';

    try {
        /* the copy lies outside the checkout, so PCOV must instrument from / (this later -d wins over the helper's root) */
        $stdout = usable_regex_child(array(PHP_BINARY, '-d', 'pcov.directory=/', '-d', 'display_errors=stderr', '-d', 'error_reporting=-1', '-r', '$_SERVER["argv"] = array($argv[1], $argv[2]); require $argv[1];', $copy, $argument), $registration, $directory);
    } finally {
        foreach (array('lib', 'include', 'cli') as $name) {
            foreach (glob($directory . '/' . $name . '/*.php') ?: array() as $file) {
                unlink($file);
            }
            rmdir($directory . '/' . $name);
        }
        rmdir($directory);
    }

    return $stdout;
}

test('the automation CLI matches a device name as a regex only when the expression is usable', function (string $argument, bool $regex) {
    $sql = usable_regex_cli($argument);

    expect(str_contains($sql, 'RLIKE'))->toBe($regex)
        ->and($sql)->toContain('LIKE');
})->with(array(
    'usable hostname' => array('--hostname=web.*', true),
    /* the semicolon makes the expression unusable; before, its error message counted as valid */
    'unusable hostname' => array('--hostname=web;x', false),
    'usable description' => array('--description=web.*', true),
    'unusable description' => array('--description=web;x', false),
));

function usable_regex_settings_save(string $value): array
{
    $root = dirname(__DIR__, 4);
    $work = realpath(sys_get_temp_dir()) . '/usable-regex-settings-' . bin2hex(random_bytes(6));
    mkdir($work . '/include', 0700, true);
    mkdir($work . '/lib', 0700);

    file_put_contents($work . '/include/auth.php', '<?php' . "\n"
        . '$GLOBALS["input"] = json_decode(stream_get_contents(STDIN), true);' . "\n"
        . '$config = array("poller_id" => 1);' . "\n"
        . '$_SESSION = array();' . "\n"
        . '$GLOBALS["calls"] = array("saved" => array(), "messages" => array());' . "\n"
        . '$settings = array("logging" => array("clog_exclude" => array("method" => "textarea", "regex" => true)));' . "\n"
        . 'register_shutdown_function(function () { $GLOBALS["nativeChildCoverageMarkers"][] = "settings-save-ran"; print json_encode(array("calls" => $GLOBALS["calls"], "error_fields" => array_keys($_SESSION["sess_error_fields"] ?? array()))); });' . "\n"
        . 'function __($text, ...$arguments) { return $text; }' . "\n"
        . 'function set_default_action($default = "") {}' . "\n"
        . 'function get_filter_request_var(...$args) { return "logging"; }' . "\n"
        . 'function get_request_var($name) { return array("action" => "save", "tab" => "logging")[$name] ?? ""; }' . "\n"
        . 'function isset_request_var($name) { return $name === "clog_exclude"; }' . "\n"
        . 'function get_nfilter_request_var($name, $default = "") { return $name === "clog_exclude" ? $GLOBALS["input"]["value"] : $default; }' . "\n"
        . 'function read_config_option($name, $force = false) { return $name === "poller_interval" ? 300 : ""; }' . "\n"
        . 'function db_qstr($value) { return "\'" . addslashes((string) $value) . "\'"; }' . "\n"
        . 'function db_execute_prepared($sql, $params = array(), ...$rest) { $GLOBALS["calls"]["saved"][] = $params; return true; }' . "\n"
        . 'function db_execute(...$args) { return true; }' . "\n"
        . 'function db_fetch_assoc(...$args) { return array(); }' . "\n"
        . 'function array_rekey($array, ...$args) { return array(); }' . "\n"
        . 'function snmpagent_global_settings_update() {}' . "\n"
        . 'function api_plugin_hook_function($name, $data = null) { return $data; }' . "\n"
        . 'function raise_message($id, ...$args) { $GLOBALS["calls"]["messages"][] = $id; }' . "\n"
        . 'function kill_session_var($name) {}' . "\n"
        . 'function cacti_sizeof($array) { return is_array($array) ? count($array) : 0; }' . "\n"
        . usable_regex_functions());
    file_put_contents($work . '/lib/poller.php', "<?php\n");

    try {
        $registration = child_coverage_registration(__FILE__, 'usable-regex-settings', array($value), array('settings-save-ran'), array('settings.php'), array('settings.php'));
        $registration['collectorPrelude'] = 'define("USABLE_REGEX_SETTINGS_TEST_COVERAGE", true);';
        $stdout = usable_regex_child(array(PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_reporting=-1', '-r', 'require ' . var_export($root . '/settings.php', true) . ';'), $registration, $work, json_encode(array('value' => $value)));

        return json_decode($stdout, true, 16, JSON_THROW_ON_ERROR);
    } finally {
        unlink($work . '/include/auth.php');
        unlink($work . '/lib/poller.php');
        rmdir($work . '/include');
        rmdir($work . '/lib');
        rmdir($work);
    }
}

test('the settings save keeps a usable exclusion expression and refuses one that can not be applied', function (string $value, bool $saved) {
    $result = usable_regex_settings_save($value);

    expect($result['calls']['saved'])->toBe($saved ? array(array('clog_exclude', $value)) : array())
        ->and($result['error_fields'])->toBe($saved ? array() : array('clog_exclude'));
})->with(array(
    'blank clears the filter' => array('', true),
    'delimited' => array('/(Admin|Login)/', true),
    'undelimited' => array('Admin|Login', false),
    'semicolon' => array('/a;b/', false),
));

test('the exclusion setting asks for a delimited example and is checked on save', function () {
    $settings = file_get_contents(dirname(__DIR__, 4) . '/include/global_settings.php');
    preg_match("/'clog_exclude' => array\\((.*?)'max_length'/s", $settings, $match);

    expect($match[1])->toContain("'regex' => true", '/(Admin|Login)/')
        ->and($match[1])->not->toContain('(Admin || Login)');
});

test('no page or library other than html_utility.php calls validate_is_regex() directly', function () {
    $root = dirname(__DIR__, 4);
    $callers = array();
    $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));

    foreach ($iterator as $file) {
        $path = substr($file->getPathname(), strlen($root) + 1);
        if ($file->getExtension() !== 'php' || preg_match('~^(include/vendor|tests|vendor|node_modules|var|cache)/~', $path) || $path === 'lib/html_utility.php') {
            continue;
        }
        /* comments may name the function; code may not call it */
        $code = preg_replace('~/\\*.*?\\*/|//[^\\n]*|\\n\\s*#[^\\n]*~s', '', file_get_contents($file->getPathname()));
        if (preg_match('/\\bvalidate_is_regex\\s*\\(/', $code)) {
            $callers[] = $path;
        }
    }

    /* a boolean test of its result treats the error message as valid; use is_usable_regex() */
    expect($callers)->toBe(array());
});
