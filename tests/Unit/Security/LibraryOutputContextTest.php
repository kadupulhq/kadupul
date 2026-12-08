<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * Shared library output that carries stored, device-supplied or posted text:
 * the tree view's data query index heading, the device SNMP status lines, a
 * text box title, and the validation failure log entry. Each case runs the
 * shipped code in a child process with the minimal markup or secret needed
 * to see whether it is encoded or redacted.
 */

require_once dirname(__DIR__, 2) . '/Helpers/PhpSource.php';

function library_output_context_run(string $program): string
{
    $root = dirname(__DIR__, 3);
    $prelude = 'require ' . var_export($root . '/tests/Helpers/PhpSource.php', true) . ';'
        . '$root = ' . var_export($root, true) . ';'
        . 'function production(string $file, string $name): void { eval(test_php_function_source(file_get_contents($GLOBALS["root"] . "/" . $file), $name)); }'
        . 'production("lib/html.php", "html_escape_charset"); production("lib/html.php", "html_escape");';
    $process = proc_open(array(PHP_BINARY, '-d', 'display_errors=stderr', '-r', $prelude . $program), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot start the output fixture');
    }
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    expect(proc_close($process))->toBe(0, $err . $out)->and($err)->toBe('');

    return (string) $out;
}

test('the tree heading encodes a stored data query index value', function () {
    $branch = test_php_block_source((string) file_get_contents(dirname(__DIR__, 3) . '/lib/html_tree.php'), "elseif (\$host_group_data_array[0] == 'dqi')");
    $program = 'function __($text) { return $text; }'
        . 'function db_fetch_cell_prepared($sql, $params) { return "Interfaces"; }'
        . 'function get_formatted_data_query_index($host, $query, $index) { return "<b>eth0</b>"; }'
        . '$leaf = array("host_id" => 3); $host_group_data_array = array("dqi", "4", "7");'
        . 'if (false) {} ' . $branch
        . 'echo $host_group_data_name;';

    $heading = library_output_context_run($program);

    expect($heading)->toContain('&lt;b&gt;eth0&lt;/b&gt;')
        ->and($heading)->not->toContain('<b>');
});

test('split SNMP text is encoded segment by segment', function () {
    $program = 'production("lib/html.php", "html_split_string");'
        . 'echo html_split_string(str_repeat("word ", 18) . "<i>x</i> & more");';

    $html = library_output_context_run($program);

    expect($html)->toContain('<br>')
        ->and($html)->toContain('&lt;i&gt;x&lt;/i&gt; &amp; more')
        ->and($html)->not->toContain('<i>');
});

test('a text box title is attribute-encoded once', function (string $title, string $expected) {
    $program = 'production("lib/html_form.php", "form_text_box");'
        . 'form_text_box("name", "", "", 10, 30, "text", 0, "", ' . var_export($title, true) . ');';

    expect(library_output_context_run($program))->toContain(' title="' . $expected . '"');
})->with(array(
    'markup' => array('"><i>', '&quot;&gt;&lt;i&gt;'),
    'already encoded' => array('A &amp; B', 'A &amp; B'),
));

test('a validation failure logs the request with its secrets redacted', function () {
    $program = 'foreach (array("cacti_redact_sensitive", "cacti_redact_value", "cacti_is_sensitive_key") as $name) { production("lib/functions.php", $name); }'
        . 'production("lib/html_validate.php", "die_html_input_error");'
        . 'function __esc($text, ...$args) { return vsprintf($text, $args); }'
        . 'function __($text) { return $text; }'
        . 'function isset_request_var($name) { return true; }'
        . 'function get_client_addr() { return "192.0.2.10"; }'
        // Only the log entry is checked; the response repeats the value to its own sender.
        . 'function cacti_debug_backtrace($entry, $html = false) { $GLOBALS["logged"] = $entry; }'
        . 'ob_start(); register_shutdown_function(function () { ob_end_clean(); echo $GLOBALS["logged"] ?? ""; });'
        . '$_REQUEST = array("login_username" => "admin", "login_password" => "do-not-log", "realm" => "x");'
        . 'die_html_input_error("login_password", "do-not-log");';

    $logged = library_output_context_run($program);

    expect($logged)->toContain('Validation Error')
        ->and($logged)->toContain('[REDACTED]')
        ->and($logged)->toContain('admin')
        ->and($logged)->not->toContain('do-not-log');
});

test('a plugin dependency message is encoded where it is shown as HTML', function () {
    // A namespace lets the web branch run under the CLI: PHP_SAPI and header()
    // resolve to the fixture's own definitions before the global ones.
    $namespace = 'namespace plugin_fixture;'
        . 'const PHP_SAPI = "fpm-fcgi"; const MESSAGE_LEVEL_ERROR = 3;'
        . 'function __($text) { return $text; }'
        . 'function api_plugin_can_install($plugin, &$message) { $message = "<i>Dep</i> is required for " . $plugin . ". "; return false; }'
        . 'function raise_message($id, $message, $level) { echo $message; }'
        . 'function header($line) {}';
    $program = 'eval(' . var_export($namespace, true) . ' . test_php_function_source(file_get_contents($root . "/lib/plugins.php"), "api_plugin_install"));'
        . '\\plugin_fixture\\api_plugin_install("fixture");';

    $html = library_output_context_run($program);

    expect($html)->toContain('&lt;i&gt;Dep&lt;/i&gt; is required for fixture.')
        ->and($html)->toContain('<br><br>Plugin cannot be installed.')
        ->and($html)->not->toContain('<i>');
});
