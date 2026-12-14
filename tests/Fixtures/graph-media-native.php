<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

require getenv('GRAPH_MEDIA_ROOT') . '/include/global_constants.php';
require getenv('GRAPH_MEDIA_ROOT') . '/lib/html_utility.php';

$config = ['poller_id' => (int) getenv('GRAPH_MEDIA_POLLER'), 'url_path' => '/cacti/'];
$_SESSION = ['sess_user_id' => 42];
$_CACTI_REQUEST = [];
header('Content-Security-Policy: default-src \'self\'');
setcookie('graph_fixture', 'admitted');
if (($_COOKIE['graph_fixture_login'] ?? '') === 'signed-out') {
    echo isset($auth_json) ? '{"status":"500","statusText":"Not Logged In"}' : 'FATAL: You must be logged in';
    exit;
}

function api_plugin_hook_function($hook) {
    if (isset($GLOBALS['auth_json'])) { header('Content-Length: 10'); }
    echo 'native diagnostics';
}
function read_config_option($name) { return $name === 'stats_poller' && ($_COOKIE['graph_fixture_poller'] ?? '') !== 'never' ? 'done' : ''; }
function cacti_sizeof($value) { return is_countable($value) ? count($value) : 0; }
function cacti_session_close() {}
function cacti_validate_theme($theme) { return $theme; }
function sanitize_search_string($value) { return preg_replace('/[^A-Za-z0-9_-]/', '', (string) $value); }
function get_selected_theme() { return 'classic'; }
function __($text) { return $text; }
function db_fetch_cell_prepared($sql, $parameters) { return str_contains($sql, 'width') ? '400' : (str_contains($sql, 'height') ? '120' : '3'); }
function is_graph_allowed($graph, $actor) { return (int) $graph !== 9 && $actor === 42; }
function fixture_graph_media_bytes($format): string {
    return $format === 'svg+xml' ? '<svg xmlns="http://www.w3.org/2000/svg"><rect width="1" height="1"/></svg>' : "\x89PNG\r\n\x1a\n\0tail\r\n";
}
function fixture_graph_media_frame($format): string {
    $bytes = fixture_graph_media_bytes($format);
    return 'graph_left = 52' . "\n" . 'graph_width = 100' . "\n" . 'image = ' . strlen($bytes) . "\n" . $bytes;
}
function rrdtool_function_graph($id, $archive, $options, $unused, &$metadata, $actor) {
    file_put_contents(getenv('GRAPH_MEDIA_TRACE') . '-local', json_encode($options) . "\n", FILE_APPEND);
    if ($options['get_error'] ?? false) { echo (int) $id === 10 ? 'no image library' : 'unavailable'; return false; }
    if ($actor !== 42 || (int) $id === 9) return 'GRAPH ACCESS DENIED';
    if (in_array((int) $id, [8, 10], true)) return false;
    return ($options['graphv'] ?? false) ? fixture_graph_media_frame($options['image_format']) : fixture_graph_media_bytes($options['image_format']);
}
function call_remote_data_collector($poller, $url) {
    parse_str(parse_url($url, PHP_URL_QUERY), $query);
    file_put_contents(getenv('GRAPH_MEDIA_TRACE'), $url . "\n", FILE_APPEND);
    if (($query['effective_user'] ?? '') !== '42' || $poller !== 1) throw new LogicException('Missing collector identity.');
    return in_array($query['local_graph_id'], ['8', '10'], true) ? false : ['image' => fixture_graph_media_frame($query['image_format'])];
}
function rrdtool_create_error_image($text, ...$dimensions) {
    file_put_contents(getenv('GRAPH_MEDIA_TRACE') . '-errors', $text . "\n", FILE_APPEND);
    return $text === 'no image library' ? false : 'PNG error';
}
