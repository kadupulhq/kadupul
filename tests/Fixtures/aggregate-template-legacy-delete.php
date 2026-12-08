<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

// Runs the real aggregate_form_actions() (or the function named by the third argument) from aggregate_templates.php with only the request helpers and
// the database writers replaced, and reports every write it attempted, the status and the output.
$root = dirname(__DIR__, 2);
require $root . '/tests/Helpers/PhpSource.php';
$trace = ['writes' => [], 'messages' => [], 'page' => false];
register_shutdown_function(static function (): void {
    echo "\n" . json_encode($GLOBALS['trace'] + ['status' => http_response_code()], JSON_THROW_ON_ERROR);
});
$_POST = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);
function get_filter_request_var($key, ...$options)
{
    return $_POST[$key] ?? null;
}
function get_nfilter_request_var($key, $default = '')
{
    return $_POST[$key] ?? $default;
}
function isset_request_var($key)
{
    return isset($_POST[$key]);
}
function html_escape($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES);
}
function __($message)
{
    return $message;
}
function db_execute(...$arguments)
{
    $GLOBALS['trace']['writes'][] = $arguments;
    return true;
}
function db_execute_prepared(...$arguments)
{
    return db_execute(...$arguments);
}
function raise_message(...$arguments)
{
    $GLOBALS['trace']['messages'][] = $arguments;
}
// The rest of what the previous implementation of the function called, so a regression to it records its
// writes and its page instead of dying on an undefined function.
function sanitize_unserialize_selected_items($value)
{
    return unserialize($value, ['allowed_classes' => false]);
}
function array_to_sql_or($values, $column)
{
    return implode(' OR ', array_map(static fn($value): string => $column . '=' . (int) $value, $values));
}
function input_validate_input_number($value) {}
function cacti_sizeof($value)
{
    return is_countable($value) ? count($value) : 0;
}
function db_fetch_cell_prepared(...$arguments)
{
    return 'Template';
}
function escape_page_action($actions, $action)
{
    return 'Delete';
}
function top_header()
{
    $GLOBALS['trace']['page'] = true;
}
function bottom_footer() {}
function form_start(...$arguments) {}
function form_end(...$arguments) {}
function html_start_box(...$arguments) {}
function html_end_box(...$arguments) {}
function __esc($message)
{
    return $message;
}
$aggregate_actions = [1 => 'Delete'];
$source = file_get_contents($argv[2] ?? $root . '/aggregate_templates.php');
$function = $argv[3] ?? 'aggregate_form_actions';
eval(test_php_function_source($source, $function));
$function();
