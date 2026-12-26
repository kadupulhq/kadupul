<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\ReviewedDataPurge;

require_once __DIR__ . '/../Helpers/PhpSource.php';
$source = file_get_contents(__DIR__ . '/../../lib/api_data_source.php');
// Fixed first-party function only; no request or external input is executable.
eval('namespace ' . __NAMESPACE__ . ';' . \test_php_function_source($source, 'api_data_source_remove_multi'));
// nosemgrep: php.lang.security.eval-use.eval-use
// Same fixed-source boundary for the retain lifecycle.
eval('namespace ' . __NAMESPACE__ . ';' . \test_php_function_source($source, 'api_data_source_disable_multi'));
// nosemgrep: php.lang.security.eval-use.eval-use
function cacti_sizeof($value)
{
    return count($value);
}
function api_plugin_hook_function($name, $ids) {}
function read_config_option($key)
{
    return '';
}
function cacti_log($message) {}
function get_remote_poller_ids_from_data_sources($ids)
{
    $GLOBALS['reviewed_data_discovery']++;
    return [2, 3];
}
function db_fetch_assoc($sql)
{
    if (str_contains($sql, 'SELECT poller_id')) {
        $GLOBALS['reviewed_data_discovery']++;
        return [['poller_id' => 2], ['poller_id' => 3]];
    }
    return array_map(static fn($id) => ['id' => $id], range(1, 1001));
}
function array_rekey($rows, $key, $value)
{
    return array_column($rows, $value, $key);
}
function db_execute($sql, $log = true, $connection = null)
{
    $GLOBALS['reviewed_data_writes'][] = [$sql, $connection];
    return true;
}
function poller_push_to_remote_db_connect($id, $force)
{
    return 'collector-' . $id;
}
function api_data_source_cache_crc_update($id) {}

test('scoped retention skips remote writes across chunk boundary', function (?bool $propagate): void {
    $GLOBALS['reviewed_data_discovery'] = 0;
    $GLOBALS['reviewed_data_writes'] = [];
    if ($propagate === null) {
        api_data_source_disable_multi(range(1, 1001));
    } else {
        api_data_source_disable_multi(range(1, 1001), $propagate);
    }
    $primary = array_filter($GLOBALS['reviewed_data_writes'], static fn($write) => $write[1] === null);
    $remote = array_filter($GLOBALS['reviewed_data_writes'], static fn($write) => $write[1] !== null);
    expect($primary)->toHaveCount(4, 'Both primary chunks must disable data and clear polling')
        ->and($GLOBALS['reviewed_data_discovery'])->toBe($propagate === false ? 0 : 2)
        ->and($remote)->toHaveCount($propagate === false ? 0 : 8);
})->with('modes');

test('scoped purge never discovers or writes remote collectors', function (?bool $propagate): void {
    $GLOBALS['reviewed_data_discovery'] = 0;
    $GLOBALS['reviewed_data_writes'] = [];
    if ($propagate === null) {
        api_data_source_remove_multi([10, 20]);
    } else {
        api_data_source_remove_multi([10, 20], $propagate);
    }
    $remote = array_values(array_filter($GLOBALS['reviewed_data_writes'], static fn($write) => $write[1] !== null));
    expect($GLOBALS['reviewed_data_writes'])->not->toBeEmpty('Primary cleanup must still execute')
        ->and($GLOBALS['reviewed_data_discovery'])->toBe($propagate === false ? 0 : 1);
    if ($propagate === false) {
        expect($remote)->toBe([]);
    } else {
        expect(array_values(array_unique(array_column($remote, 1))))->toBe(['collector-2', 'collector-3']);
    }
})->with('modes');

dataset('modes', function (): iterable {
    yield 'reviewed lifecycle owns remote cleanup' => [false];
    yield 'explicit legacy propagation' => [true];
    yield 'existing callers preserve propagation' => [null];
});
