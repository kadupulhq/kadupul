<?php

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

// The popup's web-session, database and renderer boundary for the wire-level test.
require getenv('KADUPUL_REALTIME_HTTP_ROOT') . '/include/global_constants.php';
require getenv('KADUPUL_REALTIME_HTTP_ROOT') . '/lib/html_utility.php';
require getenv('KADUPUL_REALTIME_HTTP_ROOT') . '/lib/headers_secure.php';
$config = [
    'base_path' => getcwd(),
    'include_path' => getenv('KADUPUL_REALTIME_HTTP_ROOT') . '/include',
    'url_path' => '/',
    'is_web' => true,
    'cacti_version' => 'realtime-fixture',
    'cacti_server_os' => 'unix',
];
session_save_path(getcwd() . '/cache');
session_start();
$_SESSION = ['sess_user_id' => 42, 'sess_realtime_hash' => 'fixture'];
require $config['include_path'] . '/csrf.php';
$realtime_window = [60 => '1 minute'];
$realtime_refresh = [10 => '10 seconds'];
header("Content-Security-Policy: script-src 'nonce-" . CactiSecureHeaders::getNonce() . "'");
function read_config_option($name)
{
    return match ($name) {
        'csrf_secret' => getenv('KADUPUL_REALTIME_HTTP_CSRF_SECRET'),
        'realtime_enabled' => 'on',
        'realtime_interval' => 10,
        'realtime_cache_path' => getcwd() . '/cache',
        default => '',
    };
}
function read_user_setting($name, $default = null) { return $name === 'realtime_size' ? '60' : $default; }
function is_realm_allowed($realm) { return $realm === 25; }
function is_graph_allowed($graph, $user) { return $graph === 7 && $user === 42; }
function cacti_sizeof($value) { return is_countable($value) ? count($value) : 0; }
function __($format, ...$arguments) { return sprintf($format, ...$arguments); }
function html_escape($text) { return htmlspecialchars((string) $text, ENT_QUOTES); }
function get_selected_theme() { return 'classic'; }
function display_output_messages($print) { return 'null'; }
function html_common_header($title) { echo '<title>' . html_escape($title) . '</title>'; }
function db_fetch_row_prepared(...$args) { return ['width' => 800, 'height' => 200]; }
function db_fetch_cell_prepared(...$args) { return '1'; }
function cacti_exec(...$args) { return 0; }
function rrdtool_function_graph(...$args)
{
    file_put_contents(getcwd() . '/cache/dimensions.json', json_encode([$args[2]['graph_width'], $args[2]['graph_height']], JSON_THROW_ON_ERROR));
    return 'Rendered';
}
