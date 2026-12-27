<?php

declare(strict_types=1);

/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2026 The Kadupul project and contributors                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
*/

test('missing lm-sensors responses respect the device and global debug settings', function (int $verbosity, int $debugHost, int $messages) {
    // The script server calls the SNMP functions by their global names.
    $program = <<<'CHILD'
        $called_by_script_server = true;
        $logs = [];
        require 'include/global_constants.php';
        function db_fetch_row_prepared($sql, $params = [], $log = true, $db_conn = false) {
            return array_fill_keys(['hostname', 'snmp_community', 'snmp_version', 'snmp_username', 'snmp_password',
                'snmp_auth_protocol', 'snmp_priv_passphrase', 'snmp_priv_protocol', 'snmp_context', 'snmp_port',
                'snmp_timeout', 'ping_retries', 'snmp_engine_id', 'max_oids'], '');
        }
        function cacti_sizeof($array) { return count($array); }
        function cacti_snmp_get(...$arguments) { return 'No Such Instance'; }
        function cacti_snmp_walk(...$arguments) { return []; }
        function read_config_option($name, $force = false) { return $name === 'log_verbosity' ? $GLOBALS['argv'][1] : ''; }
        function is_device_debug_enabled($host_id) { return $host_id === (int) $GLOBALS['argv'][2]; }
        function cacti_log($string, $output = false, $environ = 'CMDPHP', $level = '') { $GLOBALS['logs'][] = $environ; }
        require 'scripts/ss_netsnmp_lmsensors.php';
        $reading = ss_netsnmp_lmsensors(42, 'fan', 'get', 'sensorreading', '1');
        $index = ss_netsnmp_lmsensors(42, 'fan', 'index');
        echo json_encode([$reading, $index, $logs], JSON_THROW_ON_ERROR);
        CHILD;
    $process = proc_open(
        [PHP_BINARY, '-d', 'display_errors=stderr', '-r', $program, (string) $verbosity, (string) $debugHost],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        dirname(__DIR__, 3),
    );
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    expect(proc_close($process))->toBe(0, $errors)
        ->and($errors)->toBe('')
        ->and(json_decode($output, true, 512, JSON_THROW_ON_ERROR))->toBe(['U', null, array_fill(0, $messages, 'LMSENSORS')]);
})->with([
    'ordinary polling' => [2, 0, 0],
    'debugging another device' => [4, 41, 0],
    'debugging this device' => [2, 42, 2],
    'debug logging' => [5, 0, 2],
    'developer logging' => [6, 0, 2],
]);
