<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

// Real controller, validator, HTML and SQL. Bootstrap, permission dropdown
// visibility, translation, CSRF tokens and total-count caching are isolated boundaries;
// The debug_purge_policy opt-in executes full persisted authorization policy.
// HTTP authentication and installed CSRF admission remain explicit ports.
if (PHP_SAPI !== 'cli' && !defined('UTILITY_NATIVE_HTTP_PORT')) {
    exit(1);
}
$root = dirname(__DIR__, 2);
// Match the application's actual Composer bootstrap for semantic icons.
require_once $root . '/include/vendor/autoload.php';
$encodedScenario = $argv[1];
if ($encodedScenario === '--scenario-stdin') {
    if (PHP_SAPI !== 'cli') {
        throw new RuntimeException('Fixture standard-input scenarios require CLI.');
    }
    // Bound the owned fixture protocol without placing a large request in argv.
    $encodedScenario = stream_get_contents(STDIN, 1048577);
    if ($encodedScenario === false || strlen($encodedScenario) > 1048576) {
        throw new RuntimeException('Fixture scenario input is unavailable or oversized.');
    }
    $argv[1] = $encodedScenario; // Preserve exact original coverage scenario binding.
}
$scenario = json_decode($encodedScenario, true, 512, JSON_THROW_ON_ERROR);
if (isset($scenario['utility_policy'])) $scenario['debug_purge_policy'] = $scenario['utility_policy'];
$managerView = $scenario['view'] === 'manager';
$debugView = in_array($scenario['view'], array('debug', 'debug-icons'), true);
$cleanerView = $scenario['view'] === 'cleaner';
$directory = $argv[2];
mkdir($directory . '/include', 0700, true);
file_put_contents($directory . '/include/auth.php', '<?php');
symlink($root . '/lib', $directory . '/lib');
chdir($directory);
$_SERVER['PHP_SELF'] = $managerView ? 'managers.php' : ($debugView ? 'data_debug.php' : ($cleanerView ? 'rrdcleaner.php' : 'utilities.php'));
$_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'];
$_SERVER['REQUEST_METHOD'] = $scenario['method'] ?? 'GET';
$_SERVER['REQUEST_URI'] = '/' . $_SERVER['PHP_SELF'] . '?' . http_build_query($scenario['request']);
if (isset($scenario['csrf_valid'])) {
    $_POST['__csrf_magic'] = 'isolated-csrf-boundary';
}
function csrf_check($fatal)
{
    // Explicit admission boundary; no installed CSRF authentication claim.
    return $GLOBALS['scenario']['csrf_valid'] ?? false;
}
session_start();
$_SESSION = array_merge(array('sess_user_id' => 99, 'sentinel' => 'preserved'), $scenario['session'] ?? array());
$config = array('base_path' => $root, 'poller_id' => 1, 'connection' => 'online', 'url_path' => '/', 'is_web' => false, 'cacti_version' => 'native', 'cacti_server_os' => 'unix', 'config_options_array' => array('num_rows_table' => 2, 'selected_theme' => 'classic', 'autocomplete_enabled' => '', 'path_cactilog' => $directory . '/cacti.log', 'path_stderrlog' => $directory . '/stderr.log', 'max_display_rows' => 2, 'log_refresh_interval' => 300, 'guest_user' => 0, 'auth_method' => 0));
$no_session_write = array('utilities.php', 'managers.php');
$messages = array();
$themes = array('classic' => 'Classic');
$item_rows = $scenario['choices'] ?? array(1 => 'One', 2 => 'Two & more', 10 => 'Ten');
$auth_realms = array(0 => 'Local & trusted');
$poller_actions = array(0 => 'SNMP', 1 => 'Script', 2 => 'Script Server');
$_REQUEST = array_merge(array('action' => 'native_fixture', 'header' => 'false'), $scenario['request']);
if ($managerView || $debugView || $cleanerView) {
    $_REQUEST['action'] = $scenario['request']['action'] ?? '';
    $config['config_options_array']['auth_cache_enabled'] = '';
    $config['config_options_array']['user_auto_logout_time'] = 0;
}
$log_tail_lines = array(-1 => 'Default', 2 => 'Two', 10 => 'Ten');
$page_refresh_interval = array(60 => 'One minute', 300 => 'Five minutes');
file_put_contents($directory . '/cacti.log', "STATS Device[1] DS[101] Alpha & <script>\nWARN Beta\nERROR Gamma\nDEBUG Delta\nPlain Fifth\n");
file_put_contents($directory . '/cacti.log-20260930', "WARN Archived\n");
file_put_contents($directory . '/stderr.log', "ERROR Stderr\n");
$logBefore = hash_file('sha256', $directory . '/cacti.log');
$boost = $scenario['view'] === 'boost';
if ($boost) {
    $db = new PDO(getenv('KADUPUL_TEST_MYSQL_DSN'), getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root', getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false));
    $ownedDatabase = 'utility_boost_' . bin2hex(random_bytes(8));
    $db->exec('CREATE DATABASE `' . $ownedDatabase . '`');
    $db->exec('USE `' . $ownedDatabase . '`');
    register_shutdown_function(static function () use ($db, $ownedDatabase) {
        $db->exec('DROP DATABASE `' . $ownedDatabase . '`');
    });
    $database_hostname = 'native-fixture';
    $database_port = 3306;
    $database_default = $ownedDatabase;
    $database_sessions = array('native-fixture:3306:' . $ownedDatabase => $db);
} else {
    $db = new \Pdo\Sqlite('sqlite::memory:', null, null, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
    if ($managerView) {
        // SQLite dialect boundary for the unchanged production hostname sort.
        // Like MySQL, invalid IPv4 names yield NULL; the SQL still orders names.
        $db->createFunction('INET_ATON', static function ($value) {
            return filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false ? (int) sprintf('%u', ip2long($value)) : null;
        }, 1);
    }
}
$db->exec("CREATE TABLE settings_user(user_id INTEGER, name TEXT, value TEXT);
INSERT INTO settings_user VALUES(99, 'selected_theme', 'classic');
CREATE TABLE user_auth(id INTEGER, username TEXT, full_name TEXT, realm INTEGER);
CREATE TABLE user_log(user_id INTEGER, username TEXT, time TEXT, result INTEGER, ip TEXT);
INSERT INTO user_auth VALUES(1, 'Alpha & <script>', 'A & <script>', 0),(2, 'Beta', 'B', 9);
INSERT INTO user_log VALUES(1, 'Alpha & <script>', '2026-09-01', 0, '192.0.2.1'),(1, 'Alpha & <script>', '2026-09-02', 1, '192.0.2.2'),(2, 'Beta', '2026-09-03', 2, '192.0.2.3'),(99, 'Removed', '2026-09-04', 3, '192.0.2.4');
CREATE TABLE host(id INTEGER, description TEXT, disabled TEXT);
CREATE TABLE snmp_query(id INTEGER, name TEXT);
CREATE TABLE host_snmp_cache(host_id INTEGER, snmp_query_id INTEGER, snmp_index TEXT, field_name TEXT, field_value TEXT, oid TEXT);
INSERT INTO host VALUES(1, 'Alpha & <script>', ''),(2, 'Beta', 'on');
INSERT INTO snmp_query VALUES(10, 'Query & <script>'),(20, 'Other query');
INSERT INTO host_snmp_cache VALUES(1,10,'index-only','Field & <script>','Value & <script>','OID-alpha'),(1,10,'second','Other','Second','OID-second'),(2,20,'foreign','Other','Foreign','OID-foreign');
CREATE TABLE data_template(id INTEGER, name TEXT);
CREATE TABLE data_local(id INTEGER, host_id INTEGER, data_template_id INTEGER);
CREATE TABLE data_template_data(local_data_id INTEGER, data_template_id INTEGER, name_cache TEXT, active TEXT);
CREATE TABLE poller_item(local_data_id INTEGER, host_id INTEGER, action INTEGER, hostname TEXT, arg1 TEXT, rrd_path TEXT, snmp_version INTEGER, snmp_community TEXT, snmp_username TEXT);
INSERT INTO data_template VALUES(10,'Template & <script>'),(20,'Other template');
INSERT INTO data_local VALUES(101,1,10),(102,1,10),(103,2,20),(104,2,0);
INSERT INTO data_template_data VALUES(101,10,'Alpha DS & <script>','on'),(102,10,'Beta DS','on'),(103,20,'Gamma DS',''),(104,0,'Delta DS','on');
INSERT INTO poller_item VALUES(101,1,0,'alpha','OID & <script>','/a & <script>.rrd',2,'public & <script>',''),(102,1,0,'alpha','OID-v3','/b.rrd',3,'','v3 & <script>'),(103,2,1,'beta','script & <script>','/c.rrd',0,'',''),(104,2,2,'beta','server & <script>','/d.rrd',0,'','');");
if ($scenario['non_device'] ?? false) {
    $db->exec("INSERT INTO data_template VALUES(30,'Non-device template');
INSERT INTO data_local VALUES(105,0,30);
INSERT INTO data_template_data VALUES(105,30,'Non-device DS','on');
INSERT INTO poller_item VALUES(105,0,1,'none','non-device script','/none.rrd',0,'','');");
}
if ($scenario['same_name_realms'] ?? false) {
    $db->exec("INSERT INTO user_auth VALUES(3, 'Shared Name', 'Original Account', 0),(4, 'Shared Name', 'Foreign Account', 9);
INSERT INTO user_log VALUES(3, 'Shared Name', '2026-09-05', 1, '192.0.2.5'),(3, 'Shared Name', '2026-09-06', 1, '192.0.2.6'),(4, 'Shared Name', '2026-09-07', 1, '192.0.2.7');");
}
if ($scenario['mismatched_log_principals'] ?? false) {
    $db->exec("INSERT INTO user_log VALUES(1, 'Shared Name', '2026-09-08', 1, '192.0.2.8'),(2, 'Alpha & <script>', '2026-09-09', 2, '192.0.2.9'),(1, 'Beta', '2026-09-10', 0, '192.0.2.10');");
}
$db->exec("CREATE TABLE snmpagent_cache(oid TEXT, name TEXT, mib TEXT, `max-access` TEXT, kind TEXT, value TEXT, description TEXT);
CREATE TABLE snmpagent_managers(id INTEGER, hostname TEXT);
CREATE TABLE snmpagent_notifications_log(id INTEGER, manager_id INTEGER, notification TEXT, mib TEXT, severity INTEGER, time INTEGER, varbinds TEXT);
INSERT INTO snmpagent_cache VALUES('1.1','Name & <script>','MIB-A','read-only','Scalar','Value & <script>','Description & <script>'),('1.2','Other','MIB-A','read-write','Column Data','Second',''),('1.3','Foreign','MIB-B','not-accessible','Table','unused','');
INSERT INTO snmpagent_managers VALUES(1,'Receiver & <script>'),(2,'Foreign receiver');
INSERT INTO snmpagent_notifications_log VALUES(1,1,'Name & <script>','MIB-A',1,100,'Bind & <script>'),(2,1,'Other','MIB-A',3,200,'Second'),(3,2,'Foreign','MIB-B',4,300,'Foreign');");
if ($managerView) {
    $db->exec("INSERT INTO settings_user VALUES(99,'user_auto_logout_time','0');");
    $db->exec("ALTER TABLE snmpagent_managers ADD COLUMN description TEXT;
ALTER TABLE snmpagent_managers ADD COLUMN disabled TEXT;
UPDATE snmpagent_managers SET hostname='192.0.2.10', description='Receiver Alpha & <script>', disabled='' WHERE id=1;
UPDATE snmpagent_managers SET hostname='192.0.2.2', description='Receiver Beta', disabled='on' WHERE id=2;
INSERT INTO snmpagent_managers VALUES(3,'192.0.2.30','Receiver Gamma','');
CREATE TABLE snmpagent_managers_notifications(manager_id INTEGER, notification TEXT, disabled TEXT DEFAULT '', mib TEXT, PRIMARY KEY(manager_id,notification,mib));
UPDATE snmpagent_cache SET kind='Notification';
INSERT INTO snmpagent_managers_notifications VALUES(1,'Name & <script>','','MIB-A'),(1,'Other','on','MIB-A'),(2,'Foreign','','MIB-B');");
    if ($scenario['hostname_markup'] ?? false) {
        $db->exec("UPDATE snmpagent_managers SET hostname='Receiver & <script>' WHERE id=1;");
    }
}
$tables = array('user_auth', 'user_log', 'host', 'snmp_query', 'host_snmp_cache', 'data_template', 'data_local', 'data_template_data', 'poller_item', 'settings_user', 'snmpagent_cache', 'snmpagent_managers', 'snmpagent_notifications_log');
if ($debugView || $cleanerView || isset($scenario['utility_policy'])) {
    require __DIR__ . '/data-debug-records.php';
}
if ($managerView) {
    $tables[] = 'snmpagent_managers_notifications';
}
if ($boost) {
    $db->exec("CREATE TABLE settings(name VARCHAR(100) PRIMARY KEY, value TEXT);
CREATE TABLE poller_output_boost(local_data_id INTEGER, output VARCHAR(100)) ENGINE=InnoDB;
CREATE TABLE poller_output_boost_local_data_ids(local_data_id INTEGER, process_handler INTEGER);
CREATE TABLE processes(tasktype VARCHAR(20), taskname VARCHAR(20), taskid INTEGER, started DATETIME);
INSERT INTO poller_output_boost VALUES(101,'one'),(102,'two');
INSERT INTO poller_output_boost_local_data_ids VALUES(101,1);
INSERT INTO processes VALUES('boost','child',1,NOW()),('other','child',2,NOW());");
    mkdir($directory . '/images');
    file_put_contents($directory . '/images/one.png', 'abc');
    file_put_contents($directory . '/images/two.JPG', 'defgh');
    file_put_contents($directory . '/images/ignored.txt', 'not an image');
    $boostSettings = array('boost_last_run_time' => 1700000000, 'boost_next_run_time' => 1700000300, 'boost_last_end_time' => 1700000090, 'boost_rrd_update_enable' => 'on', 'boost_png_cache_enable' => 'on', 'boost_rrd_update_max_records' => 1000, 'boost_rrd_update_max_runtime' => 60, 'boost_rrd_update_interval' => 5, 'boost_peak_memory' => 2097152, 'stats_detail_boost' => 'Rows:10 Time:2 GetRows:3 ResultsCycle:4 FileAndTemplate:5 LastUpdate:6 RRDUpdate:7 Delete:8', 'boost_poller_status' => $scenario['status'], 'stats_boost' => 'Runtime:90 RRDs:2', 'boost_png_cache_directory' => $directory . '/images', 'boost_max_output_length' => time() . ':8', 'boost_poller_mem_limit' => -1, 'boost_parallel' => 2, 'stats_boost_1' => 'Runtime:7 Other:0 RRDs:9', 'stats_boost_2' => '');
    if (!empty($scenario['empty'])) {
        $boostSettings['stats_detail_boost'] = '';
        $boostSettings['stats_boost'] = '';
        $boostSettings['boost_png_cache_directory'] = $directory . '/missing';
        $boostSettings['boost_png_cache_enable'] = '';
    }
    $insertSetting = $db->prepare('INSERT INTO settings VALUES(?,?)');
    foreach ($boostSettings as $name => $value) {
        $insertSetting->execute(array($name, $value));
    }
    $boost_utilities_interval = array(30 => 'Thirty seconds', 60 => 'One minute');
    $boost_refresh_interval = array(5 => 'Five minutes');
    $boost_max_runtime = array(60 => 'One hour');
    $tables = array_merge($tables, array('settings', 'poller_output_boost', 'poller_output_boost_local_data_ids', 'processes'));
}
if (isset($scenario['debug_purge_policy'])) {
    require __DIR__ . '/debug-purge-policy.php';
}
if ($debugView && isset($scenario['debug_purge_policy']) && $_SERVER['REQUEST_METHOD'] === 'POST') $_POST = array_merge($_POST ?? [], $_REQUEST);
$before = array();
foreach ($tables as $table) {
    $before[$table] = $db->query('SELECT * FROM ' . $table)->fetchAll(PDO::FETCH_ASSOC);
}
$queries = array();
function db_fetch_assoc_prepared($sql, $params = array())
{
    $GLOBALS['queries'][] = array($sql, $params);
    if ($GLOBALS['cleanerView']) {
        // MySQL resolves this ordering to the selected rc.name; SQLite treats
        // its quoted identifier as ambiguous with the joined template name.
        $sql = str_replace('ORDER BY `name`', 'ORDER BY rc.name', $sql);
    }
    if (str_starts_with($sql, 'SELECT id FROM data_local WHERE id IN (')) {
        if ($GLOBALS['scenario']['debug_policy_failure'] ?? false) throw new RuntimeException('Owned policy read failure');
        if (($GLOBALS['scenario']['debug_policy_revocation'] ?? false) && empty($GLOBALS['debug_revoked'])) {
            $GLOBALS['debug_revoked'] = true;
            $q = $GLOBALS['db']->prepare($sql);
            $q->execute($params);
            $rows = $q->fetchAll(PDO::FETCH_ASSOC);
            $GLOBALS['db']->exec('UPDATE user_auth SET reset_perms=1 WHERE id=99; DELETE FROM user_auth_perms WHERE user_id=99');
            return $rows;
        }
    }
    $q = $GLOBALS['db']->prepare($sql);
    $q->execute($params);
    $rows = $q->fetchAll(PDO::FETCH_ASSOC);
    if (str_contains($sql, 'SELECT h1.*')) {
        $fromPolicyHelper = in_array('utilities_allowed_host_sql', array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true);
        $GLOBALS[$fromPolicyHelper ? 'policy_host_hydration' : 'presentation_host_hydration'][] = count($rows);
    }
    return $rows;
}
function db_fetch_row_prepared($sql, $params = array())
{
    return db_fetch_assoc_prepared($sql, $params)[0] ?? array();
}
function db_fetch_row($sql)
{
    if ($GLOBALS['cleanerView'] && $sql === "SHOW TABLE STATUS LIKE 'data_source_purge_temp'") {
        // SQLite exposes no MySQL Update_time. Confirm the real owned table,
        // then represent the supported MySQL NULL metadata outcome explicitly.
        $exists = db_fetch_cell_prepared("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name=?", array('data_source_purge_temp'));
        return $exists ? array('Update_time' => null) : array();
    }
    return db_fetch_row_prepared($sql);
}
function db_table_exists($table)
{
    if ($GLOBALS['managerView'] || $GLOBALS['debugView'] || $GLOBALS['cleanerView'] || isset($GLOBALS['scenario']['utility_policy'])) {
        return (bool) db_fetch_cell_prepared("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name=?", array($table));
    }
    return (bool) db_fetch_cell_prepared('SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA=SCHEMA() AND TABLE_NAME=?', array($table));
}
function db_execute($sql)
{
    $GLOBALS['queries'][] = array($sql, array());
    if ($GLOBALS['debugView'] && str_starts_with($sql, 'DELETE dd')) {
        // SQLite dialect only: preserve the actual join and filter predicate.
        $sql = 'DELETE FROM data_debug WHERE datasource IN (SELECT dl.id ' . substr($sql, strpos($sql, 'FROM data_debug AS dd')) . ')';
    }
    return $GLOBALS['db']->exec($sql) !== false;
}
function db_execute_prepared($sql, $params = array())
{
    $GLOBALS['queries'][] = array($sql, $params);
    if ($GLOBALS['managerView']) {
        $sql = str_replace('INSERT IGNORE INTO', 'INSERT OR IGNORE INTO', $sql);
    }
    if ($GLOBALS['managerView'] && str_starts_with($sql, 'DELETE FROM snmpagent_managers_notifications')) {
        $sql = preg_replace('/\s+LIMIT 1$/', '', $sql);
    }
    $q = $GLOBALS['db']->prepare($sql);
    return $q->execute($params);
}
function db_fetch_assoc($sql)
{
    return db_fetch_assoc_prepared($sql);
}
function db_fetch_cell_prepared($sql, $params = array())
{
    $GLOBALS['queries'][] = array($sql, $params);
    $q = $GLOBALS['db']->prepare($sql);
    $q->execute($params);
    $value = $q->fetchColumn();
    if (str_contains($sql, 'SELECT COUNT(*)') && str_contains($sql, 'FROM host_snmp_cache')) {
        $GLOBALS['snmp_counts'][] = (int) $value;
    }
    if (str_contains($sql, 'SELECT COUNT(*)') && str_contains($sql, 'FROM data_local AS dl')) $GLOBALS['debug_counts'][] = (int) $value;
    if (str_contains($sql, 'SELECT COUNT(*)') && (str_contains($sql, 'FROM host_snmp_cache') || str_contains($sql, 'FROM poller_item'))) $GLOBALS['utility_policy_counts'][] = (int) $value;
    return $value;
}
function db_fetch_cell($sql)
{
    return db_fetch_cell_prepared($sql);
}
function db_qstr($value)
{
    return $GLOBALS['db']->quote($value);
}
if (!isset($scenario['debug_purge_policy'])) {
    function get_total_row_data($user, $sql, $params)
    {
        $GLOBALS['total_rows'][] = (int) db_fetch_cell_prepared($sql, $params);
        return end($GLOBALS['total_rows']);
    }
}

if (!isset($scenario['debug_purge_policy'])) {
    function get_allowed_sites($where)
    {
        return db_fetch_assoc('SELECT * FROM sites ORDER BY name');
    }
}

function db_qstr_rlike($value)
{
    // SQLite REGEXP has the same predicate role; this is a dialect boundary.
    return 'REGEXP ' . db_qstr($value);
}
if (!isset($scenario['debug_purge_policy'])) {
    function get_allowed_devices($where)
    {
        $scope = '';
        if (array_key_exists('allowed_devices', $GLOBALS['scenario'])) {
            $ids = array_map('intval', $GLOBALS['scenario']['allowed_devices']);
            $scope = ' WHERE ' . ($ids === array() ? '1=0' : 'id IN (' . implode(',', $ids) . ')');
        }
        return db_fetch_assoc('SELECT * FROM host' . $scope . ' ORDER BY description');
    }
}

// Keep selected-device checks consistent with this renderer fixture's isolated
// permission list. Production authorization is verified in the auth suites.
if (!isset($scenario['debug_purge_policy'])) {
    function is_device_allowed($device_id)
    {
        foreach (get_allowed_management_devices('') as $device) {
            if ((int) $device['id'] === (int) $device_id) {
                return true;
            }
        }
        return false;
    }
}

function __($text, ...$args)
{
    return $args ? vsprintf($text, $args) : $text;
}
function __esc($text, ...$args)
{
    return html_escape(__($text, ...$args));
}
function __x($context, $text)
{
    return $text;
}
function __esc_x($context, $text)
{
    return html_escape($text);
}
function api_plugin_hook_function($hook, $value)
{
    return true;
}
function api_plugin_hook($hook) {}
function api_plugin_is_enabled($name)
{
    return false;
}
function db_close() {}
function sql_save($row, $table)
{
    if ($table !== 'data_debug' || array_keys($row) !== ['id','datasource','info','started','user'] || $row['id'] !== 0) throw new RuntimeException('Unexpected debug persistence handoff');
    $GLOBALS['debug_saves'][] = $row;
    db_execute_prepared("INSERT INTO data_debug(datasource,info,started,user,done,issue) VALUES(?,?,?,?,0,'')", [$row['datasource'],$row['info'],$row['started'],$row['user']]);
    return (int) $GLOBALS['db']->lastInsertId();
}
function csrf_get_tokens()
{
    return 'isolated-csrf-boundary';
}
function number_format_i18n($number, $decimals = 0)
{
    if ($number === null) {
        return '0';
    }
    if (is_string($number) && is_numeric($number)) {
        $number = (float) $number;
    }

    return number_format($number, $decimals);
}
final class CactiSecureHeaders
{
    public static function getNonce()
    {
        return 'utility-fixture';
    }
    public static function getNonceAttribute()
    {
        return "nonce='utility-fixture'";
    }
}
if (!isset($scenario['debug_purge_policy'])) {
    function get_allowed_management_devices(...$arguments)
    {
        return get_allowed_devices(...$arguments);
    }
    function get_allowed_management_device_ids_sql()
    {
        // Default scenarios keep the existing explicit permission port.
        $devices = get_allowed_devices('');
        return 'SELECT id FROM host WHERE id IN (' . implode(',', array_column($devices, 'id') ?: [0]) . ')';
    }
    function get_allowed_management_selection($resource, $selection)
    {
        if ($resource !== 'debug') throw new RuntimeException('Unexpected fixture selection resource');
        return array_values(array_filter($selection, 'dsdebug_is_data_source_allowed'));
    }
}

define('VALID_HOST_FIELDS', '(hostname)');
require $root . '/include/global_constants.php';
require $root . '/lib/functions.php';
require $root . '/lib/html.php';
require $root . '/lib/html_utility.php';
require $root . '/lib/html_form.php';
require $root . '/lib/variables.php';
if (isset($scenario['debug_purge_policy'])) {
    require $root . '/lib/auth.php';
    require $root . '/lib/html_validate.php';
}
if ($managerView && ($_REQUEST['action'] ?? '') === 'actions') {
    // Registered before collector shutdown: observe committed data and request
    // admission before emitting the completion receipt after controller exit.
    register_shutdown_function(static function () use ($scenario, $db, $tables, $before, $logBefore, $directory): void {
        $after = array();
        foreach ($tables as $table) {
            $after[$table] = $db->query('SELECT * FROM ' . $table)->fetchAll(PDO::FETCH_ASSOC);
        }
        while (ob_get_level()) {
            ob_end_clean();
        }
        define('NATIVE_COVERAGE_COMPLETED', array('utility-view-observed:manager'));
        fwrite(STDOUT, json_encode(array('before' => $before, 'after' => $after, 'queries' => $GLOBALS['queries'], 'status' => http_response_code(), 'request' => $_REQUEST, 'session' => $_SESSION), JSON_THROW_ON_ERROR));
    });
}
if ($debugView && isset($scenario['debug_purge_policy'])) {
    register_shutdown_function(static function () use ($scenario, $db, $tables, $before, $logBefore, $directory): void {
        if (defined('NATIVE_COVERAGE_COMPLETED')) return;
        $html = ob_get_level() ? ob_get_clean() : '';
        $after = [];
        foreach ($tables as $table) $after[$table] = $db->query('SELECT * FROM ' . $table)->fetchAll(PDO::FETCH_ASSOC);
        define('NATIVE_COVERAGE_COMPLETED', ['utility-view-observed:debug', 'debug-controller-outcome-observed']);
        $payload = json_encode(['before' => $before, 'after' => $after, 'queries' => $GLOBALS['queries'], 'html' => $html, 'request' => $_REQUEST, 'session' => $_SESSION, 'status' => http_response_code(), 'log_before' => $logBefore, 'log_after' => hash_file('sha256', $directory . '/cacti.log')], JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        $offset = 0;
        while ($offset < strlen($payload)) {
            $written = fwrite(STDOUT, substr($payload, $offset));
            if ($written === false || $written === 0) throw new RuntimeException('Incomplete native debug JSON receipt');
            $offset += $written;
        }
    });
}
if (isset($argv[3])) {
    define('RRD_TEST_COVERAGE_DIRECTORY', $directory);
    define('UTILITY_VIEW_TEST_COVERAGE', true);
    if (isset($scenario['utility_policy'])) define('UTILITY_CACHE_POLICY_NATIVE_TEST_COVERAGE', true);
    if ($managerView) {
        define('MANAGER_VIEW_NATIVE_TEST_COVERAGE', true);
    }
    if ($debugView || $cleanerView) {
        define('DATA_DEBUG_NATIVE_TEST_COVERAGE', true);
        if (isset($scenario['debug_purge_policy'])) define('DEBUG_POLICY_TEST_COVERAGE', true);
    }
    require __DIR__ . '/rrd-process-coverage.php';
}
require $root . '/src/Platform/Infrastructure/Legacy/UtilityRows.php';
if ($cleanerView) {
    $config['library_path'] = $root . '/lib';
    ob_start();
    $fixtureErrorReporting = error_reporting();
    try {
        require $root . '/rrdcleaner.php';
    } finally {
        // The original read renderer sets error_reporting(0); restore the
        // caller setting even on exceptions so fixture failures stay visible.
        error_reporting($fixtureErrorReporting);
    }
} elseif ($debugView) {
    ob_start();
    require $root . '/data_debug.php';
    if ($scenario['view'] === 'debug-icons') {
        // Full production helper calls, not extracted copies. The original
        // controller above still executes against the owned real records.
        $icons = array('status' => debug_icon($scenario['result']), 'valid' => debug_icon_valid_result($scenario['result']));
        define('DEBUG_NATIVE_ICONS_RENDERED', true);
    }
    if (($scenario['operation'] ?? '') === 'rerun') {
        debug_rerun(array(101));
    } elseif (($scenario['operation'] ?? '') === 'delete') {
        debug_delete(array(101));
    }
} elseif ($managerView) {
    // Execute the original controller dispatch; auth/bootstrap remains the
    // explicit isolated boundary above. SQL, filters and HTML are real.
    ob_start();
    require $root . '/managers.php';
} else {
    require $root . '/utilities.php';
    ob_start();
    match ($scenario['view']) {
        'user' => utilities_view_user_log(),
        'snmp' => utilities_view_snmp_cache(),
        'poller' => utilities_view_poller_cache(),
        'agent' => snmpagent_utilities_run_cache(),
        'event' => snmpagent_utilities_run_eventlog(),
        'log' => utilities_view_logfile(),
        'boost' => boost_display_run_status(),
        'options' => \Kadupul\Platform\Infrastructure\Legacy\UtilityRows::renderOptions($scenario['choices'], $scenario['selected']),
    };
}
$dsdebugAdmission = [];
$filterProbe = [];
if ($debugView && isset($scenario['debug_purge_policy'])) {
    foreach ($scenario['dsdebug_ids'] ?? [] as $id) $dsdebugAdmission[$id] = dsdebug_is_data_source_allowed($id);
    if ($scenario['filter_probe'] ?? false) {
        $queryStart = count($queries);
        $probeWhere = $probeJoin = '';
        debug_get_filter($probeWhere, $probeJoin);
        $filterProbe = array_slice($queries, $queryStart);
    }
}
$utilityPolicyProbe = [];
if ($scenario['utility_policy_probe'] ?? false) {
    $predicate = utilities_allowed_host_sql('h.id');
    $utilityPolicyProbe['predicate'] = $predicate;
    $utilityPolicyProbe['first_ids'] = array_column(db_fetch_assoc('SELECT h.id FROM host AS h WHERE ' . $predicate . ' ORDER BY h.id'), 'id');
    if ($scenario['utility_policy_change'] ?? false) {
        $db->exec('UPDATE user_auth SET reset_perms=1 WHERE id=99; DELETE FROM user_auth_perms WHERE user_id=99; INSERT INTO user_auth_perms VALUES(99,3,2)');
        $predicate = utilities_allowed_host_sql('h.id');
        $utilityPolicyProbe['second_ids'] = array_column(db_fetch_assoc('SELECT h.id FROM host AS h WHERE ' . $predicate . ' ORDER BY h.id'), 'id');
    }
}
$html = ob_get_clean();
$completionMarkers = array('utility-view-observed:' . $scenario['view']);
if ($scenario['debug_non_rendering'] ?? false) $completionMarkers[] = 'debug-controller-outcome-observed';
if (defined('DEBUG_NATIVE_ICONS_RENDERED')) {
    $completionMarkers[] = 'debug-icons-rendered';
}
define('NATIVE_COVERAGE_COMPLETED', $completionMarkers);
$after = array();
foreach ($tables as $table) {
    $after[$table] = $db->query('SELECT * FROM ' . $table)->fetchAll(PDO::FETCH_ASSOC);
}
// This CLI-only fixture emits a JSON protocol, with HTML characters escaped.
fwrite(STDOUT, json_encode(array('utility_policy_probe' => $utilityPolicyProbe, 'policy_host_hydration' => $GLOBALS['policy_host_hydration'] ?? [], 'utility_policy_counts' => $GLOBALS['utility_policy_counts'] ?? [], 'debug_counts' => $GLOBALS['debug_counts'] ?? [], 'debug_saves' => $GLOBALS['debug_saves'] ?? [], 'dsdebug_admission' => $dsdebugAdmission, 'filter_probe' => $filterProbe, 'icons' => $icons ?? array(), 'snmp_counts' => $GLOBALS['snmp_counts'] ?? array(), 'total_rows' => $GLOBALS['total_rows'] ?? array(), 'log_before' => $logBefore, 'log_after' => hash_file('sha256', $directory . '/cacti.log'), 'before' => $before, 'after' => $after, 'html' => $html, 'queries' => $queries, 'request' => $_REQUEST, 'session' => $_SESSION), JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT));
