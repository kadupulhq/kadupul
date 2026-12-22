<?php

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$root = dirname(__DIR__, 2);
$scenario = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);
if (isset($argv[3])) {
    require_once $root . '/tests/Helpers/NativeChildCoverageEvidence.php';
    $nativeChildCoverageSnapshot = NativeChildCoverageEvidence::snapshot($root, 'tests/Fixtures/permission-filter-native.php', $argv[1], array('src/IdentityAccess/Infrastructure/Legacy/PermissionMutation.php', 'lib/auth.php', 'lib/html.php', 'src/IdentityAccess/Infrastructure/Legacy/PermissionFilter.php', 'src/IdentityAccess/Infrastructure/Legacy/PermissionAssociations.php', 'tests/Fixtures/rrd-process-coverage.php', 'tests/Helpers/NativeChildCoverageEvidence.php', 'lib/rrd.php', 'src/Graphing/Infrastructure/Rrd/ProxyCipher.php', 'lib/dsdebug.php', 'lib/rrd_maintenance.php', 'lib/poller.php', 'lib/boost.php', 'lib/api_data_source.php', 'lib/rrdcheck.php', 'lib/dsstats.php'));
}
$directory = $argv[2];
mkdir($directory . '/include', 0700, true);
file_put_contents($directory . '/include/auth.php', '<?php');
chdir($directory);
$config = array('poller_id' => 1, 'connection' => 'online', 'url_path' => '/');
$item_rows = array(10 => 'Ten', 25 => 'Twenty & five');
$request = array_merge(array('id' => 7, 'rows' => 25, 'associated' => 'true', 'filter' => 'A & B', 'graph_template_id' => 3, 'host_template_id' => 4), $scenario);
$request['action'] = 'fixture';
$db = new \Pdo\Sqlite('sqlite::memory:', null, null, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
$database_hostname = 'native';
$database_port = '0';
$database_default = 'filter';
$database_sessions = array('native:0:filter' => $db);
$db->exec("CREATE TABLE graph_templates(id INTEGER, name TEXT);
    CREATE TABLE graph_local(graph_template_id INTEGER);
    CREATE TABLE host_template(id INTEGER, name TEXT);
    INSERT INTO graph_templates VALUES(3, 'Z & graph'), (8, 'Unused'), (9, 'A graph');
    INSERT INTO graph_local VALUES(3),(3),(9);
    INSERT INTO host_template VALUES(4,'Z & host'),(5,'A host');");
// Project cacti.sql's remembered-login columns into SQLite. Permission writes
// expire every token for affected user identities, not selected item identities.
$db->exec("CREATE TABLE user_auth_cache (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL DEFAULT 0,
    hostname VARCHAR(100) NOT NULL DEFAULT '',
    last_update TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    token VARCHAR(191) NOT NULL DEFAULT '' UNIQUE
)");
foreach (array(7, 41, 42, 43, 77) as $cacheUser) {
    foreach (array('first', 'second') as $cacheSlot) {
        $cache = $db->prepare('INSERT INTO user_auth_cache (user_id, hostname, last_update, token) VALUES (?, ?, ?, ?)');
        $cache->execute(array($cacheUser, 'fixture-' . $cacheSlot, '2026-01-01 00:00:00', hash('sha256', 'fixture-' . $cacheUser . '-' . $cacheSlot)));
    }
}
$cacheBefore = permission_filter_fixture_caches($db);
if (!empty($scenario['fail_cache_expiry'])) {
    $db->exec("CREATE TRIGGER reject_cache_expiry BEFORE DELETE ON user_auth_cache BEGIN SELECT RAISE(ABORT, 'fixture cache expiry failure'); END");
}
if (!empty($scenario['empty'])) {
    $db->exec('DELETE FROM graph_templates; DELETE FROM graph_local; DELETE FROM host_template');
    $item_rows = false;
}
$queries = array();
$deleteCounts = array();
if (isset($scenario['association'])) {
    $_SESSION = array('sess_user_id' => 99);
    $db->createFunction('RAND', static fn() => random_int(1, 4294967294) / 4294967295);
    $db->createFunction('FLOOR', static fn($number) => floor($number));
    $db->exec('CREATE TABLE user_auth(id INTEGER PRIMARY KEY, reset_perms INTEGER DEFAULT 0);
        INSERT INTO user_auth(id) VALUES(7),(41),(42),(43),(77);
        CREATE TABLE user_auth_group(id INTEGER PRIMARY KEY);
        INSERT INTO user_auth_group VALUES(7),(41),(42),(43),(77);');
    $request[$scenario['association']] = '1';
    $request['drp_action'] = $scenario['add'] ? '1' : '2';
    $_POST = array('chk_41' => 'on', 'chk_43' => '', 'chk_invalid' => 'on', 'chk_42_extra' => 'on');
    $db->exec('CREATE TABLE user_auth_perms(user_id INTEGER, item_id INTEGER, type INTEGER, UNIQUE(user_id,item_id,type));
        CREATE TABLE user_auth_group_perms(group_id INTEGER, item_id INTEGER, type INTEGER, UNIQUE(group_id,item_id,type));
        CREATE TABLE user_auth_group_members(group_id INTEGER, user_id INTEGER, UNIQUE(group_id,user_id));');
    $group = $scenario['page'] === 'user_group_admin.php';
    $subjectColumn = $group ? 'group_id' : 'user_id';
    $table = $scenario['type'] === 0 ? 'user_auth_group_members' : ($group ? 'user_auth_group_perms' : 'user_auth_perms');
    $itemColumn = $scenario['type'] === 0 ? ($group ? 'user_id' : 'group_id') : 'item_id';
    if ($group && $scenario['type'] !== 0) {
        $db->exec('INSERT INTO user_auth_group_members (group_id, user_id) VALUES (7,41),(7,42),(77,43)');
    }
    $columns = $subjectColumn . ',' . $itemColumn . ($scenario['type'] === 0 ? '' : ',type');
    foreach (array(array(7, 41), array(7, 42), array(77, 41)) as $row) {
        if ($scenario['type'] !== 0) {
            $row[] = $scenario['type'];
        }
        $statement = $db->prepare('INSERT INTO ' . $table . ' (' . $columns . ') VALUES (' . implode(',', array_fill(0, count($row), '?')) . ')');
        $statement->execute($row);
    }
}
/** @return array<int, list<string>> */
function permission_filter_fixture_caches(PDO $database): array
{
    $caches = array();
    foreach ($database->query('SELECT id, user_id, hostname, last_update, token FROM user_auth_cache ORDER BY user_id, id')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        // Preserve complete row identity without printing even synthetic tokens.
        $caches[(int) $row['user_id']][] = hash('sha256', json_encode($row, JSON_THROW_ON_ERROR));
    }
    return $caches;
}
function db_execute_prepared($sql, $parameters, $log = true, $connection = false)
{
    if ($connection !== false && $connection !== $GLOBALS['db']) {
        throw new RuntimeException('Native filter changed mutation PDO.');
    }
    $GLOBALS['queries'][] = array($sql, $parameters);
    $statement = $GLOBALS['db']->prepare($sql);
    $result = $statement->execute($parameters);
    $GLOBALS['permission_affected_rows'] = $statement->rowCount();
    if (str_starts_with($sql, 'DELETE FROM')) {
        $GLOBALS['deleteCounts'][] = $GLOBALS['permission_affected_rows'];
    }
    return $result;
}
function db_affected_rows($connection = false)
{
    if ($connection !== false && $connection !== $GLOBALS['db']) {
        throw new RuntimeException('Native filter changed affected-row PDO.');
    }
    return $GLOBALS['permission_affected_rows'] ?? false;
}
function db_execute($sql)
{
    $GLOBALS['queries'][] = array($sql, array());
    return $GLOBALS['db']->exec($sql);
}
function db_fetch_assoc_prepared($sql, $parameters)
{
    $GLOBALS['queries'][] = array($sql, $parameters);
    $statement = $GLOBALS['db']->prepare($sql);
    $statement->execute($parameters);
    return $statement->fetchAll(PDO::FETCH_ASSOC);
}
function array_rekey($rows, $key, $value)
{
    return array_column($rows, $value, $key);
}
function get_filter_request_var($name)
{
    return get_request_var($name);
}
function input_validate_input_number($number)
{
    if (!ctype_digit((string) $number)) {
        throw new InvalidArgumentException('Expected a numeric selection');
    }
}
function db_fetch_assoc($sql)
{
    $GLOBALS['queries'][] = $sql;
    return $GLOBALS['db']->query($sql)->fetchAll(PDO::FETCH_ASSOC);
}
function cacti_sizeof($value)
{
    return is_countable($value) ? count($value) : 0;
}
function __($text, ...$arguments)
{
    return $arguments ? vsprintf($text, $arguments) : $text;
}
function __esc($text, ...$arguments)
{
    return html_escape(__($text, ...$arguments));
}
function __x($context, $text)
{
    return $context . ':' . $text;
}
function get_request_var($name)
{
    return $GLOBALS['request'][$name] ?? '';
}
function get_nfilter_request_var($name)
{
    return get_request_var($name);
}
function isset_request_var($name)
{
    return array_key_exists($name, $GLOBALS['request']);
}
function isempty_request_var($name)
{
    return get_request_var($name) === '';
}
function get_current_page()
{
    return $GLOBALS['request']['page'];
}
function clean_up_name($name)
{
    return $name;
}
if (!isset($scenario['association'])) {
    function is_realm_allowed($realm)
    {
        return false;
    }
}
function raise_message($key, ...$arguments)
{
    throw new RuntimeException('Native association unexpectedly failed.');
}
function api_plugin_hook($name) {}
function api_plugin_hook_function($name, $value)
{
    return $value;
}
final class CactiSecureHeaders
{
    public static function getNonceAttribute()
    {
        return "nonce='permission-fixture'";
    }
}
require $root . '/lib/html.php';
if (isset($scenario['association'])) {
    require $root . '/lib/auth.php';
}
if (isset($argv[3])) {
    define('RRD_TEST_COVERAGE_DIRECTORY', $directory);
    define('PERMISSION_FILTER_TEST_COVERAGE', true);
    require __DIR__ . '/rrd-process-coverage.php';
}
require $root . '/src/IdentityAccess/Infrastructure/Legacy/PermissionAssociations.php';
require $root . '/src/IdentityAccess/Infrastructure/Legacy/PermissionFilter.php';
if (!empty($scenario['no_association'])) {
    $tab = \Kadupul\IdentityAccess\Infrastructure\Legacy\PermissionAssociations::apply($scenario['page'] === 'user_group_admin.php', array_keys($_POST));
    $nativeChildCoverageMarkers = array('association-contract-returned');
    // nosemgrep: php.lang.security.injection.printed-request.printed-request -- CLI JSON protocol; the PHP_SAPI guard rejects HTTP before reading input.
    print json_encode(array('tab' => $tab, 'queries' => $queries, 'cache_before' => $cacheBefore, 'cache_after' => permission_filter_fixture_caches($db)), JSON_THROW_ON_ERROR);
    exit;
}
if (isset($scenario['association'])) {
    register_shutdown_function(static function () use ($db, $table, $subjectColumn, $itemColumn, $cacheBefore) {
        $state = array('rows' => $db->query('SELECT ' . $subjectColumn . ' AS subject, ' . $itemColumn . ' AS item FROM ' . $table . ' ORDER BY subject, item')->fetchAll(PDO::FETCH_ASSOC), 'queries' => $GLOBALS['queries'], 'delete_counts' => $GLOBALS['deleteCounts'], 'epochs' => $db->query('SELECT id, reset_perms FROM user_auth ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR), 'cache_before' => $cacheBefore, 'cache_after' => permission_filter_fixture_caches($db));
        $GLOBALS['nativeChildCoverageMarkers'] = array('association-state-readback');
        print json_encode($state, JSON_THROW_ON_ERROR);
    });
    \Kadupul\IdentityAccess\Infrastructure\Legacy\PermissionAssociations::apply($group, $scenario['submitted_fields'] ?? array_keys($_POST));
    exit;
}
// The arguments each retired permission page passed for its tabs.
$user = $scenario['page'] === 'user_admin.php';
[$tab, $title, $rowLabel, $associatedLabel, $templateField, $applyForm, $clearForm] = ($user ? array(
    'graph' => array('permsg', 'Graph Permissions Example', 'Graphs', 'Show All', 'graph_template_id', false, true),
    'group' => array('permsgr', 'Group Membership Example', 'Groups', 'Show All', '', false, false),
    'device' => array('permsd', 'Devices Permission Example', 'Devices', 'Only Show Exceptions', 'host_template_id', false, true),
    'template' => array('permste', 'Template Permission Example', 'Templates', 'Only Show Exceptions', '', false, false),
    'tree' => array('permstr', 'Tree Permission Example', 'Trees', 'Only Show Exceptions', '', false, false),
    'member' => array('members', 'Tree Permission Example', 'Trees', 'Only Show Exceptions', '', true, true),
) : array(
    'graph' => array('permsg', 'Graph Permissions Example', 'Graphs', 'Only Show Exceptions', 'graph_template_id', false, false),
    'device' => array('permsd', 'Devices Permission Example', 'Devices', 'Only Show Exceptions', 'host_template_id', false, false),
    'template' => array('permste', 'Template Permission Example', 'Templates', 'Only Show Exceptions', '', false, false),
    'tree' => array('permstr', 'Tree Permission Example', 'Trees', 'Only Show Exceptions', '', false, false),
    'member' => array('members', 'Example', 'Users', 'Show Members', '', false, false),
))[$scenario['function']];
ob_start();
\Kadupul\IdentityAccess\Infrastructure\Legacy\PermissionFilter::render(
    $scenario['row_choices'] ?? (is_array($item_rows) ? $item_rows : array()),
    $scenario['page'],
    $user ? 'user_edit' : 'edit',
    $tab,
    $title,
    $rowLabel,
    $associatedLabel,
    $templateField,
    $user ? 'Go' : 'filter: use:Go',
    $user ? 'Clear' : ($scenario['function'] === 'member' ? 'filter reset:Clear' : 'filter: reset:Clear'),
    $applyForm,
    $clearForm
);
$html = ob_get_clean();
// Browser behavior tests execute the script nodes parsed from the actual markup.
$document = new DOMDocument();
$previous_errors = libxml_use_internal_errors(true);
try {
    if (!$document->loadHTML($html, LIBXML_NONET)) {
        throw new RuntimeException('Could not parse the native permission filter markup.');
    }
} finally {
    libxml_clear_errors();
    libxml_use_internal_errors($previous_errors);
}
$scripts = array();
foreach ($document->getElementsByTagName('script') as $script) {
    $scripts[] = $script->textContent;
}
$nativeChildCoverageMarkers = array('native-filter-rendered', 'script-nodes-observed');
print json_encode(array('html' => $html, 'queries' => $queries, 'scripts' => $scripts), JSON_THROW_ON_ERROR);
