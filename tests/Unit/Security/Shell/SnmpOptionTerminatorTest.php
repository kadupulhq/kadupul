<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * Net-SNMP built against glibc keeps reading options after the first
 * positional argument. Stored hostnames, OIDs and trap values follow the
 * options, so each command ends option parsing before them. The production
 * functions run in a child process; the trap arguments are split by a real
 * POSIX shell, as exec_background() hands them to one.
 */

require_once dirname(__DIR__, 3) . '/Helpers/PhpSource.php';

function snmp_option_terminator_run(string $program): mixed
{
    $root = dirname(__DIR__, 4);
    $library = sys_get_temp_dir() . '/snmp-option-' . bin2hex(random_bytes(6));
    mkdir($library, 0700);
    // Stand-ins for includes the extracted functions load themselves.
    file_put_contents($library . '/variables.php', '<?php');
    file_put_contents($library . '/poller.php', '<?php');
    $prelude = '$config = ["is_web" => false, "cacti_server_os" => "unix", "base_path" => $argv[1], "library_path" => $argv[2]];'
        . 'require $argv[1] . "/include/global_constants.php";';
    try {
        $process = proc_open(array(PHP_BINARY, '-d', 'display_errors=stderr', '-r', $prelude . $program, $root, $library), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Cannot start the SNMP command fixture');
        }
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        expect(proc_close($process))->toBe(0, $err . $out)->and($err)->toBe('');
    } finally {
        unlink($library . '/variables.php');
        unlink($library . '/poller.php');
        rmdir($library);
    }

    return json_decode((string) $out, true, 512, JSON_THROW_ON_ERROR);
}

function snmp_option_terminator_function(string $file, string $name): string
{
    $source = file_get_contents(dirname(__DIR__, 4) . '/' . $file);
    if (!is_string($source)) {
        throw new RuntimeException('Cannot read ' . $file);
    }

    return test_php_function_source($source, $name);
}

/** Split an argument string the way /bin/sh does for exec_background(). */
function snmp_option_terminator_shell_words(string $arguments): array
{
    $process = proc_open('/bin/sh -c ' . escapeshellarg('for a; do printf "%s\0" "$a"; done') . ' sh ' . $arguments, array(1 => array('pipe', 'w')), $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot start /bin/sh');
    }
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    expect(proc_close($process))->toBe(0);

    return explode("\0", rtrim((string) $out, "\0"));
}

test('binary SNMP commands end option parsing before the target and OID', function () {
    $program = snmp_option_terminator_function('lib/snmp.php', 'cacti_snmp_build_binary_command')
        . 'echo json_encode(cacti_snmp_build_binary_command("snmpget", "fntUe", ["-c", "public"], 2, 1, 0, "-host:161", "-oid"));';

    expect(snmp_option_terminator_run($program))->toBe(
        array('snmpget', '-O', 'fntUe', '-c', 'public', '-v', '2', '-t', '1', '-r', '0', '--', '-host:161', '-oid')
    );
});

test('SNMP trap receivers and values follow the end of the options', function (int $version) {
    $program = snmp_option_terminator_function('lib/snmpagent.php', 'snmpagent_notification')
        . snmp_option_terminator_function('lib/functions.php', 'cacti_escapeshellarg')
        . snmp_option_terminator_function('lib/functions.php', 'cacti_is_sensitive_key')
        . snmp_option_terminator_function('lib/functions.php', 'cacti_sizeof')
        . snmp_option_terminator_function('lib/functions.php', 'cacti_escapeshellcmd')
        . '$snmpagent_event_severity = [1 => "low", 2 => "medium", 3 => "high", 4 => "critical"];'
        . 'function read_config_option($name) { return $name === "path_snmptrap" ? "/usr/bin/snmptrap" : ""; }'
        . 'function db_fetch_cell_prepared($sql, $params = []) { return ".1.3.6.1.4.1.23925.1.6"; }'
        . 'function db_fetch_assoc_prepared($sql, $params = []) {'
        . '  if (str_contains($sql, "snmpagent_cache_notifications")) { return [["attribute" => "cactiEventDescription", "oid" => ".1.3.6.1.4.1.23925.1.5", "type" => "DisplayString", "tcType" => null]]; }'
        . '  return [["id" => 1, "hostname" => "-receiver", "snmp_port" => 162, "snmp_version" => ' . $version . ', "snmp_community" => "public", "snmp_message_type" => 1,'
        . '    "snmp_engine_id" => "80001f88", "snmp_username" => "user", "snmp_password" => "", "snmp_auth_protocol" => "SHA", "snmp_priv_passphrase" => "", "snmp_priv_protocol" => "[None]"]];'
        . '}'
        . 'function exec_background($file, $args) { $GLOBALS["sent"] = $args; }'
        . 'function sql_save($save, $table) { return 1; }'
        . 'function cacti_log($message, ...$rest) {}'
        . 'snmpagent_notification("cactiNotifyDeviceDown", "CACTI-MIB", ["cactiEventDescription" => "-device"]);'
        . 'echo json_encode($GLOBALS["sent"]);';

    $words = snmp_option_terminator_shell_words(snmp_option_terminator_run($program));
    $end = array_search('--', $words, true);

    expect($end)->toBeInt()
        ->and(array_search('-receiver:162', $words, true))->toBe($end + 1)
        ->and(array_search('-device', $words, true))->toBeGreaterThan($end);
})->with(array('v1' => 1, 'v2c' => 2, 'v3' => 3));
