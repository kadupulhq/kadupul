<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\RemoteDataQueryHandoff;

use RuntimeException;

require_once __DIR__ . '/../Helpers/PhpSource.php';
$source = file_get_contents(__DIR__ . '/../../lib/data_query.php');
if (!is_string($source)) {
    throw new RuntimeException('Unable to read production data-query source');
}
eval('namespace ' . __NAMESPACE__ . ';' . \test_php_function_source($source, 'run_data_query_work'));
// nosemgrep: php.lang.security.eval-use.eval-use
const HOST_DOWN = 1;
function read_config_option(string $name): string
{
    return $name === 'remote_agent_timeout' ? RemoteQueryFixture::$timeout : '';
}
function db_column_exists(string $table, string $column): bool
{
    if ($table !== 'host' || $column !== 'poller_id') {
        throw new RuntimeException('Unexpected schema lookup');
    }
    return true;
}
function db_fetch_row_prepared(string $sql, array $parameters): array
{
    if (!str_contains($sql, 'SELECT status, disabled, poller_id') || $parameters !== [7]) {
        throw new RuntimeException('Unexpected device lookup');
    }
    return ['status' => 3, 'disabled' => '', 'poller_id' => 2];
}
function db_fetch_cell_prepared(string $sql, array $parameters): string
{
    if (!str_contains($sql, 'SELECT hostname') || !str_contains($sql, 'FROM poller') || $parameters !== [2]) {
        throw new RuntimeException('Unexpected collector lookup');
    }
    return RemoteQueryFixture::$hostname;
}
function gethostbyname(string $name): string
{
    return RemoteQueryFixture::$address;
}
function cacti_log(string $message, bool $output = false, string $environ = 'CMDPHP'): void {}
function cacti_sizeof(mixed $value): int
{
    return is_array($value) ? count($value) : 0;
}
function get_url_type(): string
{
    return 'https';
}
function cacti_http(string $url, int $timeout, array $allowed, int &$status = 0, string $connect = ''): string
{
    RemoteQueryFixture::$http[] = ['url' => $url, 'timeout' => $timeout, 'allowed' => $allowed, 'connect' => $connect];
    return RemoteQueryFixture::$response;
}
function automation_execute_data_query(int $host, int $query): bool
{
    RemoteQueryFixture::$automation[] = ['host' => $host, 'query' => $query];
    return true;
}
function api_plugin_hook_function(string $hook, array $arguments): array
{
    RemoteQueryFixture::$hooks[] = ['hook' => $hook, 'arguments' => $arguments];
    return $arguments;
}
function query_debug_timer_offset(string $section, string $message): void {}
function __esc(string $message): string
{
    return $message;
}

beforeEach(function (): void {
    $this->globals = [];
    foreach (['config', '_SESSION', 'input_types'] as $name) {
        $this->globals[$name] = ['present' => array_key_exists($name, $GLOBALS), 'value' => $GLOBALS[$name] ?? null];
    }
    $GLOBALS['config'] = ['poller_id' => 1, 'url_path' => '/kadupul/'];
    $GLOBALS['_SESSION'] = ['debug_log' => ['data_query' => ['previous diagnostic'], 'response' => 'previous response']];
    $GLOBALS['input_types'] = [];
    RemoteQueryFixture::$http = [];
    RemoteQueryFixture::$timeout = '30';
    RemoteQueryFixture::$hostname = 'collector.invalid';
    RemoteQueryFixture::$address = '10.20.30.40';
    RemoteQueryFixture::$automation = [];
    RemoteQueryFixture::$hooks = [];
});

afterEach(function (): void {
    foreach ($this->globals as $name => $previous) {
        if ($previous['present']) {
            $GLOBALS[$name] = $previous['value'];
        } else {
            unset($GLOBALS[$name]);
        }
    }
});

test('valid response preserves diagnostics and strict sanitization marker', function (array $marker, bool $expected): void {
    $_SESSION['inventory_diagnostics_sanitized'] = true;
    RemoteQueryFixture::$response = json_encode(['result' => true, 'data_query' => ['interface eth0', 'interface eth1']] + $marker, JSON_THROW_ON_ERROR);
    expect(run_data_query_work(7, 4))->toBeTrue()
        ->and($_SESSION['debug_log']['data_query'])->toBe(['interface eth0', 'interface eth1'])
        ->and($_SESSION['inventory_diagnostics_sanitized'])->toBe($expected);
    \PHPUnit\Framework\Assert::assertArrayNotHasKey('response', $_SESSION['debug_log']);
    expect(RemoteQueryFixture::$automation)->toBe([['host' => 7, 'query' => 4]])
        ->and(RemoteQueryFixture::$hooks)->toBe([['hook' => 'run_data_query', 'arguments' => ['host_id' => 7, 'snmp_query_id' => 4]]]);
    assertRemoteRequest();
})->with('sanitization markers');

dataset('sanitization markers', function (): iterable {
    yield 'strict true' => [['diagnostics_sanitized' => true], true];
    yield 'false' => [['diagnostics_sanitized' => false], false];
    yield 'integer one' => [['diagnostics_sanitized' => 1], false];
    yield 'string true' => [['diagnostics_sanitized' => 'true'], false];
    yield 'null' => [['diagnostics_sanitized' => null], false];
    yield 'missing' => [[], false];
});

test('configured remote timeout always fits the association worker budget', function (): void {
    foreach (['-5' => 1, '0' => 1, '30' => 30, '120' => 120, '300' => 300, '600' => 300] as $configured => $expected) {
        RemoteQueryFixture::$timeout = (string) $configured;
        RemoteQueryFixture::$response = '';
        RemoteQueryFixture::$http = [];
        expect(run_data_query_work(7, 4))->toBeFalse()
            ->and(RemoteQueryFixture::$http[0]['timeout'])->toBe($expected)
            ->and(\Kadupul\Inventory\Infrastructure\Legacy\DeviceWorkerTimeout::forRemoteCalls(1))->toBeGreaterThanOrEqual($expected + 120);
    }
});

test('malformed or pre upgrade response cannot run automation', function (string $response): void {
    RemoteQueryFixture::$response = $response;
    expect(run_data_query_work(7, 4))->toBeFalse()
        ->and(RemoteQueryFixture::$automation)->toBe([])
        ->and(RemoteQueryFixture::$hooks)->toBe([])
        ->and($_SESSION['debug_log']['data_query'])->toBe(['previous diagnostic']);
    \PHPUnit\Framework\Assert::assertArrayNotHasKey('inventory_diagnostics_sanitized', $_SESSION);
    assertRemoteRequest();
})->with('invalid responses');

dataset('invalid responses', function (): iterable {
    yield 'pre-upgrade empty response' => [''];
    yield 'non-JSON response' => ['not JSON'];
    yield 'JSON null' => ['null'];
    yield 'missing result' => ['{"data_query":[]}'];
    yield 'missing diagnostics' => ['{"result":true}'];
    yield 'scalar diagnostics' => ['{"result":true,"data_query":"interface eth0"}'];
    yield 'null diagnostics' => ['{"result":true,"data_query":null}'];
    yield 'integer result' => ['{"result":1,"data_query":[]}'];
    yield 'string result' => ['{"result":"true","data_query":[]}'];
});

test('collector that resolves to a reserved address is not contacted', function (string $hostname, string $address): void {
    RemoteQueryFixture::$hostname = $hostname;
    RemoteQueryFixture::$address = $address;
    RemoteQueryFixture::$response = json_encode(['result' => true, 'data_query' => []], JSON_THROW_ON_ERROR);
    expect(run_data_query_work(7, 4))->toBeFalse()
        ->and(RemoteQueryFixture::$http)->toBe([])
        ->and(RemoteQueryFixture::$automation)->toBe([]);
})->with('refused collectors');

dataset('refused collectors', function (): iterable {
    yield 'name resolving to the metadata address' => ['collector.invalid', '169.254.169.254'];
    yield 'metadata address' => ['169.254.169.254', ''];
    yield 'IPv4-mapped metadata address' => ['[::ffff:169.254.169.254]', ''];
    yield 'NAT64 metadata address' => ['64:ff9b::a9fe:a9fe', ''];
    yield 'IPv6 link-local' => ['fe80::1', ''];
    yield 'this network' => ['0.0.0.0', ''];
    yield 'unresolvable name' => ['collector.invalid', 'collector.invalid'];
    yield 'header injection' => ["collector.invalid\r\nX-Injected: 1", '10.20.30.40'];
});

test('collector request connects to the checked address', function (): void {
    RemoteQueryFixture::$hostname = '[fd00::5]';
    RemoteQueryFixture::$response = '';
    expect(run_data_query_work(7, 4))->toBeFalse()
        ->and(RemoteQueryFixture::$http)->toBe([['url' => 'https://[fd00::5]/kadupul/remote_agent.php?action=runquery&host_id=7&data_query_id=4', 'timeout' => 30, 'allowed' => ['[fd00::5]'], 'connect' => 'fd00::5']]);

    foreach (['127.0.0.1', '10.1.2.3'] as $address) {
        RemoteQueryFixture::$hostname = 'collector.invalid';
        RemoteQueryFixture::$address = $address;
        RemoteQueryFixture::$http = [];
        run_data_query_work(7, 4);
        expect(RemoteQueryFixture::$http[0]['connect'])->toBe($address);
    }
});

function assertRemoteRequest(): void
{
    expect(RemoteQueryFixture::$http)->toBe([['url' => 'https://collector.invalid/kadupul/remote_agent.php?action=runquery&host_id=7&data_query_id=4', 'timeout' => 30, 'allowed' => ['collector.invalid'], 'connect' => '10.20.30.40']]);
}

final class RemoteQueryFixture
{
    public static string $response;
    public static string $timeout = '30';
    public static string $hostname = 'collector.invalid';
    public static string $address = '10.20.30.40';
    /** @var list<array{url: string, timeout: int, allowed: list<string>, connect: string}> */
    public static array $http = [];
    /** @var list<array{host: int, query: int}> */
    public static array $automation = [];
    /** @var list<array{hook: string, arguments: array{host_id: int, snmp_query_id: int}}> */
    public static array $hooks = [];
}
