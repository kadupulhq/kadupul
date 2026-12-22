<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

// Runs the shipped aggregate creation with the request bin/legacy-graph-editor.php
// prepares for it, while the graph items cannot be stored, and prints what followed.
// Native probes verify SQL atomicity and rollback on both engines separately, and
// GraphEditorWorkerAccessTest what the worker does with the refusal.
$root = dirname(__DIR__, 2);
require $root . '/tests/Helpers/PhpSource.php';
$trace = ['items' => [], 'generation' => 0, 'graph_creation_arguments' => [], 'mutation_results' => []];
$_SESSION = ['sess_user_id' => 1];
$_POST = ['drp_action' => '9', 'title_format' => 'Aggregate', 'graph_template_id' => '1', 'item_no' => '1'];
function isset_request_var($key)
{
    return isset($_POST[$key]);
}
function get_request_var($key, $default = '')
{
    return $_POST[$key] ?? $default;
}
function get_nfilter_request_var($key, $default = '')
{
    return get_request_var($key, $default);
}
function set_request_var($key, $value)
{
    $_POST[$key] = $value;
}
function form_input_validate($value, ...$options)
{
    return $value;
}
function is_error_message()
{
    return false;
}
function cacti_sizeof($value)
{
    return count($value);
}
function aggregate_validate_graph_items($post, &$items) {}
function aggregate_graph_save(...$arguments)
{
    $GLOBALS['trace']['graph_creation_arguments'][] = $arguments;
    return 42;
}
function aggregate_graph_fetch_rows($sql, $parameters = [])
{
    return str_contains($sql, 'FROM graph_templates_item') ? [['id' => 7, 'sequence' => 1]] : [];
}
function aggregate_graph_save_row($row, $table)
{
    return 1;
}
function aggregate_graph_mutation(callable $operation): bool
{
    $result = $operation();
    $GLOBALS['trace']['mutation_results'][] = $result;
    return $result === true;
}
function aggregate_graph_items_save($items, $table)
{
    $GLOBALS['trace']['items'][] = ['items' => $items, 'table' => $table];
    return false;
}
function aggregate_create_update(...$arguments)
{
    $GLOBALS['trace']['generation']++;
    return true;
}
eval(test_php_function_source(file_get_contents($root . '/lib/functions.php'), 'array_rekey'));
$aggregateSource = file_get_contents($root . '/lib/aggregate.php');
foreach (['aggregate_graph_validate_request_items', 'api_aggregate_create_from_request'] as $function) {
    eval(test_php_function_source($aggregateSource, $function));
}
$localGraphId = 0;
$trace['result'] = api_aggregate_create_from_request([11], $localGraphId);
$trace['local_graph_id'] = $localGraphId;
echo json_encode($trace, JSON_THROW_ON_ERROR);
