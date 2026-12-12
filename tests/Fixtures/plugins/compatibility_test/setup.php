<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/** @compatibility-contract Synthetic plugin using the public registration API. */
function plugin_compatibility_test_version()
{
    return ['name' => 'compatibility_test', 'longname' => 'Behavioral Compatibility Fixture',
        'version' => '1.0.0', 'author' => 'Kadupul', 'homepage' => 'https://example.invalid'];
}
function compatibility_test_record($name, $args)
{
    file_put_contents('/artifacts/plugin.jsonl', json_encode(['callback' => $name, 'args' => $args]) . "\n", FILE_APPEND | LOCK_EX);
}
function plugin_compatibility_test_install()
{
    compatibility_test_record('install', []);
    foreach (['compatibility_event', 'poller_top', 'poller_bottom'] as $hook) {
        api_plugin_register_hook('compatibility_test', $hook, 'compatibility_test_event', 'setup.php');
    }
    foreach (['compatibility_filter', 'config_settings', 'draw_navigation_text'] as $hook) {
        api_plugin_register_hook('compatibility_test', $hook, 'compatibility_test_filter', 'setup.php');
    }
}
function plugin_compatibility_test_check_config()
{
    return true;
}
function plugin_compatibility_test_uninstall()
{
    compatibility_test_record('uninstall', []);
}
function compatibility_test_event(...$args)
{
    compatibility_test_record('event', $args);
    return 'ignored-event-return';
}
function compatibility_test_filter($value)
{
    // Keep real navigation/settings hooks transparent; dedicated hook tests payloads.
    compatibility_test_record('filter', [$value]);
    return $value;
}

function compatibility_create_lock($value)
{
    if (str_starts_with($value['description'] ?? '', 'locked-create-fixture')) {
        file_put_contents('/artifacts/create-lock-ready', 'ready');
        $until = microtime(true) + 30;
        while (!is_file('/artifacts/create-lock-release')) {
            if (microtime(true) > $until) {
                throw new RuntimeException('Fixture release missing');
            }
            usleep(10000);
            clearstatcache(true, '/artifacts/create-lock-release');
        }
    }
    return $value;
}

function compatibility_create_guard($value)
{
    $prefix = 'create-hook-change-';
    if (str_starts_with($value['description'] ?? '', $prefix)) {
        $key = substr($value['description'], strlen($prefix));
        $value[$key] = $key === 'id' ? db_fetch_cell('SELECT MIN(id) FROM host') : 999999;
    }
    if (($value['description'] ?? '') === 'create-debug-fixture') {
        global $config;
        $config['DEBUG_SQL_CMD'] = true;
        $config['DEBUG_SQL_FLOW'] = true;
        cacti_log('Fixture credential: ' . $value['snmp_community'], false, 'DBCALL');
        db_echo_sql('Fixture credential: ' . $value['snmp_community']);
        // Exercise the actual database-error path, including its returned message.
        db_execute_prepared("SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = ?", [$value['snmp_community']]);
    }
    return $value;
}

function compatibility_template_collector_lock($value)
{
    $collector = (int) db_fetch_cell_prepared('SELECT poller_id FROM host WHERE id = ?', [$value['device_id']]);
    $database = new \Kadupul\Platform\Infrastructure\Legacy\InstallationDatabase(new \Kadupul\Platform\Infrastructure\Legacy\InstallationConfiguration(getcwd()));
    $rival = $database->get();
    $rival->exec('SET SESSION innodb_lock_wait_timeout = 1');
    $rival->beginTransaction();
    try {
        $query = $rival->prepare("UPDATE poller SET disabled='on' WHERE id = ?");
        $query->execute([$collector]);
        throw new RuntimeException('Collector configuration was not locked');
    } catch (PDOException $error) {
        if (($error->errorInfo[1] ?? null) !== 1205) {
            throw $error;
        }
        compatibility_test_record('template_collector_lock', [$collector]);
    } finally {
        $rival->rollBack();
    }
    return $value;
}

function compatibility_statistics_action($value)
{
    compatibility_test_record('statistics_action', [$value]);
    return $value;
}

function compatibility_template_sync($value)
{
    compatibility_test_record('template_sync', [$value]);
    return $value;
}

function compatibility_placement_tamper($value)
{
    foreach ($value[1] as $id) {
        if (db_fetch_cell_prepared('SELECT description FROM host WHERE id = ?', [$id]) === 'placement-reject-hook') {
            db_execute_prepared("UPDATE graph_tree_items SET title = 'changed-by-hook' WHERE host_id = ?", [$id]);
            db_execute_prepared('UPDATE reports_items SET align = 3 WHERE host_id = ?', [$id]);
        }
    }
    return $value;
}

function compatibility_graph_association($value)
{
    compatibility_test_record('graph_association', [$value]);
    return $value;
}

function compatibility_data_input_where($where)
{
    compatibility_test_record('data_input_actor', [$_SESSION['sess_user_id'] ?? 0]);
    $hidden = (int) read_config_option('data_input_test_hidden');
    return $hidden > 0 ? $where . ' AND di.id <> ' . $hidden : $where;
}

function compatibility_sync_discovery($value)
{
    global $database_sessions, $database_hostname, $database_port, $database_default;
    $connection = $database_sessions["$database_hostname:$database_port:$database_default"];
    file_put_contents('/artifacts/sync-query-ready', $connection->inTransaction() ? 'locked' : 'unlocked');
    $deadline = microtime(true) + 20;
    while (!is_file('/artifacts/sync-query-release') && microtime(true) < $deadline) {
        usleep(100000);
    }
    throw new RuntimeException('Deferred synchronization discovery fixture failure');
}

// Registered only by the console integration scenarios.
function compatibility_console_head()
{
    compatibility_test_record('console_head', []);
    print '<meta name="console-fixture" content="head">';
    print '<meta name="console-request-uri" content="' . html_escape($_SERVER['REQUEST_URI']) . '">';
}

function compatibility_console_before()
{
    $_SESSION['console_fixture_visits'] = ($_SESSION['console_fixture_visits'] ?? 0) + 1;
    compatibility_test_record('console_before', [$_SESSION['console_fixture_visits']]);
    ob_start(); // Extensions may leave a nested capture open.
    print '<aside id="console-fixture-before" data-visits="' . (int) $_SESSION['console_fixture_visits'] . '">Before</aside>';
    print '<form id="console-fixture-form" method="post" action="utilities.php"><button>Local action</button></form>';
    print '<form id="console-fixture-foreign" method="post" action="https://foreign.invalid/"><button>Foreign action</button></form>';
}

function compatibility_console_after()
{
    compatibility_test_record('console_after', []);
    print '<aside id="console-fixture-after">After</aside>';
}

function compatibility_console_bottom()
{
    compatibility_test_record('console_bottom', []);
    print '<footer id="console-fixture-bottom">Bottom</footer>';
}

// Registered only by the permission denied integration scenario.
function compatibility_denied($mode)
{
    compatibility_test_record('custom_denied', [$mode, $_SERVER['SCRIPT_NAME'] ?? '']);
    if (read_config_option('compatibility_denied_reskin') !== 'on') {
        print '<p id="denied-native-output">ignored</p>';
        return $mode;
    }
    print '<!DOCTYPE html><html><head><title>Custom denied</title></head><body><h1 id="denied-fixture">Custom denied</h1>';
    // A full page a plugin prints itself has no include/csrf.js, so its form
    // carries the token through the deprecated csrf-magic function.
    print '<form id="denied-fixture-form" method="post" action="utilities.php"><input type="hidden" name="__csrf_magic" value="' . html_escape(csrf_get_tokens()) . '"><button>Local action</button></form>';
    print '<script ' . CactiSecureHeaders::getNonceAttribute() . '>window.deniedFixture = true;</script></body></html>';
    return OPER_MODE_RESKIN;
}
