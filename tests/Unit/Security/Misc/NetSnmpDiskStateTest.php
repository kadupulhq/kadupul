<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/*
 * ss_net_snmp_disk_io() and ss_net_snmp_disk_bytes() keep the previous
 * counters between polls in the private state directory. The script
 * functions run in this namespace with the device row and SNMP replies
 * stubbed, and their state store rooted in a directory the test owns.
 */

namespace NetSnmpDiskStateTest;

use Kadupul\Platform\Infrastructure\Legacy\PrivateStateStore;

require_once dirname(__DIR__, 3) . '/Helpers/PhpSource.php';
require_once dirname(__DIR__, 4) . '/src/Platform/Infrastructure/Legacy/PrivateStateStore.php';

if (!function_exists(__NAMESPACE__ . '\ss_net_snmp_disk_io')) {
    $root = dirname(__DIR__, 4);

    foreach (array('ss_net_snmp_disk_io', 'ss_net_snmp_disk_bytes') as $function) {
        $source = \test_php_function_source(file_get_contents($root . '/scripts/' . $function . '.php'), $function);
        $call   = '\\Kadupul\\Platform\\Infrastructure\\Legacy\\PrivateStateStore::fromEnvironment()';

        /* the store the script builds from the environment is pointed at this test's directory */
        expect(substr_count($source, $call))->toBe(1);

        // test-only eval of source read from this repository, not external input
        eval('namespace ' . __NAMESPACE__ . '; ' . str_replace($call, 'nds_store()', $source)); // nosemgrep: php.lang.security.eval-use.eval-use
    }
}

function nds_store(): PrivateStateStore
{
    return new PrivateStateStore('Linux', $GLOBALS['nds_root'], null);
}

if (!defined(__NAMESPACE__ . '\SNMP_POLLER')) {
    define(__NAMESPACE__ . '\SNMP_POLLER', 1);
}


function cacti_sizeof($value)
{
    return is_array($value) || $value instanceof \Countable ? count($value) : 0;
}

function db_fetch_row_prepared($sql, $params = array())
{
    return array_fill_keys(array('hostname', 'snmp_community', 'snmp_version', 'snmp_username', 'snmp_password', 'snmp_auth_protocol', 'snmp_priv_passphrase', 'snmp_priv_protocol', 'snmp_context', 'snmp_port', 'snmp_timeout', 'ping_retries', 'snmp_engine_id', 'max_oids'), '');
}

function cacti_snmp_get($hostname, $community, $oid, ...$rest)
{
    return $GLOBALS['nds_uptime'];
}

/* one disk, sda, at index 1; every counter column answers the same value */
function cacti_snmp_walk($hostname, $community, $oid, ...$rest)
{
    if (str_ends_with($oid, '.1.1.2')) {
        return array(array('oid' => $oid . '.1', 'value' => 'sda'));
    }

    return array(array('oid' => $oid . '.1', 'value' => $GLOBALS['nds_counter']));
}

function cacti_log($message, $output = false, $environ = 'CMDPHP')
{
    $GLOBALS['nds_log'][] = $message;
}

function read_config_option($name, $force = false)
{
    return $GLOBALS['nds_settings'][$name] ?? null;
}

function set_config_option($name, $value)
{
    $GLOBALS['nds_settings'][$name] = $value;
}

function nds_state_dir(string $name): string
{
    return realpath($GLOBALS['nds_root']) . '/' . $name . '-' . \posix_geteuid();
}

beforeEach(function () {
    $GLOBALS['nds_root'] = \sys_get_temp_dir() . '/net-snmp-disk-' . bin2hex(random_bytes(8));
    mkdir($GLOBALS['nds_root'], 0700);
    $GLOBALS['nds_log']      = array();
    $GLOBALS['nds_settings'] = array();
    $this->savedEnviron = $GLOBALS['environ'] ?? null;
    $GLOBALS['environ'] = 'cmd';
});

afterEach(function () {
    $remove = function (string $path) use (&$remove): void {
        if (is_link($path) || is_file($path)) {
            unlink($path);
        } elseif (is_dir($path)) {
            chmod($path, 0700);
            foreach (scandir($path) as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    $remove($path . '/' . $entry);
                }
            }
            rmdir($path);
        }
    };
    $remove($GLOBALS['nds_root']);
    $GLOBALS['environ'] = $this->savedEnviron;
});

test('the disk scripts keep counters between polls in the private state directory', function (string $function, string $file, string $first, string $second) {
    $GLOBALS['nds_uptime']  = 1000;
    $GLOBALS['nds_counter'] = 100;
    expect($function(7))->toBe($first);

    $state = nds_state_dir('kadupul-net-snmp-devio') . '/' . $file;
    expect(fileperms(dirname($state)) & 0777)->toBe(0700)
        ->and(fileperms($state) & 0777)->toBe(0600)
        ->and(file_exists($GLOBALS['nds_root'] . '/cacti'))->toBeFalse();

    $GLOBALS['nds_uptime']  = 2000;
    $GLOBALS['nds_counter'] = 110;
    expect($function(7))->toBe($second);
})->with(array(
    'io' => array(__NAMESPACE__ . '\ss_net_snmp_disk_io', '7_io', 'reads:0 writes:0', 'reads:10 writes:10'),
    'bytes' => array(__NAMESPACE__ . '\ss_net_snmp_disk_bytes', '7_bytes', 'bytesread:0 byteswritten:0', 'bytesread:10 byteswritten:10'),
));

test('a state file linked from elsewhere is neither read nor written through', function () {
    $directory = nds_state_dir('kadupul-net-snmp-devio');
    mkdir($directory, 0700);
    $outside = $GLOBALS['nds_root'] . '/outside';
    file_put_contents($outside, '{"uptime":1,"dr1":1,"dw1":1}');
    link($outside, $directory . '/7_io');

    $GLOBALS['nds_uptime']  = 1000;
    $GLOBALS['nds_counter'] = 100;

    expect(ss_net_snmp_disk_io(7))->toBe('reads:0 writes:0')
        ->and(file_get_contents($outside))->toBe('{"uptime":1,"dr1":1,"dw1":1}');
});

test('without a private state directory the scripts report no previous sample and write nothing', function () {
    chmod($GLOBALS['nds_root'], 0777);
    $GLOBALS['nds_uptime']  = 1000;
    $GLOBALS['nds_counter'] = 100;

    expect(ss_net_snmp_disk_io(7))->toBe('reads:0 writes:0')
        ->and(ss_net_snmp_disk_io(7))->toBe('reads:0 writes:0')
        ->and(array_values(array_diff(scandir($GLOBALS['nds_root']), array('.', '..'))))->toBe(array());
});

test('a refused state directory is logged with its reason, once an hour, by each disk script', function (string $function, string $name) {
    chmod($GLOBALS['nds_root'], 0777);
    $GLOBALS['nds_uptime']  = 1000;
    $GLOBALS['nds_counter'] = 100;

    $function(7);
    $function(7);

    expect($GLOBALS['nds_log'])->toHaveCount(1)
        ->and($GLOBALS['nds_log'][0])->toStartWith('WARNING: ' . $name . ' keeps no previous sample')
        ->and($GLOBALS['nds_log'][0])->toContain('can be changed by other accounts');

    /* a report older than the interval is repeated */
    $GLOBALS['nds_settings']['state_refusal_logged_' . $name] = (string) (time() - 7200);
    $function(7);

    expect($GLOBALS['nds_log'])->toHaveCount(2);
})->with(array(
    'io' => array(__NAMESPACE__ . '\\ss_net_snmp_disk_io', 'ss_net_snmp_disk_io'),
    'bytes' => array(__NAMESPACE__ . '\\ss_net_snmp_disk_bytes', 'ss_net_snmp_disk_bytes'),
));

test('a working state directory logs nothing', function () {
    $GLOBALS['nds_uptime']  = 1000;
    $GLOBALS['nds_counter'] = 100;
    ss_net_snmp_disk_io(7);

    expect($GLOBALS['nds_log'])->toBe(array());
});

/*
 * The shipped script, run as the script server loads it, with the store it
 * builds from the environment. A byte-identical copy runs beside a lib/snmp.php
 * that answers the device from memory, so no device is contacted, and its
 * coverage is attributed to the script.
 */
function nds_native(string $function, ?\SebastianBergmann\CodeCoverage\CodeCoverage $coverage, bool $shared = false): array
{
    $root = dirname(__DIR__, 4);
    $directory = realpath(\sys_get_temp_dir()) . '/net-snmp-native-' . bin2hex(random_bytes(8));
    $remove = function (string $path) use (&$remove): void {
        if (is_link($path) || is_file($path)) {
            unlink($path);
        } elseif (is_dir($path)) {
            foreach (array_diff(scandir($path), array('.', '..')) as $entry) {
                $remove($path . '/' . $entry);
            }
            rmdir($path);
        }
    };
    try {
        foreach (array('scripts', 'lib', 'tmp') as $path) {
            mkdir($directory . '/' . $path, 0700, true);
        }
        $copy = $directory . '/scripts/' . $function . '.php';
        copy($root . '/scripts/' . $function . '.php', $copy);
        file_put_contents($directory . '/lib/snmp.php', <<<'PHP'
<?php
define('SNMP_POLLER', 1);
function cacti_snmp_get($hostname, $community, $oid, ...$rest) { return $GLOBALS['uptime']; }
/* one disk, sda, at index 1; every counter column answers the same value */
function cacti_snmp_walk($hostname, $community, $oid, ...$rest)
{
    if (str_ends_with($oid, '.1.1.2')) {
        return array(array('oid' => $oid . '.1', 'value' => 'sda'));
    }

    return array(array('oid' => $oid . '.1', 'value' => $GLOBALS['counter']));
}
PHP);
        file_put_contents($directory . '/driver.php', '<?php
require ' . var_export($root . '/src/Platform/Infrastructure/Legacy/PrivateStateStore.php', true) . ';
function cacti_sizeof($value) { return is_array($value) ? count($value) : 0; }
function db_fetch_row_prepared($sql, $params = array()) {
    return array_fill_keys(array("hostname", "snmp_community", "snmp_version", "snmp_username", "snmp_password", "snmp_auth_protocol", "snmp_priv_passphrase", "snmp_priv_protocol", "snmp_context", "snmp_port", "snmp_timeout", "ping_retries", "snmp_engine_id", "max_oids"), "");
}
function cacti_log($message, $output = false, $environ = "CMDPHP") { $GLOBALS["log"][] = array($environ, $message); }
function read_config_option($name, $force = false) { return $GLOBALS["settings"][$name] ?? null; }
function set_config_option($name, $value) { $GLOBALS["settings"][$name] = $value; }
$log = array();
$settings = array();
$called_by_script_server = true;
$poller_id = 1;
require ' . var_export($copy, true) . ';
$results = array();
foreach (array("cmd", "realtime") as $environ) {
    $uptime = 1000;
    $counter = 100;
    $results[$environ][] = ' . $function . '(7);
    $uptime = 2000;
    $counter = 110;
    $results[$environ][] = ' . $function . '(7);
}
print json_encode(array("results" => $results, "log" => $log, "settings" => array_keys($settings)));
');
        if ($shared) {
            /* a temporary directory any account can change, without the sticky bit */
            chmod($directory . '/tmp', 0777);
        }
        $command = array(PHP_BINARY, '-d', 'error_reporting=24575', '-d', 'display_errors=stderr', '-d', 'pcov.directory=/', '-d', 'sys_temp_dir=' . $directory . '/tmp');
        if ($coverage !== null) {
            file_put_contents($directory . '/coverage.php', '<?php define("RRD_TEST_COVERAGE_DIRECTORY", __DIR__); define("RRD_TEST_CLI_COVERAGE_COPY", ' . var_export($copy, true) . '); define("RRD_TEST_CLI_COVERAGE_SOURCE", ' . var_export($root . '/scripts/' . $function . '.php', true) . '); require ' . var_export($root . '/tests/Fixtures/rrd-process-coverage.php', true) . ';');
            array_push($command, '-d', 'auto_prepend_file=' . $directory . '/coverage.php');
        }
        $process = proc_open(array_merge($command, array($directory . '/driver.php')), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, $directory);
        expect($process)->toBeResource();
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        expect(proc_close($process))->toBe(0, $error . $output)->and($error)->toBe('');
        $state = array();
        foreach (glob($directory . '/tmp/*/*') as $file) {
            $state[basename(dirname($file))][basename($file)] = fileperms($file) & 0777;
        }
        if ($coverage !== null) {
            $reports = glob($directory . '/*.coverage');
            expect($reports)->toHaveCount(1);
            $coverage->merge(unserialize(file_get_contents($reports[0])));
        }

        return json_decode($output, true, 16, JSON_THROW_ON_ERROR) + array('state' => $state);
    } finally {
        $remove($directory);
    }
}

test('the shipped disk scripts keep counters between polls for the poller and for realtime', function (string $function, string $kind, string $first, string $second) {
    $run = nds_native($function, $this->getTestResultObject()->getCodeCoverage());
    $suffix = '-' . \posix_geteuid();

    expect($run['results'])->toBe(array('cmd' => array($first, $second), 'realtime' => array($first, $second)))
        ->and($run['state'])->toBe(array(
            'kadupul-net-snmp-devio' . $suffix => array('7_' . $kind => 0600),
            'kadupul-net-snmp-devio-rt' . $suffix => array('7_1_' . $kind . '_rt' => 0600),
        ))
        ->and($run['log'])->toBe(array());
})->with(array(
    'io' => array('ss_net_snmp_disk_io', 'io', 'reads:0 writes:0', 'reads:10 writes:10'),
    'bytes' => array('ss_net_snmp_disk_bytes', 'bytes', 'bytesread:0 byteswritten:0', 'bytesread:10 byteswritten:10'),
));

test('the shipped disk scripts refuse a shared temporary directory, keep no sample and log the refusal once', function (string $function, string $first) {
    $run = nds_native($function, $this->getTestResultObject()->getCodeCoverage(), true);

    /* no previous sample is ever found, so every poll reports zero */
    expect($run['results'])->toBe(array('cmd' => array($first, $first), 'realtime' => array($first, $first)))
        ->and($run['state'])->toBe(array())
        ->and($run['log'])->toHaveCount(1)
        ->and($run['log'][0][0])->toBe('POLLER')
        ->and($run['log'][0][1])->toStartWith('WARNING: ' . $function . ' keeps no previous sample')
        ->and($run['log'][0][1])->toContain('can be changed by other accounts')
        ->and($run['settings'])->toBe(array('state_refusal_logged_' . $function));
})->with(array(
    'io' => array('ss_net_snmp_disk_io', 'reads:0 writes:0'),
    'bytes' => array('ss_net_snmp_disk_bytes', 'bytesread:0 byteswritten:0'),
));
