<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

/*
 * The get_allowed_* helpers append visibility and permission terms to the
 * caller's filter. A caller's filter with a top-level OR must stay one term.
 * The production query runs against an in-memory schema with one permitted
 * and one denied device.
 */

require_once dirname(__DIR__, 3) . '/Helpers/PhpSource.php';

/** Build the production device query in a child process, so the stand-ins stay out of the suite. */
function allowed_filter_grouping_sql(string $sql_where): string
{
    $source = file_get_contents(dirname(__DIR__, 4) . '/lib/auth.php');
    if (!is_string($source)) {
        throw new RuntimeException('Cannot read lib/auth.php');
    }
    $program = '';
    foreach (array('get_allowed_devices', 'get_policy_where', 'auth_resource_id') as $name) {
        $program .= test_php_function_source($source, $name) . "\n";
    }
    // Stand-ins for the session, settings and policy lookups: one user with a
    // default-deny device policy.
    $program .= 'function auth_valid_user($user_id) { return true; }'
        . 'function read_config_option($name) { return array("auth_method" => 1, "graph_auth_method" => 1)[$name] ?? ""; }'
        . 'function read_user_setting($name, $default = false, $force = false, $user = 0) { return ""; }'
        . 'function get_simple_device_perms($user_id) { return false; }'
        . 'function get_policies($user_id) { return array(array("type" => "user", "id" => 7, "policy_graphs" => 2, "policy_hosts" => 2, "policy_graph_templates" => 2)); }'
        . '$total_rows = 0;'
        . 'echo get_allowed_devices($argv[1], "", "", $total_rows, 7, 0, true, true);';

    $process = proc_open(array(PHP_BINARY, '-d', 'display_errors=stderr', '-r', $program, $sql_where), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot start the device query fixture');
    }
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    expect(proc_close($process))->toBe(0, $err . $out)->and($err)->toBe('');

    return (string) $out;
}

function allowed_filter_grouping_ids(string $sql_where): array
{
    $db = new PDO('sqlite::memory:', null, null, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
    $db->exec("CREATE TABLE host (id INTEGER, hostname TEXT, description TEXT, host_template_id INTEGER, disabled TEXT DEFAULT '', deleted TEXT DEFAULT '')");
    $db->exec('CREATE TABLE graph_local (id INTEGER, host_id INTEGER, graph_template_id INTEGER)');
    $db->exec('CREATE TABLE graph_templates (id INTEGER)');
    $db->exec('CREATE TABLE host_template (id INTEGER)');
    $db->exec('CREATE TABLE user_auth_perms (user_id INTEGER, item_id INTEGER, type INTEGER)');
    $db->exec("INSERT INTO host (id, hostname, description, host_template_id) VALUES (1, 'permitted.example', 'permitted', 0), (2, 'denied.example', 'denied', 0)");
    // Default deny with device 1 as the only exception.
    $db->exec('INSERT INTO user_auth_perms VALUES (7, 1, 3)');

    return array_map('intval', $db->query(allowed_filter_grouping_sql($sql_where) . ' ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
}

test('a caller filter with a top-level OR keeps the device permission terms', function () {
    expect(allowed_filter_grouping_ids("h.hostname LIKE '%example%' OR h.description LIKE '%example%'"))->toBe(array(1));
});

test('permitted devices are still returned with and without a caller filter', function () {
    expect(allowed_filter_grouping_ids(''))->toBe(array(1))
        ->and(allowed_filter_grouping_ids("h.hostname LIKE '%permitted%'"))->toBe(array(1));
});
