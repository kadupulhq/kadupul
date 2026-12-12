<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\SnmpBinaryReadNative;

require_once dirname(__DIR__) . '/Helpers/ChildProcessCoverage.php';

/** Execute all three production readers through an owned local executable. */
function binaryReadResults(array $scenario): array
{
    $root = dirname(__DIR__, 2);
    $program = <<<'CHILD'
        $root = $argv[1];
        $scenario = json_decode($argv[2], true, 512, JSON_THROW_ON_ERROR);
        require $root . '/include/global_constants.php';
        require $root . '/tests/Helpers/PhpSource.php';
        $source = file_get_contents($root . '/lib/functions.php');
        if (!is_string($source)) { throw new RuntimeException('Missing actual SNMP formatting dependencies'); }
        require_once $root . '/src/Platform/Contract/NetworkAddress.php';
        foreach (array('cacti_format_ipv6_colon', 'cacti_escapeshellarg', 'cacti_sizeof', 'is_hex_string', 'is_ipaddress', 'is_mac_address') as $function) {
            eval(test_php_function_source($source, $function)); // nosemgrep: php.lang.security.eval-use.eval-use
        }
        function read_config_option($name) { $GLOBALS['configReads'][] = $name; return $GLOBALS['nativeBinary']; }
        function debug_log_insert($channel, $message) { $GLOBALS['debugLogs'][] = array($channel, $message); }
        function __esc($message, ...$arguments) { return sprintf($message, ...$arguments); }
        function cacti_log(...$arguments) { $GLOBALS['warningLogs'][] = $arguments; }
        $config = array('php_snmp_support' => false, 'include_path' => $root . '/include', 'cacti_server_os' => 'unix');
        require $root . '/lib/snmp.php';
        $owned = sys_get_temp_dir() . '/native-snmp-binary-' . bin2hex(random_bytes(8));
        if (!mkdir($owned, 0700)) { throw new RuntimeException('Unable to create owned executable directory'); }
        $binary = $owned . '/snmp read';
        $capture = $owned . '/arguments.jsonl';
        $output = $owned . '/output.txt';
        $fake = '#!' . PHP_BINARY . "\n<?php\n"
            . 'file_put_contents(' . var_export($capture, true) . ', json_encode(array_slice($argv, 1), JSON_THROW_ON_ERROR) . "\\n", FILE_APPEND);' . "\n"
            . 'echo file_get_contents(' . var_export($output, true) . ');';
        if (file_put_contents($binary, $fake) !== strlen($fake) || !chmod($binary, 0700)
            || file_put_contents($output, $scenario['output']) !== strlen($scenario['output'])) {
            throw new RuntimeException('Unable to prepare owned executable');
        }
        $GLOBALS['nativeBinary'] = $binary;
        if ($scenario['session']) { $_SESSION = array(); } else { unset($_SESSION); }
        $results = array();
        try {
            foreach (array('cacti_snmp_get', 'cacti_snmp_get_raw', 'cacti_snmp_getnext') as $method) {
                $GLOBALS['configReads'] = $GLOBALS['debugLogs'] = $GLOBALS['warningLogs'] = array();
                $result = $method('2001:db8::1', 'ordinary community', '.1.3.6.1', $scenario['version'],
                    port: 1161, timeout_ms: 1501, retries: 2, value_output_format: $scenario['format']);
                $commands = is_file($capture) ? file($capture, FILE_IGNORE_NEW_LINES) : array();
                if (is_file($capture)) { unlink($capture); }
                $logs = array_map(static fn($entry) => array($entry[0], str_replace($binary, '<owned-binary>', $entry[1])), $GLOBALS['debugLogs']);
                $results[$method] = array('result' => $result, 'commands' => array_map(static fn($line) => json_decode($line, true, 512, JSON_THROW_ON_ERROR), $commands),
                    'reads' => $GLOBALS['configReads'], 'debug' => $logs, 'warnings' => $GLOBALS['warningLogs']);
            }
            $GLOBALS['nativeChildCoverageMarkers'] = array('native-snmp-binary-three-callers-observed');
            print json_encode($results, JSON_THROW_ON_ERROR);
        } finally {
            foreach (array($capture, $output, $binary) as $file) { if (is_file($file)) { unlink($file); } }
            rmdir($owned);
        }
        CHILD;
    $workers = array('lib/snmp.php', 'src/Platform/Infrastructure/Legacy/LegacyCommandOutput.php',
        'src/Platform/Infrastructure/Legacy/LegacyComponentAutoloader.php', 'tests/Helpers/PhpSource.php',
        'include/global_constants.php', 'include/vendor/phpsnmp/classSNMP.php', 'composer.lock', 'tests/composer.lock');
    $hits = $scenario['version'] === 4 ? array('lib/snmp.php') : array('lib/snmp.php', 'src/Platform/Infrastructure/Legacy/LegacyCommandOutput.php');
    $registration = \child_coverage_registration(
        __FILE__,
        'snmp-binary-read',
        $scenario,
        array('native-snmp-binary-three-callers-observed'),
        $hits,
        $workers
    );
    $registration['collectorPrelude'] = 'define("SNMP_SECURITY_NATIVE_TEST_COVERAGE", true);define("SNMP_BINARY_READ_NATIVE_TEST_COVERAGE", true);';
    $command = \child_coverage_command(array(PHP_BINARY, '-d', 'display_errors=stderr', '-r', $program, $root, json_encode($scenario, JSON_THROW_ON_ERROR)), $directory, $registration);
    try {
        $process = proc_open($command, array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
        if (!is_resource($process)) {
            throw new \RuntimeException('Unable to launch native SNMP binary read case.');
        }
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($process);
        expect($stderr)->toBe('')->and($status)->toBe(0);
        \child_coverage_collect($directory);
        return json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
    } finally {
        if ($directory !== null && is_dir($directory)) {
            foreach (glob($directory . '/*.coverage*') ?: array() as $ownedReport) {
                unlink($ownedReport);
            }
            rmdir($directory);
            unset($GLOBALS['child_coverage_registrations'][$directory]);
        }
    }
}

test('native binary SNMP readers preserve execution and caller-specific output contracts', function (array $case, bool $session) {
    $scenario = array('output' => $case[0], 'format' => $case[1], 'version' => $case[2], 'session' => $session);
    $results = binaryReadResults($scenario);
    foreach (array('cacti_snmp_get', 'cacti_snmp_get_raw', 'cacti_snmp_getnext') as $index => $method) {
        $actual = $results[$method];
        expect($actual['result'])->toBe($case[3][$index]);
        if ($case[2] === 4) {
            expect($actual['commands'])->toBe(array())->and($actual['reads'])->toBe(array())
                ->and($actual['debug'])->toBe(array())->and($actual['warnings'])->toBe(array());
            continue;
        }
        $options = ($index === 1 ? 'fntev' : 'fntevU') . ($case[1] === 3 ? 'x' : '');
        $arguments = array('-O', $options, '-c', 'ordinary community', '-v', '2c', '-t', '2', '-r', '2', '--', 'udp6:[2001:db8::1]:1161', '.1.3.6.1');
        expect($actual['commands'])->toBe(array($arguments))->and($actual['reads'])->toBe(array($index === 2 ? 'path_snmpgetnext' : 'path_snmpget'));
        if ($session) {
            $logged = implode(' ', array_map(static fn(string $argument): string => $argument === 'ordinary community' ? '********' : escapeshellarg($argument), array('<owned-binary>', ...$arguments)));
            expect($actual['debug'])->toBe(array(array('data_query', 'SNMP Command is: ' . $logged)))
                ->and($actual['debug'][0][1])->not->toContain('ordinary community');
        } else {
            expect($actual['debug'])->toBe(array());
        }
        $warnings = str_contains($case[0], 'Timeout')
            ? array(array("WARNING: SNMP Error:'Timeout', Device:'[2001:db8::1]', OID:'.1.3.6.1'", false, 'SNMP', 4)) : array();
        expect($actual['warnings'])->toBe($warnings);
    }
})->with(array(
    'empty output' => array(array('', 1, 2, array('', '', ''))),
    'multiline output' => array(array("first\nsecond\n", 1, 2, array('first second', 'first second', 'first second'))),
    'quoted typed output' => array(array("STRING: \"ordinary value\"\n", 1, 2, array('ordinary value', 'STRING: "ordinary value"', 'ordinary value'))),
    'timeout retains getnext formatting' => array(array("Timeout: ordinary fixture\n", 1, 2, array('U', 'U', 'Timeout: ordinary fixture'))),
    'hex guessing' => array(array("Hex-STRING: C0 00 02 01\n", 1, 2, array('192.0.2.1', 'Hex-STRING: C0 00 02 01', '192.0.2.1'))),
    'hex output flags' => array(array("Hex-STRING: 00 11 22 33 44 55\n", 3, 2, array('00:11:22:33:44:55', 'Hex-STRING: 00 11 22 33 44 55', '00:11:22:33:44:55'))),
    'unsupported version never executes' => array(array("unused\n", 1, 4, array(null, null, null))),
))->with(array('without session' => false, 'with session' => true));

test('the SNMP debug command line hides the community and the v3 passphrases', function () {
    $root = dirname(__DIR__, 2);
    require_once $root . '/tests/Helpers/PhpSource.php';
    $source = file_get_contents($root . '/lib/snmp.php');
    expect($source)->toBeString();
    if (!function_exists('Kadupul\\Tests\\SnmpBinaryReadNative\\logString')) {
        eval('namespace Kadupul\\Tests\\SnmpBinaryReadNative; function cacti_escapeshellarg($value) { return escapeshellarg((string) $value); } '
            . str_replace('function cacti_snmp_command_log_string(', 'function logString(', test_php_function_source($source, 'cacti_snmp_command_log_string'))); // nosemgrep: php.lang.security.eval-use.eval-use
    }
    $logged = logString(array('/usr/bin/snmpget', '-O', 'fntevU', '-u', 'operator', '-l', 'authPriv', '-a', 'SHA', '-A', 'auth secret', '-X', 'privacy secret', '-x', 'AES', '-c', 'community secret', '-v', '3', 'udp:192.0.2.1:161', '.1.3.6.1'));

    expect($logged)->not->toContain('auth secret')
        ->and($logged)->not->toContain('privacy secret')
        ->and($logged)->not->toContain('community secret')
        ->and($logged)->toBe("'/usr/bin/snmpget' '-O' 'fntevU' '-u' 'operator' '-l' 'authPriv' '-a' 'SHA' '-A' ******** '-X' ******** '-x' 'AES' '-c' ******** '-v' '3' 'udp:192.0.2.1:161' '.1.3.6.1'");
});
