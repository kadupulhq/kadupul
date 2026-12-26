<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\ReviewedRemovalHookBoundary;

use PDO;
use RuntimeException;

require_once __DIR__ . '/../Helpers/PhpSource.php';
foreach (['api_device.php' => ['api_device_remove_multi', 'api_device_purge_from_remote'], 'api_graph.php' => ['api_delete_graphs', 'api_graph_remove_multi'], 'api_data_source.php' => ['api_data_source_remove_multi']] as $file => $functions) {
    $source = file_get_contents(__DIR__ . '/../../lib/' . $file);
    foreach ($functions as $function) {
        // Fixed first-party lifecycle bodies; no external executable input.
        eval('namespace ' . __NAMESPACE__ . '; use RuntimeException; use PDO;' . \test_php_function_source($source, $function)); // nosemgrep: php.lang.security.eval-use.eval-use
    }
}
function api_graph_remove_bad_graphs(&$ids) {}
function api_graph_remove_aggregate_items($ids, $reject = false) {}
function cacti_sizeof($rows)
{
    return count($rows);
}
function array_rekey($rows, $key, $value)
{
    return array_column($rows, $value, $key);
}
function array_to_sql_or($ids, $column)
{
    return $column . ' IN (' . implode(',', $ids) . ')';
}
function read_config_option($key)
{
    return '';
}
function cacti_log($message) {}
function set_config_option($key, $value) {}
function db_fetch_assoc($sql)
{
    return $GLOBALS['hook_boundary_reads']++ < 2 ? [['local_data_id' => 10]] : [];
}
function db_fetch_cell_prepared($sql, $parameters)
{
    return $GLOBALS['hook_boundary_poller'];
}
function db_execute($sql)
{
    $GLOBALS['hook_boundary_writes'][] = $sql;
    return true;
}
function db_execute_prepared($sql, $parameters)
{
    $GLOBALS['hook_boundary_writes'][] = $sql;
    return true;
}
function api_plugin_hook_function($name, $ids)
{
    $GLOBALS['hook_boundary_events'][] = $name;
    if ($name === $GLOBALS['hook_boundary_inject']) {
        $GLOBALS['hook_boundary_changed'] = true;
    }
}

test('scoped remote purge cannot open an untracked connection', function (): void {
    $this->expectException(RuntimeException::class);
    $this->expectExceptionMessage('Reviewed collector connection unavailable');
    api_device_purge_from_remote([7], 3, [7 => ['graphs' => [], 'data_sources' => []]]);
});

test('scoped remote purge requires an active transaction', function (): void {
    $this->expectException(RuntimeException::class);
    $this->expectExceptionMessage('Reviewed collector transaction unavailable');
    api_device_purge_from_remote([7], 3, [7 => ['graphs' => [], 'data_sources' => []]], new PDO('sqlite::memory:'));
});

test('device hook ownership change stops before any write', function (): void {
    $GLOBALS['hook_boundary_writes'] = $GLOBALS['hook_boundary_events'] = [];
    $GLOBALS['hook_boundary_inject'] = 'device_remove';
    $GLOBALS['hook_boundary_changed'] = false;
    try {
        api_device_remove_multi([7], 2, [], [], static function (): void {
            expect($GLOBALS['hook_boundary_changed'])->toBeTrue();
            throw new RuntimeException('Ownership changed');
        });
        $this->fail('Changed ownership was accepted');
    } catch (RuntimeException $error) {
        expect($error->getMessage())->toBe('Ownership changed');
    }
    expect($GLOBALS['hook_boundary_writes'])->toBe([]);
});

test('graphless purge revalidates after host mutation', function (): void {
    $GLOBALS['hook_boundary_writes'] = $GLOBALS['hook_boundary_events'] = [];
    $GLOBALS['hook_boundary_inject'] = null;
    $GLOBALS['hook_boundary_poller'] = 1;
    $verifications = 0;
    try {
        api_device_remove_multi([7], 2, [
            'graphs' => [],
            'data_sources' => [10],
            'by_device' => [7 => ['poller_id' => 1]],
        ], [], static function () use (&$verifications): void {
            ++$verifications;
            if ($verifications === 2) {
                expect($GLOBALS['hook_boundary_writes'])->toContain('DELETE FROM host WHERE id IN (7) AND poller_id = 1');
                throw new RuntimeException('Post-host ownership changed');
            }
        });
        $this->fail('Post-host mutation was not revalidated');
    } catch (RuntimeException $error) {
        expect($error->getMessage())->toBe('Post-host ownership changed');
    }
    expect($verifications)->toBe(2);
});

test('collector hook cannot redirect removal', function (int $current, array $connections): void {
    $GLOBALS['hook_boundary_writes'] = $GLOBALS['hook_boundary_events'] = [];
    $GLOBALS['hook_boundary_inject'] = 'device_remove';
    $GLOBALS['hook_boundary_poller'] = $current;
    expect(fn() => api_device_remove_multi([7], 2, ['by_device' => [7 => ['poller_id' => 2]]], $connections, static function (): void {}))->toThrow(function (RuntimeException $error): void {
        expect($error->getMessage())->toBe('Reviewed collector ownership changed');
    }, message: 'Unreviewed collector accepted');
    expect($GLOBALS['hook_boundary_writes'])->toBe([]);
})->with('collector changes');

dataset('collector changes', function (): iterable {
    yield 'hook moves device to another remote' => [3, []];
    yield 'hook moves device to primary' => [1, []];
    yield 'missing reviewed transaction' => [2, []];
});

test('reviewed dependency policy runs after each removal hook', function (?string $hook): void {
    $GLOBALS['hook_boundary_reads'] = 0;
    $GLOBALS['hook_boundary_writes'] = $GLOBALS['hook_boundary_events'] = [];
    $GLOBALS['hook_boundary_inject'] = $hook;
    $GLOBALS['hook_boundary_changed'] = false;
    $graphs = [7];
    try {
        api_delete_graphs($graphs, 2, [10], static function (): void {
            $GLOBALS['hook_boundary_events'][] = 'verify';
            if ($GLOBALS['hook_boundary_changed']) {
                throw new RuntimeException('Graph data-source scope changed');
            }
        });
        expect($hook)->toBeNull();
    } catch (RuntimeException $error) {
        expect($hook)->not->toBeNull()
            ->and($error->getMessage())->toBe('Graph data-source scope changed');
        foreach ($GLOBALS['hook_boundary_writes'] as $sql) {
            expect($sql)->not->toContain('DELETE FROM graph_');
        }
        if ($hook === 'data_source_remove') {
            expect($GLOBALS['hook_boundary_writes'])->toBe([]);
        }
    }
    expect($GLOBALS['hook_boundary_events'])->toBe($hook === 'data_source_remove' ? ['data_source_remove', 'verify'] : ['data_source_remove', 'verify', 'graphs_remove', 'verify']);
})->with('boundaries');

dataset('boundaries', function (): iterable {
    yield 'source hook changes scope' => ['data_source_remove'];
    yield 'graph hook changes scope' => ['graphs_remove'];
    yield 'unchanged dependencies proceed' => [null];
});
