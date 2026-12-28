<?php

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\Unit\SnmpUptime;

require_once dirname(__DIR__) . '/Helpers/PhpSource.php';

$root = dirname(__DIR__, 2);
foreach (['lib/snmp.php' => ['cacti_snmp_select_uptime', 'cacti_snmp_select_reindex_uptime'], 'cmd.php' => ['update_system_mibs', 'ping_and_reindex_check']] as $path => $functions) {
    $source = file_get_contents($root . '/' . $path);
    foreach ($functions as $name) {
        eval('namespace ' . __NAMESPACE__ . ';' . \test_php_function_source($source, $name));
    }
}

function db_fetch_row_prepared($sql, $params)
{
    return ['id' => $params[0], 'ping_port' => 0, 'ping_method' => 1,
        'availability_method' => 1, 'ping_timeout' => 500, 'ping_retries' => 1];
}

function cacti_sizeof($rows)
{
    return count($rows);
}

function open_snmp_session($id, $row)
{
    return $GLOBALS['fixtureUptime'];
}

function cacti_snmp_session_get($session, $oid)
{
    return $session[$oid] ?? false;
}

function db_execute_prepared($sql, $params)
{
    $GLOBALS['uptimeWrites'][] = $params;
}

test('device polling writes one uptime and ignores an engine reporting the Unix clock', function (): void {
    $GLOBALS['uptimeWrites'] = [];
    $GLOBALS['fixtureUptime'] = ['.1.3.6.1.6.3.10.2.1.3.0' => (string) time(), '.1.3.6.1.2.1.1.3.0' => '3015'];
    try {
        update_system_mibs(17);
        expect($GLOBALS['uptimeWrites'])->toBe([[3015, 17]]);
        $GLOBALS['fixtureUptime'] = [];
        update_system_mibs(17);
        expect($GLOBALS['uptimeWrites'])->toBe([[3015, 17]]);
    } finally {
        unset($GLOBALS['fixtureUptime'], $GLOBALS['uptimeWrites']);
    }
});

test('display uses plausible elapsed time while reindex follows the Spine counter', function (): void {
    $now = 1784363931;
    expect(cacti_snmp_select_uptime(3015, $now, $now))->toBe(3015)
        ->and(cacti_snmp_select_uptime(250000, 50000000, $now))->toBe(5000000000)
        ->and(cacti_snmp_select_uptime(4000000, 600, $now))->toBe(4000000)
        ->and(cacti_snmp_select_uptime(false, '600', $now))->toBe(60000)
        ->and(cacti_snmp_select_uptime('U', 'U', $now))->toBeFalse()
        ->and(cacti_snmp_select_reindex_uptime(3015, $now))->toBe($now * 100)
        ->and(cacti_snmp_select_reindex_uptime(4000000, 600))->toBe(60000)
        ->and(cacti_snmp_select_reindex_uptime(4000000, '0'))->toBe(0)
        ->and(cacti_snmp_select_reindex_uptime('0', 'U'))->toBe(0)
        ->and(cacti_snmp_select_reindex_uptime('4294967295', '2147483647'))->toBe(214748364700);
});

test('reindex rejects malformed responses and falls back to valid system ticks', function (): void {
    foreach (['U', '', false, null, -1, '-1', '1.5', '1e3', [], true, 1.5, '2147483648'] as $engine) {
        expect(cacti_snmp_select_reindex_uptime('4200', $engine))->toBe(4200);
    }
    foreach (['U', '', false, null, -1, '1.5', '1e3', [], true, '4294967296'] as $system) {
        expect(cacti_snmp_select_reindex_uptime($system, 'U'))->toBeFalse();
    }
});

class Net_Ping
{
    public array $host;
    public int $port;

    public function ping(...$settings): bool
    {
        return true;
    }
}

function update_host_status(...$args): void {}
function cacti_log(...$args): void {}
function debug_level($hostId, $level)
{
    return $level;
}

function db_fetch_assoc_prepared($sql, $params): array
{
    return [[
        'data_query_id' => 8,
        'action' => POLLER_ACTION_SNMP,
        'op' => '<',
        'assert_value' => $GLOBALS['uptimeBaseline'],
        'arg1' => '.1.3.6.1.2.1.1.3.0',
    ]];
}

test('missing uptime does not replace the baseline or trigger a reindex on recovery', function (): void {
    require_once dirname(__DIR__, 2) . '/include/global_constants.php';
    $device = ['host_id' => 17, 'hostname' => 'fixture'];
    $oid = '.1.3.6.1.2.1.1.3.0';
    $GLOBALS['uptimeWrites'] = [];
    $GLOBALS['uptimeBaseline'] = '900';
    $GLOBALS['poller_id'] = 2;
    $GLOBALS['set_spike_kill'] = false;
    try {
        foreach ([false, [], [$oid => 'U']] as $sample) {
            $GLOBALS['fixtureUptime'] = $sample;
            ping_and_reindex_check($device, false);
            expect($GLOBALS['uptimeWrites'])->toBe([]);
        }

        $GLOBALS['fixtureUptime'] = [$oid => '1000'];
        foreach (['900', 'U', ''] as $previous) {
            $GLOBALS['uptimeBaseline'] = $previous;
            $GLOBALS['uptimeWrites'] = [];
            ping_and_reindex_check($device, false);
            expect($GLOBALS['uptimeWrites'])->toBe([[1000, 17, 8, $oid]])
                ->and($GLOBALS['set_spike_kill'])->toBeFalse();
        }

        $GLOBALS['uptimeBaseline'] = '1000';
        $GLOBALS['fixtureUptime'] = [$oid => '12'];
        $GLOBALS['uptimeWrites'] = [];
        ping_and_reindex_check($device, false);
        expect($GLOBALS['uptimeWrites'])->toBe([[2, POLLER_COMMAND_REINDEX, '17:8'], [12, 17, 8, $oid]])
            ->and($GLOBALS['set_spike_kill'])->toBeTrue();
    } finally {
        unset($GLOBALS['poller_id'], $GLOBALS['fixtureUptime'], $GLOBALS['uptimeWrites'], $GLOBALS['uptimeBaseline'], $GLOBALS['set_spike_kill']);
    }
});
