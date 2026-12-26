<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\ReviewedAggregateRemoval;

use RuntimeException;

require_once __DIR__ . '/../Helpers/PhpSource.php';
$source = file_get_contents(__DIR__ . '/../../lib/api_graph.php');
foreach (['api_graph_remove_aggregate_items', 'api_graph_remove_multi'] as $function) {
    // Fixed first-party function bodies; no request or external executable input.
    eval('namespace ' . __NAMESPACE__ . '; use RuntimeException;' . str_replace('__DIR__', var_export(dirname(__DIR__, 2) . '/lib', true), \test_php_function_source($source, $function))); // nosemgrep: php.lang.security.eval-use.eval-use
}
function cacti_sizeof($rows)
{
    return count($rows);
}
function array_rekey($rows, $key, $value)
{
    return array_column($rows, $value, $key);
}
function api_graph_remove_bad_graphs(&$ids) {}
function set_config_option($key, $value) {}
function db_execute($sql)
{
    $GLOBALS['aggregate_writes'][] = $sql;
}
function api_aggregate_disassociate($aggregate, $graph)
{
    $GLOBALS['aggregate_detached'][] = [$aggregate, $graph];
}
function api_plugin_hook_function($name, $ids)
{
    $GLOBALS['aggregate_live'] = $GLOBALS['aggregate_injected'];
}
function db_fetch_assoc_prepared($sql, $parameters)
{
    $table = str_contains($sql, 'FROM aggregate_graphs_items') ? 'aggregate_graphs_items' : 'aggregate_graphs';
    if (str_contains($sql, 'FOR UPDATE')) {
        $GLOBALS['aggregate_locks'][] = [$table, $parameters];
    }
    return $GLOBALS['aggregate_live'] === $table ? [['local_graph_id' => 42, 'aggregate_graph_id' => 11]] : [];
}
function aggregate_graph_mutation(callable $operation): bool
{
    return $operation() === true;
}
function aggregate_graph_fetch_rows($sql, $parameters)
{
    return db_fetch_assoc_prepared($sql, $parameters);
}

test('rechecks after hook before disassociation', function (?string $table, int $count): void {
    $GLOBALS['aggregate_live'] = null;
    $GLOBALS['aggregate_injected'] = $table;
    $GLOBALS['aggregate_writes'] = $GLOBALS['aggregate_detached'] = $GLOBALS['aggregate_locks'] = [];
    try {
        api_graph_remove_multi(range(1, $count), true);
        expect($table)->toBeNull('Changed aggregate membership must fail closed');
    } catch (RuntimeException $error) {
        expect($table)->not->toBeNull()
            ->and($error->getMessage())->toBe('Graph aggregate scope changed');
    }
    expect($GLOBALS['aggregate_detached'])->toBe([])
        ->and($GLOBALS['aggregate_locks'])->not->toBeEmpty()
        ->and($GLOBALS['aggregate_writes'])->toHaveCount($table === null ? ($count > 1000 ? 10 : 5) : 0);
})->with('memberships');

dataset('memberships', function (): iterable {
    foreach ([1, 1001] as $count) {
        yield "unchanged $count" => [null, $count];
        yield "aggregate parent $count" => ['aggregate_graphs', $count];
        yield "aggregate member $count" => ['aggregate_graphs_items', $count];
    }
});

test('legacy disassociation remains available', function (): void {
    $GLOBALS['aggregate_live'] = 'aggregate_graphs_items';
    $GLOBALS['aggregate_detached'] = [];
    api_graph_remove_aggregate_items([7]);
    expect($GLOBALS['aggregate_detached'])->toBe([[42, [7]]]);
});
