<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * Runs the shipped shared helpers with a recording database stand-in and
 * prints what they sent to it. The scenario name is the second argument.
 */

$root = $argv[1];
$scenario = $argv[2];
$queries = array();
$out = array();

function __($text, ...$args)
{
    return $args ? vsprintf($text, $args) : $text;
}
function __esc($text, ...$args)
{
    return __($text, ...$args);
}
function cacti_sizeof($value)
{
    return is_countable($value) ? count($value) : 0;
}
function sanitize_search_string($value)
{
    return preg_replace('/[^A-Za-z0-9_-]/', '', $value);
}
function array_rekey($array, $key, $value)
{
    $out = array();
    foreach ($array as $row) {
        $out[$row[$key]] = $row[$value];
    } return $out;
}
function cacti_log(...$args) {}
function get_rrdtool_version()
{
    return '1.8.0';
}
function cacti_version_compare(...$args)
{
    return false;
}
if ($scenario !== 'validate-json') {
    function cacti_debug_backtrace(...$args) {}
}
function db_qstr($value)
{
    return "'" . addslashes((string) $value) . "'";
}
function read_config_option($name, $force = false)
{
    return $GLOBALS['options'][$name] ?? '';
}
function read_user_setting($name, $default = false, $force = false, $user = 0)
{
    return $GLOBALS['user_settings'][$name] ?? '';
}
function db_fetch_assoc($sql, ...$args)
{
    $GLOBALS['queries'][] = $sql;
    return array();
}
function db_fetch_cell($sql, ...$args)
{
    $GLOBALS['queries'][] = $sql;
    return str_starts_with($sql, 'SELECT COUNT(DISTINCT id)') ? 1 : 0;
}
function db_fetch_row_prepared($sql, $params = array(), ...$args)
{
    if (preg_match('/FROM user_auth\s+WHERE id = \?/', $sql)) {
        return array('id' => 7, 'type' => 'user', 'name' => 'user', 'policy_graphs' => 2, 'policy_hosts' => 2, 'policy_graph_templates' => 2, 'policy_trees' => 2);
    }

    if (preg_match('/FROM host\s+WHERE id = \?/', $sql)) {
        return array(
            'id' => 3, 'poller_id' => 1, 'availability_method' => AVAIL_SNMP, 'disabled' => '', 'hostname' => 'edge.example',
            'snmp_community' => 'public', 'snmp_version' => 2, 'snmp_username' => '', 'snmp_password' => '', 'snmp_auth_protocol' => '',
            'snmp_priv_passphrase' => '', 'snmp_priv_protocol' => '', 'snmp_context' => '', 'snmp_engine_id' => '', 'snmp_port' => 161,
            'snmp_timeout' => 500, 'ping_retries' => 1, 'max_oids' => 10,
        );
    }

    if (preg_match('/FROM graph_tree_items\s+WHERE id = \?/', $sql)) {
        return array('id' => 3, 'graph_tree_id' => '1<b>', 'title' => 'Leaf', 'host_id' => 9, 'site_id' => 0, 'host_grouping_type' => 1, 'parent' => 0);
    }
    if (preg_match('/FROM graph_templates_graph\s+WHERE graph_template_id/', $sql)) {
        return array('t_title' => 'on', 't_height' => '');
    }
    if (preg_match('/FROM data_template_data\s+WHERE data_template_id/', $sql)) {
        return array('t_name' => 'on', 't_rrd_step' => '');
    }
    if (preg_match('/FROM data_template_rrd\s+WHERE id/', $sql)) {
        return array('t_data_source_name' => 'on', 't_rrd_maximum' => '');
    }
    if (str_contains($sql, 'FROM graph_templates AS gt')) {
        return array('graph_template_name' => 'Template');
    }

    return array();
}
function db_fetch_cell_prepared($sql, $params = array(), ...$args)
{
    if (str_contains($sql, 'FROM snmp_query')) {
        return 'Interfaces';
    }
    // The form offers a graph item field only when the template has an input for it.
    if (str_contains($sql, 'FROM graph_template_input AS gti')) {
        return $params[2] === 'color_id' ? 1 : 0;
    }
    if (preg_match('/SELECT id FROM user_auth\b/', $sql)) {
        return 7;
    }
    if (str_contains($sql, 'SELECT policy_')) {
        return 2;
    }

    return 0;
}
function db_fetch_assoc_prepared($sql, $params = array(), ...$args)
{
    $GLOBALS['prepared'][] = array($sql, $params);
    if (str_contains($sql, 'INNER JOIN snmp_query AS sq')) {
        return array(array('id' => '4', 'name' => 'Interfaces'));
    }

    return array();
}
function db_execute_prepared(...$args)
{
    return true;
}
function db_execute($sql, ...$args)
{
    $GLOBALS['queries'][] = $sql;
    return true;
}

function cacti_snmp_session(...$args)
{
    if ($GLOBALS['ping_case'] === 'session') {
        $GLOBALS['snmp_error'] = '<b>session</b>';
        return false;
    }

    return $GLOBALS['session'];
}
function cacti_snmp_session_get($session, $oid)
{
    $case = $GLOBALS['ping_case'];
    if ($oid === '.1.3.6.1.2.1.1.1.0') {
        if ($case === 'system') {
            $GLOBALS['snmp_error'] = '<b>system</b>';
            return false;
        }

        return $case === 'host' ? '' : 'Linux';
    }
    if ($oid === '.1.3.6.1.6.3.10.2.1.3.0') {
        if ($case === 'host') {
            $GLOBALS['snmp_error'] = '<b>host</b>';
            return '';
        }

        return '100';
    }

    return '<i>' . $oid . '</i>';
}

$user_settings = array('treeview_graphs_per_page' => '10', 'num_columns_tree' => '2');
$options = array('auth_method' => 1, 'graph_auth_method' => 1);
$_REQUEST = array();
$_SESSION = array('sess_user_id' => 7);
$config = array('base_path' => $root, 'poller_id' => 1, 'url_path' => '/');

require $root . '/include/global_constants.php';
require $root . '/lib/auth.php';
require $root . '/tests/Helpers/PhpSource.php';
// Small request helpers of lib/functions.php, which cannot be loaded whole without its settings tables.
$functions_source = (string) file_get_contents($root . '/lib/functions.php');
foreach (array('is_urlencoded', 'check_changed', 'get_current_page', 'sanitize_uri') as $name) {
    eval(test_php_function_source($functions_source, $name));
}
require $root . '/lib/html_utility.php';
require $root . '/lib/html.php';

$filter = 'a.x = 1 OR b.y = 2';

if ($scenario === 'allowed') {
    $total = 0;
    get_allowed_graphs($filter, '', '', $total, 7);
    get_allowed_aggregate_graphs($filter, '', '', $total, 7);
    get_allowed_graph_templates($filter, '', '', $total, 7);
    get_allowed_devices($filter, '', '', $total, 7);
    get_allowed_sites($filter, '', '', $total, 7);
    get_allowed_site_devices(0, $filter, '', '', $total, 7);
    get_allowed_trees(false, false, $filter, '', '', $total, 7);
    get_allowed_branches($filter, '', '', $total, 7);

    // Without authentication the tree and branch queries take their own path.
    $options['auth_method'] = 0;
    get_allowed_trees(false, false, $filter, '', '', $total, -1);
    get_allowed_branches($filter, '', '', $total, -1);

    $_REQUEST = array('term' => 'cpu');
    // The helper prints its own JSON response; only the query it built matters here.
    ob_start();
    get_allowed_ajax_graph_items(true, 'dl.id > 0');
    ob_end_clean();
}

if ($scenario === 'identifiers') {
    require $root . '/lib/api_automation_tools.php';
    require $root . '/lib/api_data_source.php';

    // A forged field name and query id reach the cache lookup as bound values.
    $GLOBALS['prepared'] = array();
    getSNMPValues(5, "x' OR '1'='1", '9 OR 1=1');
    getSNMPValues(5, 'ifIndex');
    api_data_source_disable_multi(array('5', '7; DROP TABLE host', 'x'), false);
    $out['prepared'] = $GLOBALS['prepared'];
}

if ($scenario === 'device-ping') {
    eval(test_php_function_source(file_get_contents($root . '/lib/snmp.php'), 'cacti_snmp_select_uptime'));
    require $root . '/lib/api_device.php';
    $snmp_error = '';
    $session = new class {
        public function close() {}
    };
    // Each case names the call at which the device fails and what it reports.
    foreach (array('session', 'system', 'host', 'complete') as $case) {
        $GLOBALS['ping_case'] = $case;
        ob_start();
        api_device_ping_device(3);
        $out[$case] = ob_get_clean();
    }
}

if ($scenario === 'html') {
    $out['short'] = html_split_string('<b>short</b>');
    $out['long'] = html_split_string(str_repeat('word ', 30) . '<i>x</i>', 40);
}

if ($scenario === 'validate-json') {
    require $root . '/lib/html_validate.php';
    function get_client_addr()
    {
        return '192.0.2.10';
    }
    function cacti_redact_value($name, $value)
    {
        return $name === 'login_password' ? '[REDACTED]' : $value;
    }
    function cacti_redact_sensitive($values)
    {
        return array_map(fn($value) => $value === 'do-not-log' ? '[REDACTED]' : $value, $values);
    }
    // The entry the shipped code logs is the evidence; the response repeats the value to its own sender.
    function cacti_debug_backtrace($entry, $html = false)
    {
        $GLOBALS['logged'] = $entry;
    }
    function bottom_footer() {}
    $_REQUEST = array('json' => '1', 'login_username' => 'admin', 'login_password' => 'do-not-log');
    ob_start();
    register_shutdown_function(static function () {
        $response = ob_get_clean();
        echo json_encode(array('queries' => array(), 'out' => array('logged' => $GLOBALS['logged'] ?? '', 'response' => $response)));
    });
    die_html_input_error('login_password', 'do-not-log');
}

if ($scenario === 'report-branches') {
    $alignment = array();
    $attach_types = array();
    $reports_interval = array();
    function db_table_exists($table, ...$args)
    {
        return false;
    }
    function input_validate_input_number(...$args) {}
    function form_input_validate($value, ...$args)
    {
        return $value;
    }
    function raise_message(...$args) {}
    function is_error_message()
    {
        return false;
    }
    require $root . '/lib/reports.php';
    require $root . '/lib/html_reports.php';

    // A tree id that is not a plain integer is cast before it joins the filter.
    $out['select'] = reports_get_branch_select('5 OR 1=1');
}

if ($scenario === 'new-graphs-return') {
    // Only the form helpers: the library's own save is replaced by the stub below.
    foreach (array('html_graph_new_graphs', 'html_graph_custom_data') as $name) {
        eval(test_php_function_source(file_get_contents($root . '/lib/html_graph.php'), $name));
    }
    function top_header() {}
    function bottom_footer() {}
    function form_hidden_box(...$args) {}
    function input_validate_input_number(...$args) {}
    function graph_template_has_override($id)
    {
        return false;
    }
    function draw_nontemplated_fields_graph(...$args)
    {
        return 1;
    }
    function draw_nontemplated_fields_graph_item(...$args)
    {
        return 1;
    }
    function draw_nontemplated_fields_data_source(...$args)
    {
        return 1;
    }
    function draw_nontemplated_fields_data_source_item(...$args)
    {
        return 1;
    }
    function draw_nontemplated_fields_custom_data(...$args)
    {
        return 1;
    }
    function form_save_button($return)
    {
        $GLOBALS['saved'][] = $return;
    }
    function host_new_graphs_save(...$args) {}
    $saved = array();
    foreach (array('', 'graphs.php', 'https://evil.example/') as $returnto) {
        $_REQUEST = array('returnto' => $returnto);
        $_CACTI_REQUEST = array();
        unset($_SESSION['sess_grn_returnto']);
        ob_start();
        html_graph_new_graphs('graphs_new.php', 5, 0, array('cg' => array(7 => array())));
        ob_end_clean();
    }
    $out = array('saved' => $saved);
}

if ($scenario === 'tree') {
    // The page functions include their library files by path; the real
    // html_utility.php is already loaded, and the data query lookups are stand-ins.
    $library = sys_get_temp_dir() . '/shared-helper-binding-' . bin2hex(random_bytes(6));
    mkdir($library, 0700);
    file_put_contents($library . '/data_query.php', '<?php');
    file_put_contents($library . '/html_utility.php', '<?php');
    // The option arrays that include/global_arrays.php builds from the settings tables.
    file_put_contents($library . '/global_arrays.php', '<?php $graphs_per_page = array(10 => 10); $graph_timeshifts = array(1 => "30 Minutes"); $graph_timespans = array(1 => "Last Day"); $realtime_window = array(60 => "1 Minute"); $realtime_refresh = array(10 => "10 Seconds");');
    $config['include_path'] = $library;
    register_shutdown_function(static function () use ($library) {
        unlink($library . '/data_query.php');
        unlink($library . '/html_utility.php');
        unlink($library . '/global_arrays.php');
        rmdir($library);
    });
    $config['library_path'] = $library;
    $config['url_path'] = '/';
    require $root . '/lib/html_tree.php';
    class CactiSecureHeaders
    {
        public static function getNonceAttribute()
        {
            return '';
        }
    }
    function get_formatted_data_query_indexes($host_id, $query_id)
    {
        return array('a b&c' => 'eth0');
    }
    function get_formatted_data_query_index($host_id, $query_id, $index)
    {
        return '<b>eth0</b>';
    }
    function api_tree_get_item_type($leaf_id)
    {
        return 'header';
    }
    function api_plugin_hook_function($hook, $args = null)
    {
        return $args;
    }
    function draw_navigation_text()
    {
        return '<b>nav</b>';
    }
    $options['auth_method'] = 0;

    $branch = create_data_query_branch(array('id' => 3, 'host_id' => 9), 2, -1);
    $out['branch'] = implode('', $branch);

    $_REQUEST = array('hyper' => 'true', 'node' => 'tbranch-3', 'site_id' => 0);
    ob_start();
    grow_dhtml_trees();
    $out['trees'] = ob_get_clean();

    $_SESSION += array('sess_current_date1' => '"><b>d1</b>', 'sess_current_date2' => "'><i>d2</i>", 'sess_current_timespan' => 0, 'sess_current_timeshift' => 1, 'sess_realtime_window' => 0, 'sess_realtime_dsstep' => 0);
    $_REQUEST = array('graph_template_id' => '-1', 'columns' => '2', 'graphs' => '10', 'page' => '1');
    ob_start();
    grow_right_pane_tree(1, 0, 'dqi:4:7');
    $out['pane'] = ob_get_clean();
}

if ($scenario === 'create-save') {
    $options['auth_method'] = 0;
    function input_validate_input_number(...$args) {}
    function debug_log_insert(...$args) {}
    function get_best_data_query_index_type(...$args)
    {
        return 'ifIndex';
    }
    function decode_data_query_index($index, ...$args)
    {
        return $index;
    }
    function test_data_sources($graph_template_id, $host_id, $snmp_query_id = 0, $snmp_index = '', $values = array())
    {
        $GLOBALS['offered'][] = $values;

        return false;
    }
    require $root . '/lib/template.php';

    $sections = array(
        'graph_template' => array('title' => 'Kept', 'height' => '999', 'x`=1' => 'forged'),
        'graph_template_item' => array(3 => array('color_id' => '5', 'text_format' => 'forged', 'x`=1' => 'forged'), 4 => 'not-an-array'),
        'data_template' => array(4 => array('name' => 'Kept', 'rrd_step' => '1')),
        'data_template_item' => array(5 => array('data_source_name' => 'ds', 'rrd_maximum' => '9')),
        'custom_data' => array(4 => array(8 => 'value')),
        'unknown' => array('a' => 1),
        'scalar' => 'text',
    );
    $offered = array();
    $out['direct'] = create_save_graph_form_values(7, $sections);
    $out['not_array'] = create_save_graph_form_values(7, 'text');
    create_save_graph(0, 'cg', 7, array(), array('cg' => array(7 => $sections)));
    $out['offered'] = $offered;
    // The data query form path filters the same sections before the graphs are created.
    create_save_graph(9, 'sg', 4, array(12 => array('a' => true)), array('sg' => array(4 => array(12 => $sections), 5 => 'text')));
    $out['sg_calls'] = count($offered);
}

echo json_encode(array('queries' => $queries, 'out' => $out), JSON_THROW_ON_ERROR);
