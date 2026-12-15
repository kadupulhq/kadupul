<?php

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__, 2);
$scenario = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);
$directory = $argv[2];
foreach (array('include', 'lib') as $folder) {
    mkdir($directory . '/' . $folder);
}
mkdir($directory . '/include/themes/classic', 0700, true);
file_put_contents($directory . '/include/themes/classic/main.css', '');
$themes = array('classic' => 'Classic');
// Isolate authentication and unrelated page bootstraps. The controller and
// request/session, escaping and rendering libraries run unchanged.
foreach (array('include/auth.php', 'include/global_session.php', 'lib/html_tree.php', 'lib/html_graph.php', 'lib/api_tree.php', 'lib/graphs.php', 'lib/reports.php', 'lib/timespan_settings.php') as $file) {
    file_put_contents($directory . '/' . $file, '<?php');
}
// The test copies the exact controller, so a measured run can attribute the copy to graph_view.php.
$controller = $directory . '/graph_view.php';
require_once $root . '/include/vendor/autoload.php';
file_put_contents($directory . '/lib/graph_display.php', '<?php require ' . var_export($root . '/lib/graph_display.php', true) . ';');
// The forwarder hands the native session locale to the Symfony page.
define('CACTI_LOCALE', 'en-US');
require $root . '/include/global_constants.php';
require $root . '/lib/functions.php';
require $root . '/lib/html_utility.php';
require $root . '/lib/html.php';
require $root . '/lib/html_validate.php';
require $root . '/lib/html_form.php';
require $root . '/lib/headers_secure.php';
$_SERVER['SCRIPT_NAME'] = '/graph_view.php';
$_SERVER['REQUEST_URI'] = $scenario['uri'] ?? '/graph_view.php?action=list&page=1';
$_SESSION = array_merge(array('sess_user_id' => 1), $scenario['session'] ?? array());
$_GET = $_POST = $_REQUEST = array_merge(array('action' => 'list', 'header' => 'false'), $scenario['request']);
$_CACTI_REQUEST = array();
$config = array('base_path' => $directory, 'url_path' => '/', 'poller_id' => 1, 'is_web' => false, 'config_options_array' => array('log_validation' => '', 'num_rows_table' => 10, 'selected_theme' => 'classic', 'autocomplete_enabled' => '', 'hide_form_description' => 'off'));
// Match include/global_settings.php's Page Refresh default for tree rendering.
$settings_user = array('graphs' => array('page_refresh' => array('default' => '300')));
$no_session_write = array('graph_view.php');
// $_SESSION stands in for the session include/auth.php has already started, so messages need no new one.
$no_http_headers = true;
$item_rows = array(10 => '10', 20 => '20');
$graph_timespans = array(7 => 'Last <week>');
$alignment = array(REPORTS_ALIGN_CENTER => 'Middle & centered');
$graph_sources = array(1 => 'Graph Template', 2 => 'Data Query');
$db = new PDO('sqlite::memory:', null, null, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
$db->exec("CREATE TABLE reports(id INTEGER,user_id INTEGER,name TEXT);
    CREATE TABLE settings_user(user_id INTEGER,name TEXT,value TEXT);
    CREATE TABLE host(id INTEGER,site_id INTEGER,location TEXT,description TEXT,hostname TEXT,external_id TEXT);
    CREATE TABLE graph_local(id INTEGER,graph_template_id INTEGER);
    CREATE TABLE graph_templates_graph(local_graph_id INTEGER,title_cache TEXT);
    CREATE TABLE sites(id INTEGER,name TEXT);
    CREATE TABLE graph_tree_items(id INTEGER,parent INTEGER,graph_tree_id INTEGER,host_id INTEGER,site_id INTEGER,local_graph_id INTEGER,title TEXT);
    INSERT INTO host VALUES(1,2,'Lab','Device','example.test','asset-1');
    INSERT INTO graph_local VALUES(7,3);
    INSERT INTO graph_tree_items VALUES(1,0,4,0,0,0,'Root'),(2,1,4,1,2,7,'Child');");
if (!empty($scenario['with_reports'])) {
    $db->exec("INSERT INTO reports VALUES(1,1,'My report'),(2,2,'Other user')");
}
foreach ($scenario['settings'] ?? [] as $key => $value) {
    $db->prepare('INSERT INTO settings_user(user_id,name,value) VALUES(1,?,?)')->execute([$key, $value]);
}
function __($text, ...$arguments)
{
    return $arguments ? vsprintf($text, $arguments) : $text;
}
function __esc($text, ...$arguments)
{
    return html_escape(__($text, ...$arguments));
}
function set_default_graph_action() {}
function process_tree_settings() {}
function initialize_realtime_step_and_window() {}
function is_view_allowed($view)
{
    return !in_array($view, $GLOBALS['scenario']['denied_views'] ?? array(), true);
}
function is_realm_allowed($realm)
{
    return in_array($realm, $GLOBALS['scenario']['realms'] ?? array(), true);
}
function get_allowed_devices(...$arguments)
{
    return array();
}
function get_allowed_sites(...$arguments)
{
    return array();
}
function get_allowed_graph_templates(...$arguments)
{
    return array(array('id' => 3, 'name' => 'Template'));
}
function get_allowed_graphs($where, $order, $limit, &$total)
{
    $GLOBALS['trace']['graphs'][] = array($where, $order, $limit);
    $graphs = $GLOBALS['scenario']['graphs'] ?? array();
    $total = count($graphs);
    return $graphs;
}
// The graph, report and database libraries are isolated; these keep their contracts observable.
function get_graph_template_details($local_graph_id)
{
    return $GLOBALS['scenario']['template_details'][$local_graph_id];
}
function reports_add_graphs($report_id, $local_graph_id, $timespan, $align)
{
    $GLOBALS['trace']['reports'][] = array($report_id, $local_graph_id, $timespan, $align);
    return !in_array((int) $local_graph_id, $GLOBALS['scenario']['report_failures'] ?? array(), true);
}
function html_graph_validate_preview_request_vars()
{
    foreach (array('graphs' => 10, 'page' => 1, 'columns' => 2, 'thumbnails' => 'false', 'host_id' => -1, 'graph_template_id' => -1, 'rfilter' => '') as $name => $default) {
        if (!isset_request_var($name)) {
            set_request_var($name, $default);
        }
    }
}
function html_graph_preview_filter($page, $action)
{
    echo '<x-preview-filter page="' . html_escape($page) . '" action="' . html_escape($action) . '"></x-preview-filter>';
}
function array_to_sql_or($array, $field)
{
    return '(' . $field . ' IN (' . implode(',', array_map('intval', $array)) . '))';
}
function db_qstr_rlike($value)
{
    return 'RLIKE ' . db_qstr($value);
}
function db_execute_prepared($sql, $params = array())
{
    $GLOBALS['trace']['writes'][] = array($sql, $params);
    return true;
}
function api_plugin_hook($name, ...$arguments) {}
function api_plugin_hook_function($name, $value)
{
    return $value;
}
function db_qstr($value)
{
    return $GLOBALS['db']->quote((string) $value);
}
function db_close() {}
function api_tree_get_main($treeId, $parent)
{
    echo json_encode(array('tree_id' => (int) $treeId, 'parent' => (int) $parent), JSON_THROW_ON_ERROR);
}
function graph_view_native_query($sql, $params)
{
    $statement = $GLOBALS['db']->prepare($sql);
    $statement->execute($params);
    return $statement;
}
function db_fetch_assoc($sql)
{
    return graph_view_native_query($sql, array())->fetchAll(PDO::FETCH_ASSOC);
}
function db_fetch_assoc_prepared($sql, $params)
{
    return graph_view_native_query($sql, $params)->fetchAll(PDO::FETCH_ASSOC);
}
function db_fetch_cell_prepared($sql, $params)
{
    return graph_view_native_query($sql, $params)->fetchColumn();
}
function db_fetch_row_prepared($sql, $params)
{
    return graph_view_native_query($sql, $params)->fetch(PDO::FETCH_ASSOC);
}
function html_validate_tree_vars() {}
function get_allowed_ajax_hosts()
{
    echo json_encode(array(array('label' => 'Device', 'id' => 1)), JSON_THROW_ON_ERROR);
}
function db_table_exists($table)
{
    return $table === 'settings_user';
}
function grow_right_pane_tree($treeId, $leafId, $hostGroupData)
{
    $GLOBALS['trace']['panes'][] = array($treeId, $leafId, $hostGroupData);
    echo '<x-tree-pane>' . (int) $treeId . '</x-tree-pane>';
}
function is_tree_allowed($treeId, $userId = 0, $enabledOnly = false)
{
    $GLOBALS['tree_checks'][] = array($treeId, $userId, $enabledOnly);
    return $GLOBALS['scenario']['tree_allowed'] ?? false;
}
ob_start();
register_shutdown_function(function () {
    fwrite(STDOUT, json_encode(array('html' => ob_get_clean(), 'request' => $_REQUEST, 'session' => $_SESSION, 'tree_checks' => $GLOBALS['tree_checks'] ?? array(), 'trace' => $GLOBALS['trace'] ?? array()), JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT));
});
chdir($directory);
require $controller;

function get_allowed_management_devices(...$arguments)
{
    return get_allowed_devices(...$arguments);
}
