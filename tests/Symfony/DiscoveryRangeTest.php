<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DiscoveryRange;

use Kadupul\Automation\Domain\DiscoveryRange;

require_once dirname(__DIR__) . '/Helpers/PhpSource.php';

/** Spellings legacy handles consistently: the new parser must count exactly what poller_automation.php scans. */
const SHARED = ['192.168.1.0/24', ' 10.0.0.0/8 ', '10.1.2.3/24', '172.16.0.0/255.255.0.0', '192.168.1.0/255.255.255.0', '192.168.1.7/32',
    '192.168.1.6/31', '10.0.0.0/30', '0.0.0.0/1', '255.255.255.255/32', '10.0.0.0/255.255.255.255', '10.0.0.0/255.255.255.254', '10.0.0.0/128.0.0.0',
    '10.1.*.*', '10.*.*.*', '10.1.2.*', '10.*.5.6', '192.168.1.10', '0.0.0.0', '255.255.255.255',
    '', ' ', '10.0.0.0/0', '10.0.0.0/33', '10.0.0.0/255.0.255.0', '10.0.0.0/0.0.0.0', '10.0.0.0/255.255.255.256', '300.1.1.1/24', '10.0.0/24',
    '*.1.2.3', '10.1*.*.0', '10.1.*', 'host.example.net', '10.0.0.1-10.0.0.9', 'a.b.c.d', '192.168.1', '01.2.3.4/24'];

test('counts match the legacy network calculator', function (): void {
    $legacy = legacyCounts(SHARED);
    foreach (SHARED as $range) {
        expect(DiscoveryRange::addresses($range))->toBe($legacy[$range], "'$range'");
    }
    // The corpus reaches every kind of range, valid and invalid.
    expect(array_values(array_intersect([1, 254, 16777214], array_filter($legacy, 'is_int'))))->toBe([1, 254, 16777214])
        ->and(count(array_filter($legacy, 'is_null')))->toBeGreaterThan(10);
});

test('spellings legacy miscounted are refused', function (): void {
    // Legacy turned an IPv6 prefix into 0.0.0.0, read only the first two parts of a/b/c, and truncated fractional or exponent prefix lengths.
    $refused = ['::1/24', '10.0.0.0/24/8', '10.0.0.0/24.5', '10.0.0.0/2e1', '10.0.0.0/ 24'];
    foreach (legacyCounts($refused) as $range => $count) {
        expect($count)->toBeInt("legacy counted '$range'")
            ->and(DiscoveryRange::addresses($range))->toBeNull($range);
    }
});

test('totals add every range and name the first invalid one', function (): void {
    expect(DiscoveryRange::total('192.168.1.0/24,10.0.0.1, 10.1.*.*'))->toBe([254 + 1 + 65534, null])
        ->and(DiscoveryRange::total('192.168.1.0/24, 10.0.0.0/33 ,nonsense'))->toBe([null, '10.0.0.0/33']);
    // A trailing comma leaves an empty range, which legacy also refused.
    expect(DiscoveryRange::total('192.168.1.0/24,'))->toBe([null, ''])
        ->and(DiscoveryRange::total('0.0.0.0/1,128.0.0.0/1'))->toBe([2147483646 * 2, null]);
});

/**
 * @param list<string> $ranges
 * @return array<string, ?int>
 */
function legacyCounts(array $ranges): array
{
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/lib/api_automation.php');
    $functions = '';
    foreach (['automation_get_valid_ip', 'automation_get_valid_subnet_cidr', 'automation_get_valid_mask', 'automation_get_network_info', 'automation_calculate_total_ips'] as $name) {
        $functions .= test_php_function_source($source, $name) . "\n";
    }
    $stubs = 'const MESSAGE_LEVEL_ERROR = 3; function automation_debug($m) {} function raise_message(...$a) {} function __($m) { return $m; }'
        . ' function cacti_sizeof($v) { return is_array($v) || $v instanceof Countable ? count($v) : 0; }';
    $code = $stubs . $functions . '$out = []; foreach (json_decode($argv[1], true) as $r) { $c = automation_calculate_total_ips($r); $out[] = $c === false ? null : $c; }'
        . ' echo json_encode($out);';
    $result = test_php_run([PHP_BINARY, '-d', 'display_errors=stderr', '-r', $code, '--', json_encode($ranges, JSON_THROW_ON_ERROR)]);
    expect($result['status'])->toBe(0, $result['err']);
    $counts = json_decode($result['out'], true, flags: JSON_THROW_ON_ERROR);
    expect($counts)->toBeArray()
        ->toHaveCount(count($ranges));
    return array_combine($ranges, $counts);
}

test('a queued host ending in 255 is valid inside a wider subnet', function (): void {
    $root = dirname(__DIR__, 2);
    $network = (string) file_get_contents($root . '/lib/api_automation.php');
    $poller = (string) file_get_contents($root . '/poller_automation.php');
    $code = <<<'PHP'
namespace DiscoveryQueueFixture;
const POLLER_VERBOSITY_MEDIUM = 3;
function db_fetch_row_prepared($sql, $params) {
    if (str_contains($sql, 'FROM automation_networks')) {
        return ['name' => 'fixture', 'dns_servers' => '', 'enable_netbios' => ''];
    }
    if (str_contains($sql, 'FROM automation_ips')) {
        return array_shift($GLOBALS['queue']) ?? [];
    }
    return [];
}
function db_fetch_cell_prepared($sql, $params) { return 'run'; }
function db_fetch_assoc($sql) { return []; }
function db_execute_prepared($sql, $params) {}
function cacti_sizeof($items) { return count($items); }
function cacti_log(...$args) {}
function automation_get_pid() { return 'fixture'; }
function automation_debug($message) {}
function gethostbyaddr($ip) { return $ip; }
// Stop at the queue transition before the worker creates a network client.
function markIPRunning($ip, $network) { echo $ip; exit(0); }
function markIPDone($ip, $network) {}
PHP;
    $code .= test_php_function_source($network, 'automation_get_next_host')
        . test_php_function_source($poller, 'discoverDevices') . <<<'PHP'
$ip = automation_get_next_host('192.0.2.1', 510, 254, '192.0.2.0/23');
$GLOBALS['queue'] = [['ip_address' => '255.255.255.255'], ['ip_address' => $ip]];
discoverDevices(1, 1);
PHP;
    expect(DiscoveryRange::addresses('192.0.2.0/23'))->toBe(510)
        ->and(DiscoveryRange::addresses('192.0.2.0-2001:db8::1'))->toBeNull()
        ->and(DiscoveryRange::addresses('192.0.2.1-'))->toBeNull();
    $result = test_php_run([PHP_BINARY, '-d', 'display_errors=stderr', '-r', $code]);
    expect($result['status'])->toBe(0, $result['err'])
        ->and($result['out'])->toBe('192.0.2.255');
});
