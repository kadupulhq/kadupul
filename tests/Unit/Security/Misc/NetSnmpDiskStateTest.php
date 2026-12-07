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

function nds_state_dir(string $name): string
{
    return realpath($GLOBALS['nds_root']) . '/' . $name . '-' . \posix_geteuid();
}

beforeEach(function () {
    $GLOBALS['nds_root'] = \sys_get_temp_dir() . '/net-snmp-disk-' . bin2hex(random_bytes(8));
    mkdir($GLOBALS['nds_root'], 0700);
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
