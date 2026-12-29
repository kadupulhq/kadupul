<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

require_once dirname(__DIR__) . '/Helpers/PhpSource.php';

/**
 * Run named production functions in a fresh process where every warning,
 * notice and deprecation is an exception. The null-offset cases are only
 * deprecated from PHP 8.5; there they fail without the fix.
 *
 * @param array<string, list<string>> $functions file => function names
 */
function edgeInputRun(array $functions, string $stubs, string $expression): mixed
{
    $code = 'error_reporting(E_ALL); set_error_handler(static function ($level, $message) { throw new ErrorException($message, 0, $level); });' . $stubs;
    foreach ($functions as $file => $names) {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/' . $file);
        foreach ($names as $name) {
            $code .= test_php_function_source($source, $name) . "\n";
        }
    }
    $result = test_php_run($code . 'echo json_encode(' . $expression . ', JSON_THROW_ON_ERROR);');
    expect($result['status'])->toBe(0, $result['out'] . $result['err']);

    return json_decode($result['out'], true, flags: JSON_THROW_ON_ERROR);
}

const EDGE_DATE_STUBS = 'const GD_MO_D_Y = 0, GD_MN_D_Y = 1, GD_D_MO_Y = 2, GD_D_MN_Y = 3, GD_Y_MO_D = 4, GD_Y_MN_D = 5, GDC_HYPHEN = 0, GDC_SLASH = 1, GDC_DOT = 2, RRD_NL = "\n";'
    . '$datechar = [GDC_HYPHEN => "-", GDC_SLASH => "/", GDC_DOT => "."];'
    . 'function read_config_option($name) { return $name === "default_date_format" ? GD_Y_MO_D : null; }'
    . 'function read_user_setting($name, $default) { return $default; }';

test('an unset date separator falls back to a slash', function () {
    expect(edgeInputRun(['lib/functions.php' => ['date_time_format']], EDGE_DATE_STUBS, 'date_time_format()'))->toBe('Y/m/d H:i:s');
});

test('a graph legend falls back to a slash when the date separator is unset', function () {
    $legend = edgeInputRun(
        ['lib/rrd.php' => ['rrdtool_function_format_graph_date']],
        EDGE_DATE_STUBS . 'date_default_timezone_set("UTC"); $graph = ["graph_start" => 1767323045, "graph_end" => 1767326645];',
        'rrdtool_function_format_graph_date($graph, new DateTimeImmutable("@1767326645"))'
    );
    expect($legend)->toContain('From 2026/01/02 03\:04\:05 To 2026/01/02 04\:04\:05');
});

test('a command that returned nothing is an invalid poll result', function () {
    $stubs = 'const POLLER_VERBOSITY_MEDIUM = 3; function dsv_log(...$a) {} function is_hexadecimal($v) { return false; }';
    $run = static fn(string $value): mixed => edgeInputRun(['lib/functions.php' => ['prepare_validate_result', 'strip_alpha']], $stubs . '$value = ' . $value . ';', '[prepare_validate_result($value), $value]');
    // shell_exec() returns null when the command prints nothing.
    expect($run('null'))->toBe($run('""'))
        ->and($run('" 42\n"')[0])->toBeTrue();
});

test('a data source whose script prints nothing fails its test', function (string $command, bool $expected) {
    $stubs = 'const SQL_NO_CACHE = "", POLLER_VERBOSITY_MEDIUM = 3, DATA_INPUT_TYPE_SCRIPT = 1, DATA_INPUT_TYPE_SNMP = 2, DATA_INPUT_TYPE_SNMP_QUERY = 3, DATA_INPUT_TYPE_SCRIPT_QUERY = 4, DATA_INPUT_TYPE_PHP_SCRIPT_SERVER = 5, DATA_INPUT_TYPE_QUERY_SCRIPT_SERVER = 6, POLLER_ACTION_SCRIPT = 1, POLLER_ACTION_SCRIPT_PHP = 2;'
        . 'function dsv_log(...$a) {} function is_hexadecimal($v) { return false; } function cacti_sizeof($v) { return count($v); }'
        . 'function db_fetch_row_prepared(...$a) { return ["id" => 1, "type_id" => DATA_INPUT_TYPE_SCRIPT, "active" => "on", "data_template_data_id" => 1, "data_template_id" => 1]; }'
        . 'function db_fetch_assoc_prepared(...$a) { return []; }'
        . 'function get_full_test_script_path($t, $h) { return ' . var_export($command, true) . '; }';
    expect(edgeInputRun(['lib/functions.php' => ['test_data_source', 'prepare_validate_result', 'strip_alpha']], $stubs, 'test_data_source(1, 1)'))->toBe($expected);
})->with([
    'no output' => ['true', false],
    'a number' => ['echo 42', true],
]);

test('a prefix length is truncated to a whole number of bits', function (string $prefix, mixed $expected) {
    $mask = edgeInputRun(['lib/api_automation.php' => ['automation_get_valid_subnet_cidr', 'automation_get_valid_mask']], '', 'automation_get_valid_mask(' . var_export($prefix, true) . ')');
    expect($mask)->toBe($expected);
})->with([
    ['24', ['cidr' => 24, 'subnet' => '255.255.255.0', 'count' => 255]],
    ['24.5', ['cidr' => 24, 'subnet' => '255.255.255.0', 'count' => 255]],
    ['32', ['cidr' => 32, 'subnet' => '255.255.255.255', 'count' => 1]],
    ['255.255.0.0', ['cidr' => 16, 'subnet' => '255.255.0.0', 'count' => 65535]],
    ['0', false],
    ['0.5', false],
    ['33', false],
]);

test('basic auth reads past blank and one-column lines in the mapfile', function (string $user, string $expected) {
    $map = (string) tempnam(sys_get_temp_dir(), 'edge-auth-');
    try {
        file_put_contents($map, "\nlonely\nalice,short-alice\n");
        $stubs = '$_SERVER["REMOTE_USER"] = ' . var_export($user, true) . ';'
            . 'function read_config_option($name) { return ["auth_method" => 2, "path_basic_mapfile" => ' . var_export($map, true) . '][$name] ?? ""; }'
            . 'function cacti_sizeof($value) { return count($value); } function cacti_log(...$a) {}';
        expect(edgeInputRun(['lib/auth.php' => ['get_basic_auth_username']], $stubs, 'get_basic_auth_username()'))->toBe($expected);
    } finally {
        unlink($map);
    }
})->with([
    'a later mapping' => ['alice', 'short-alice'],
    'no mapping' => ['bob', 'bob'],
    // As before, a line without a short name maps to an empty name.
    'a line without a short name' => ['lonely', ''],
]);

test('a mapfile account name matches exactly', function () {
    $map = (string) tempnam(sys_get_temp_dir(), 'edge-auth-');
    try {
        // PHP's == treats these numeric strings as the same number.
        file_put_contents($map, "0100,first\n100,second\n");
        $stubs = '$_SERVER["REMOTE_USER"] = "100";'
            . 'function read_config_option($name) { return ["auth_method" => 2, "path_basic_mapfile" => ' . var_export($map, true) . '][$name] ?? ""; }'
            . 'function cacti_sizeof($value) { return count($value); } function cacti_log(...$a) {}';
        expect(edgeInputRun(['lib/auth.php' => ['get_basic_auth_username']], $stubs, 'get_basic_auth_username()'))->toBe('second');
    } finally {
        unlink($map);
    }
});

test('directory attributes fill the new account and an unset attribute stays empty', function () {
    $run = static fn(string $arguments): mixed => edgeInputRun(['lib/auth.php' => ['ldap_account_fields']], '', 'ldap_account_fields(' . $arguments . ')');
    expect($run('["displayname" => "Ada", "mail" => "ada@example.invalid"], "displayname", "mail"'))->toBe(['full_name' => 'Ada', 'email_address' => 'ada@example.invalid'])
        ->and($run('["displayname" => "Ada"], "displayname", null'))->toBe(['full_name' => 'Ada', 'email_address' => ''])
        ->and($run('["mail" => "ada@example.invalid"], null, "mail"'))->toBe(['full_name' => '', 'email_address' => 'ada@example.invalid']);
});

test('a log pattern is looked up by a whole number', function () {
    $stubs = 'function cacti_sizeof($v) { return count($v); } function clog_get_regex_array() { return [1 => ["func" => "edge_link"], 2 => ["func" => "edge_link"]]; }'
        . 'function edge_link($m) { return "<" . implode("|", $m) . ">"; }';
    $run = static fn(string $matches): mixed => edgeInputRun(['lib/clog_webapi.php' => ['clog_regex_parser']], $stubs, 'clog_regex_parser(' . $matches . ')');
    expect($run('["DS[7]", "", "", "", "", "DS[7]", "DS[", "7", "]"]'))->toBe('<DS[7]|DS[|7|]>')
        // The whole match can also equal a group inside a pattern's set of four.
        ->and($run('["7", "x", "7", "", "", ""]'))->toBe('<7|||>');
});

test('a legacy gettext reader leaves deprecation reporting on', function (string $loader) {
    $stubs = 'namespace PhpMyAdmin\MoTranslator { class Translator { public function __construct($f) {} } }'
        . 'namespace Gettext { class Translations { public static function fromMoFile($f) { return new self(); } } class Translator { public function loadTranslations($t) {} } }'
        . 'namespace { class FileReader { public function __construct($f) {} } class gettext_reader { public function __construct($i) {} }'
        . 'function i18n_debug($m) {} $cacti_textdomains = ["cacti" => ["path2catalogue" => "x.mo"]]; error_reporting(E_ALL);'
        . test_php_function_source((string) file_get_contents(dirname(__DIR__, 2) . '/include/global_languages.php'), $loader)
        . $loader . '("cacti"); echo error_reporting() === E_ALL ? "on" : "off"; }';
    $result = test_php_run($stubs);
    expect($result['err'])->toBe('')->and($result['out'])->toBe('on');
})->with(['load_gettext_original', 'load_gettext_motranslator', 'load_gettext_oscarotero']);
