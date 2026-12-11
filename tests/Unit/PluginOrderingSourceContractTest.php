<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

/*
 * Source-contract assertions for two historical plugin ordering bugs:
 *
 * BUG 1 (moveup/movedown NULL->0 corruption):
 *   api_plugin_moveup() and api_plugin_movedown() swap plugin order by
 *   renaming rows via a three-step id rotation (current->temp, prior->current,
 *   temp->prior). When called at the boundary (first plugin moved up, last
 *   plugin moved down), the subquery MAX/MIN returns NULL. Kadupul strips
 *   STRICT_TRANS_TABLES from the session SQL mode on every connection; under
 *   non-strict mode, UPDATE SET id = NULL on a NOT NULL column silently stores
 *   0, leaving the plugin with a corrupted primary key.
 *
 * BUG 2 (plugins_load_temp_table 1062 on id=0 row) no longer applies: the
 *   Plugin Management list reads plugin_config rows into memory without a
 *   temporary table copy (PluginManagementRuntime::catalog()).
 */

require_once dirname(__DIR__) . '/Helpers/PhpSource.php';

$libPluginsPath = __DIR__ . '/../../lib/plugins.php';

function plugin_ordering_source(string $path): string
{
    $source = file_get_contents($path);
    if ($source === false) {
        throw new RuntimeException('Unable to read plugin ordering production source: ' . $path);
    }
    return $source;
}

// ---------------------------------------------------------------------------
// api_plugin_moveup
// ---------------------------------------------------------------------------

test('api_plugin_moveup has $prior_id !== null guard around the three-step swap', function () use ($libPluginsPath) {
    $source = test_php_function_source(plugin_ordering_source($libPluginsPath), 'api_plugin_moveup');

    $fn_pos    = strpos($source, 'function api_plugin_moveup(');
    $guard_pos = strpos($source, 'if ($prior_id !== null)', $fn_pos);

    expect($fn_pos)->not->toBeFalse('api_plugin_moveup not found');
    expect($guard_pos)->not->toBeFalse('$prior_id !== null guard missing from api_plugin_moveup');
});

test('api_plugin_moveup swap executes only after the prior_id guard, not before', function () use ($libPluginsPath) {
    $source = test_php_function_source(plugin_ordering_source($libPluginsPath), 'api_plugin_moveup');

    $fn_pos    = strpos($source, 'function api_plugin_moveup(');
    $guard_pos = strpos($source, 'if ($prior_id !== null)', $fn_pos);
    $swap_pos  = strpos($source, 'UPDATE plugin_config SET id = ? WHERE id = ?', $fn_pos);

    expect($guard_pos)->not->toBeFalse();
    expect($swap_pos)->not->toBeFalse();
    // The first UPDATE must come after the null guard.
    expect($swap_pos)->toBeGreaterThan($guard_pos);
});

test('api_plugin_moveup temp_id computation is inside the prior_id guard', function () use ($libPluginsPath) {
    $source = test_php_function_source(plugin_ordering_source($libPluginsPath), 'api_plugin_moveup');

    $fn_pos      = strpos($source, 'function api_plugin_moveup(');
    $guard_pos   = strpos($source, 'if ($prior_id !== null)', $fn_pos);
    $temp_id_pos = strpos($source, '$temp_id = db_fetch_cell(\'SELECT MAX(id) FROM plugin_config\')', $fn_pos);

    expect($guard_pos)->not->toBeFalse();
    expect($temp_id_pos)->not->toBeFalse('$temp_id not found in moveup');
    // temp_id must be computed after the guard, not before the NULL check.
    expect($temp_id_pos)->toBeGreaterThan($guard_pos);
});

test('api_plugin_moveup does not assign $prior_id to any id column before the null guard', function () use ($libPluginsPath) {
    $source = test_php_function_source(plugin_ordering_source($libPluginsPath), 'api_plugin_moveup');

    $fn_pos    = strpos($source, 'function api_plugin_moveup(');
    $guard_pos = strpos($source, 'if ($prior_id !== null)', $fn_pos);

    // Extract the slice between function start and the guard; it must contain
    // no UPDATE statement, because any UPDATE before the guard would set id
    // to a potentially NULL $prior_id value.
    $pre_guard = substr($source, $fn_pos, $guard_pos - $fn_pos);
    expect($pre_guard)->not->toContain('UPDATE plugin_config SET id');
});

// ---------------------------------------------------------------------------
// api_plugin_movedown
// ---------------------------------------------------------------------------

test('api_plugin_movedown has outer $id !== false guard', function () use ($libPluginsPath) {
    $source = test_php_function_source(plugin_ordering_source($libPluginsPath), 'api_plugin_movedown');

    $fn_pos   = strpos($source, 'function api_plugin_movedown(');
    $id_guard = strpos($source, 'if ($id !== false)', $fn_pos);

    expect($fn_pos)->not->toBeFalse();
    expect($id_guard)->not->toBeFalse('$id !== false guard missing from api_plugin_movedown');
});

test('api_plugin_movedown has $next_id !== null guard around the three-step swap', function () use ($libPluginsPath) {
    $source = test_php_function_source(plugin_ordering_source($libPluginsPath), 'api_plugin_movedown');

    $fn_pos    = strpos($source, 'function api_plugin_movedown(');
    $guard_pos = strpos($source, 'if ($next_id !== null)', $fn_pos);

    expect($fn_pos)->not->toBeFalse();
    expect($guard_pos)->not->toBeFalse('$next_id !== null guard missing from api_plugin_movedown');
});

test('api_plugin_movedown swap executes only after the next_id guard, not before', function () use ($libPluginsPath) {
    $source = test_php_function_source(plugin_ordering_source($libPluginsPath), 'api_plugin_movedown');

    $fn_pos    = strpos($source, 'function api_plugin_movedown(');
    $guard_pos = strpos($source, 'if ($next_id !== null)', $fn_pos);
    $swap_pos  = strpos($source, 'UPDATE plugin_config SET id = ? WHERE id = ?', $fn_pos);

    expect($guard_pos)->not->toBeFalse();
    expect($swap_pos)->not->toBeFalse();
    expect($swap_pos)->toBeGreaterThan($guard_pos);
});

test('api_plugin_movedown does not assign $next_id to any id column before the null guard', function () use ($libPluginsPath) {
    $source = test_php_function_source(plugin_ordering_source($libPluginsPath), 'api_plugin_movedown');

    $fn_pos    = strpos($source, 'function api_plugin_movedown(');
    $guard_pos = strpos($source, 'if ($next_id !== null)', $fn_pos);

    $pre_guard = substr($source, $fn_pos, $guard_pos - $fn_pos);
    expect($pre_guard)->not->toContain('UPDATE plugin_config SET id');
});
