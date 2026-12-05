<?php

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later
$fixture = getenv('BOOST_FIXTURE');
$mode = getenv('BOOST_MODE');
$GLOBALS['session_checks'] = 0;
foreach ($_SERVER['argv'] as $argument) {
    if (strpos($argument, '--child=') === 0 && !in_array($mode, array('child-invalid', 'child-valid'), true)) {
        if (in_array($mode, array('timeout', 'shutdown'), true)) {
            sleep(30);
        }
        exit($mode === 'early-crash' ? 9 : 0);
    }
}
$config = array('base_path' => $fixture, 'library_path' => $fixture . '/lib', 'poller_id' => 1, 'cacti_server_os' => 'unix', 'rra_path' => $fixture);
define('COPYRIGHT_YEARS', '2026');
define('POLLER_VERBOSITY_MEDIUM', 2);
define('BOOST_TIMER_START', 0);
define('BOOST_TIMER_END', 1);
function boost_timer(...$args) {}
function boost_rrdtool_function_update(...$args)
{
    return getenv('BOOST_MODE') === 'success' ? 'OK' : 'ERROR';
}
function get_cacti_version()
{
    return 'fixture';
}
function cacti_sizeof($value)
{
    return is_array($value) ? count($value) : 0;
}
function cacti_log($message, ...$args)
{
    if (preg_match('/^(ERROR|WARNING):/', $message) === 1) {
        $GLOBALS['settings_written']['log'][] = $message;
    }
}
// Stale workers: 1001 has exited, 1002 cannot be signalled, 1003 ignores
// SIGTERM and 1004 exits once signalled.
function cacti_process_still_running($pid)
{
    return (int) $pid !== 1001 && !((int) $pid === 1004 && !empty($GLOBALS['signalled'][1004]));
}
function cacti_process_kill($pid, ...$args)
{
    $GLOBALS['signalled'][(int) $pid] = true;

    return (int) $pid !== 1002;
}
function cacti_process_kill_denied($pid)
{
    return false;
}
function boost_debug(...$args) {}
function read_config_option($key)
{
    if ($key === 'boost_last_run_time' && strpos(getenv('BOOST_MODE'), 'master-') === 0) {
        return 1700000000;
    }
    if ($key === 'path_php_binary') {
        return PHP_BINARY;
    }
    if (in_array($key, array('boost_rrd_update_interval','boost_rrd_update_max_runtime','boost_rrd_update_max_records'), true)) {
        return 1;
    }
    if ($key === 'boost_parallel') {
        return 2;
    }
    if ($key === 'boost_processing_mode') {
        return getenv('BOOST_MODE') === 'master-success-queue' ? 'queue' : '';
    }
    if ($key === 'path_boost_log') {
        return getenv('BOOST_FIXTURE') . '/workers.log';
    }
    return '';
}
function unregister_process($type, $name, $child, $pid = null)
{
    file_put_contents(getenv('BOOST_FIXTURE') . '/reaped', json_encode(array($child, $pid)) . "\n", FILE_APPEND);
}
function rrd_init(...$args)
{
    return getenv('BOOST_MODE') !== 'output-init';
}
function rrd_close($pipe)
{
    $GLOBALS['closed_writer'] = true;
}
function boost_get_arch_table_names(...$args)
{
    if (array_key_exists('fixture_archives', $GLOBALS)) {
        return $GLOBALS['fixture_archives'];
    }
    if (getenv('BOOST_MODE') === 'prepare-failure') {
        return array();
    }
    if (getenv('BOOST_MODE') === 'prepare-truncated') {
        $tables = array();
        foreach (range(1, 1100) as $index) {
            $tables['poller_output_boost_arch_' . (1600000000 + $index)] = 'poller_output_boost_arch_' . (1600000000 + $index);
        }

        return $tables;
    }

    return array(($args[0] ?? '') ?: 'poller_output_boost_arch_pending');
}
function db_fetch_cell($sql)
{
    $mode = getenv('BOOST_MODE');
    if ($sql === 'SELECT @boost_child_session') {
        // A reconnected session no longer holds the child's token.
        if ($mode === 'output-session-lost-late') {
            // The connection is replaced after the last pass was written.
            return ++$GLOBALS['session_checks'] > 1 ? null : ($GLOBALS['session_token'] ?? null);
        }
        return $mode === 'output-session-lost' ? null : ($GLOBALS['session_token'] ?? null);
    }
    if (str_contains($sql, 'SELECT ENGINE')) {
        return $mode === 'prepare-engine' ? 'MEMORY' : 'InnoDB';
    }
    if (str_contains($sql, 'AS bounded_rows')) {
        // Queued rows per archive; unlisted archives are empty, so the budget claims them all.
        $GLOBALS['counted'][] = $sql;
        preg_match('/FROM `([^`]+)`/', $sql, $match);

        return $mode === 'prepare-budget-count' ? false : ($GLOBALS['fixture_rows'][$match[1]] ?? 0);
    }
    if (str_contains($sql, 'COUNT(*) FROM poller_output_boost_local_data_ids')) {
        return in_array($mode, array('prepare-count', 'prepare-truncated'), true) ? false : 2;
    }
    if (strpos($sql, 'status < 0') !== false) {
        return $mode === 'master-failed-count' ? false : ($mode === 'master-child-failed' ? 1 : 0);
    }
    if (str_contains($sql, 'SUM(')) {
        return $mode === 'master-invalid-total' ? false : 5;
    }
    if (strpos($sql, 'FROM poller_output_boost_processes') !== false) {
        return $mode === 'master-missing-child' ? 1 : 2;
    }
    return 2;
}
function db_fetch_cell_prepared($sql, $params = array())
{
    if (str_contains($sql, 'SELECT ENGINE')) {
        return 'InnoDB';
    }
    if (strpos($sql, 'FROM poller_output_boost_processes') !== false) {
        if (!isset($params[0]) || preg_match('/^[0-9a-f]{32}$/D', $params[0]) !== 1) {
            return false;
        }
        return db_fetch_cell($sql);
    }
    $mode = getenv('BOOST_MODE');
    if (isset($GLOBALS['fixture_lock']) && str_contains($sql, 'SELECT GET_LOCK')) {
        return ($GLOBALS['fixture_lock'])();
    }
    if ($mode === 'output-legacy-lock' && str_contains($sql, 'SELECT GET_LOCK')) {
        $GLOBALS['legacy_lock_attempts'] = ($GLOBALS['legacy_lock_attempts'] ?? 0) + 1;
        return false;
    }
    return 1;
}
function db_fetch_row_prepared($sql, $params = array())
{
    if (getenv('BOOST_MODE') === 'output-last') {
        return false;
    }

    return array('data_sources' => 1, 'last_id' => 1);
}
function get_installed_rrdtool_version()
{
    return getenv('BOOST_MODE') === 'output-legacy-lock' || isset($GLOBALS['fixture_legacy']) ? '1.4' : '1.7';
}
function get_rrdtool_version(...$args)
{
    return getenv('BOOST_MODE') === 'output-legacy-lock' || isset($GLOBALS['fixture_legacy']) ? '1.4' : '1.7';
}
function boost_error_handler(...$args)
{
    throw new RuntimeException('Unexpected Boost error');
}
function array_rekey($values, ...$args)
{
    return $values;
}
function db_fetch_assoc_prepared(...$args)
{
    if (isset($GLOBALS['fixture_assoc_prepared'])) {
        return ($GLOBALS['fixture_assoc_prepared'])((string) $args[0]);
    }
    if (getenv('BOOST_MODE') === 'master-stale' && str_contains((string) $args[0], 'FROM processes')) {
        return array_map(static fn(int $pid): array => array('pid' => $pid, 'tasktype' => 'boost', 'taskname' => 'child', 'taskid' => $pid - 1000), array(1001, 1002, 1003, 1004));
    }

    return array();
}
function db_fetch_assoc($sql)
{
    if (isset($GLOBALS['fixture_assoc'])) {
        return ($GLOBALS['fixture_assoc'])($sql);
    }
    if (str_contains($sql, 'GROUP BY') && str_contains($sql, 'process_handler')) {
        $mode = getenv('BOOST_MODE');
        if (str_contains($sql, 'data_sources')) {
            if ($mode === 'prepare-sources') {
                return false;
            }
            if ($mode === 'prepare-sources-range') {
                return array(array('process_handler' => 3, 'data_sources' => 1));
            }

            return array(
                array('process_handler' => 1, 'data_sources' => 1),
                array('process_handler' => 2, 'data_sources' => 1),
            );
        }

        if ($mode === 'prepare-rows') {
            return false;
        }
        if ($mode === 'prepare-rows-range') {
            return array(array('process_handler' => 3, 'total_rows' => 1));
        }
        if ($mode === 'prepare-mismatch') {
            return array();
        }

        return array(
            array('process_handler' => 1, 'total_rows' => 1),
            array('process_handler' => 2, 'total_rows' => 1),
        );
    }
    if (getenv('BOOST_MODE') === 'output-legacy-lock') {
        return array(array('local_data_id' => 42, 'data_template_id' => 1, 'rrd_name' => 'value', 'timestamp' => '1700000000', 'output' => '42'));
    }
    if (in_array(getenv('BOOST_MODE'), array('output-session-kept', 'output-session-lost-late'), true)) {
        return array();
    }

    return false;
}
function dsstats_boost_bottom()
{
    $GLOBALS['settings_written']['dsstats_called'] = true;
}
function rrdcheck_boost_bottom()
{
    $GLOBALS['settings_written']['rrdcheck_called'] = true;
}
function api_plugin_hook($name)
{
    $GLOBALS['settings_written']['plugin_hook'] = $name;
}
define('SQL_NO_CACHE', '');
require_once dirname(__DIR__) . '/Helpers/PhpSource.php';
eval(test_php_function_source(file_get_contents(dirname(__DIR__, 2) . '/lib/boost.php'), 'boost_delete_samples'));
eval(test_php_function_source(file_get_contents(dirname(__DIR__, 2) . '/lib/boost.php'), 'boost_acquire_legacy_lock'));
eval(test_php_function_source(file_get_contents(dirname(__DIR__, 2) . '/lib/boost.php'), 'boost_debug_log_path'));
eval(test_php_function_source(file_get_contents(dirname(__DIR__, 2) . '/lib/boost.php'), 'boost_clamp_parallel'));
eval(test_php_function_source(file_get_contents(dirname(__DIR__, 2) . '/lib/boost.php'), 'boost_is_valid_archive_table'));
eval(test_php_function_source(file_get_contents(dirname(__DIR__, 2) . '/lib/boost.php'), 'boost_parse_archive_table_list'));
foreach (array('version_to_decimal', 'cacti_version_compare') as $name) {
    eval(test_php_function_source(file_get_contents(dirname(__DIR__, 2) . '/lib/functions.php'), $name));
}
function boost_memory_limit() {}
function boost_get_total_rows()
{
    return 1;
}
function set_config_option($key, $value)
{
    $GLOBALS['settings_written'][$key] = $value;
}
function db_fetch_row($sql)
{
    return strpos($sql, 'SHOW STATUS') === 0 || getenv('BOOST_MODE') === 'archive-retry' ? array() : array('output' => 42);
}
function db_table_exists($table)
{
    return isset($GLOBALS['fixture_exists']) ? ($GLOBALS['fixture_exists'])($table) : false;
}
function register_process_start(...$args)
{
    return true;
}
function db_execute($sql)
{
    if (isset($GLOBALS['fixture_execute'])) {
        return ($GLOBALS['fixture_execute'])($sql);
    }
    if (getenv('BOOST_MODE') === 'master-success-reset' && isset($GLOBALS['settings_written']['dropped_archive'])
        && str_starts_with($sql, 'TRUNCATE TABLE poller_output_boost_local_data_ids')) {
        return false;
    }
    $failures = array(
        'prepare-rotate' => 'CREATE TABLE `poller_output_boost_',
        'prepare-create' => 'CREATE TABLE IF NOT EXISTS poller_output_boost_local_data_ids',
        'prepare-engine' => 'ALTER TABLE poller_output_boost_local_data_ids',
        'prepare-reset' => 'TRUNCATE TABLE poller_output_boost_local_data_ids',
    );
    if (isset($failures[getenv('BOOST_MODE')]) && str_starts_with($sql, $failures[getenv('BOOST_MODE')])) {
        return false;
    }
    if (strpos($sql, 'DROP TABLE') !== false) {
        if (strpos(getenv('BOOST_MODE'), 'master-success') === 0) {
            $GLOBALS['settings_written']['dropped_archive'] = $sql;
            return true;
        }
        throw new RuntimeException('Archive cleanup after failed preparation');
    }
    return true;
}
function db_execute_prepared(...$args)
{
    if (isset($GLOBALS['fixture_prepared'])) {
        return ($GLOBALS['fixture_prepared'])((string) $args[0]);
    }
    if (getenv('BOOST_MODE') === 'child-valid' && str_contains((string) ($args[0] ?? ''), 'INSERT INTO poller_output_boost_processes')) {
        file_put_contents(getenv('BOOST_FIXTURE') . '/child-status.json', json_encode($args[1]));
    }
    if (getenv('BOOST_MODE') === 'prepare-assign' && str_contains((string) ($args[0] ?? ''), 'INSERT IGNORE INTO poller_output_boost_local_data_ids')) {
        return false;
    }
    if (($args[0] ?? '') === 'SET @boost_child_session = ?') {
        $GLOBALS['session_token'] = $args[1][0];
        return getenv('BOOST_MODE') !== 'output-session-set';
    }
    if (getenv('BOOST_MODE') === 'output-legacy-lock' && str_contains((string) ($args[0] ?? ''), 'DELETE')) {
        $GLOBALS['legacy_deletes'] = ($GLOBALS['legacy_deletes'] ?? 0) + 1;
    }
    return true;
}
if ($mode === 'shutdown') {
    // Launch during normal execution, as the master does, so its registered
    // cleanup precedes the final coverage collector and owns live children.
    $debug = true;
    $children = boost_launch_children(str_repeat('a', 32), array('poller_output_boost_arch_fixture'), array(
        1 => array('total_rows' => 1, 'data_sources' => 1),
        2 => array('total_rows' => 1, 'data_sources' => 1),
    ));
    file_put_contents($fixture . '/result.json', json_encode(array(null, array_column($children, 'pid'))));
    return;
}
if ($mode === 'master-success-queue' && !class_exists(\Kadupul\Graphing\Domain\BoostArchiveSet::class)) {
    require_once dirname(__DIR__, 2) . '/src/Graphing/Domain/BoostArchiveSet.php';
}
register_shutdown_function(function () use ($fixture, $mode) {
    if (in_array($mode, array('child-invalid', 'child-valid'), true)) {
        return;
    }
    if ($mode === 'helpers') {
        // Failure branches of the real helpers, each against its own database stub.
        $results = array();
        $results['drop-invalid'] = boost_drop_owned_archives(array('poller_output_boost'));
        $GLOBALS['fixture_execute'] = static fn(string $sql): bool => !str_starts_with($sql, 'DROP TABLE');
        $results['drop-failed'] = boost_drop_owned_archives(array('poller_output_boost_arch_1'));
        $results['launch-invalid'] = boost_launch_children(str_repeat('a', 32), array(), array());
        // The first archive name is taken, the next CREATE loses a race to a
        // concurrent creator of the same name, and the one after that fails.
        $GLOBALS['fixture_exists'] = static fn(string $table): bool => $table === ($GLOBALS['first_archive'] ??= $table)
            || $table === ($GLOBALS['raced'] ?? null);
        $GLOBALS['fixture_execute'] = static function (string $sql): bool {
            if (preg_match('/^CREATE TABLE `([^`]+)`/', $sql, $match) === 1) {
                $GLOBALS['raced'] ??= $match[1];
            }

            return false;
        };
        $results['rotate-create'] = boost_rotate_output_table();
        unset($GLOBALS['fixture_exists']);
        $GLOBALS['fixture_execute'] = static fn(string $sql): bool => str_starts_with($sql, 'CREATE');
        $results['rotate-cleanup'] = boost_rotate_output_table();
        $GLOBALS['fixture_execute'] = static fn(string $sql): bool => !str_starts_with($sql, 'RENAME');
        $results['rotate-rename'] = boost_rotate_output_table();
        $GLOBALS['fixture_exists'] = static fn(string $table): bool => true;
        $results['rotate-exhausted'] = boost_rotate_output_table();
        unset($GLOBALS['fixture_exists'], $GLOBALS['fixture_execute']);

        // The row budget claims whole archives in name order, always the oldest,
        // and stops at the first that no longer fits; each count reads at most
        // one row past what is left of the budget.
        $budget = static function (array $rows, int $budget): array {
            $GLOBALS['fixture_rows'] = $rows;
            $GLOBALS['counted'] = array();
            $tables = array_combine(array_keys($rows), array_keys($rows));
            $claimed = boost_claim_row_budget($tables, $budget);
            unset($GLOBALS['fixture_rows']);

            return array($claimed === false ? false : array_values($claimed), array_map(static fn(string $sql): string => preg_replace('/.*LIMIT (\d+).*/', '$1', $sql), $GLOBALS['counted']));
        };
        $results['budget-off'] = $budget(array('poller_output_boost_arch_1' => 9, 'poller_output_boost_arch_2' => 9), 0);
        $results['budget-fit'] = $budget(array('poller_output_boost_arch_1' => 2, 'poller_output_boost_arch_2' => 3, 'poller_output_boost_arch_3' => 4), 5);
        $results['budget-next-too-big'] = $budget(array('poller_output_boost_arch_1' => 3, 'poller_output_boost_arch_2' => 3), 5);
        $results['budget-oldest-too-big'] = $budget(array('poller_output_boost_arch_1' => 6, 'poller_output_boost_arch_2' => 1), 5);
        $results['budget-setting'] = array_map('boost_row_budget_setting', array('1000000', ' 5 ', '', '0', '-3', '1,000,000', '1e6', '99999999999999999999', PHP_INT_MAX, null));
        $results['budget-empty'] = $budget(array('poller_output_boost_arch_1' => 0, 'poller_output_boost_arch_2' => 0), 5);

        // A partition with an inconsistent measured workload is never started.
        $children = boost_launch_children(str_repeat('a', 32), array('poller_output_boost_arch_1'), array(1 => array('total_rows' => 1, 'data_sources' => 0)));
        $results['launch-workload'] = array_map(static fn(array $child): array => array($child['process'], $child['exit']), $children);

        // Carry-forward refuses invalid ownership and a failed listing, and
        // returns samples to the oldest archive the run did not claim.
        $results['carry-invalid'] = boost_carry_forward_failed_sources(array(7 => array('path' => '', 'reason' => null)), array('settings'));
        $GLOBALS['fixture_archives'] = false;
        $results['carry-listing'] = boost_carry_forward_failed_sources(array(7 => array('path' => '', 'reason' => null)), array('poller_output_boost_arch_1'));
        $GLOBALS['fixture_archives'] = array('poller_output_boost_arch_1', 'poller_output_boost_arch_2', 'poller_output_boost_arch_3');
        $carried = array();
        $GLOBALS['fixture_prepared'] = static function (string $sql) use (&$carried): bool {
            $carried[] = preg_replace('/\s+/', ' ', $sql);

            return true;
        };
        $results['carry-newer'] = boost_carry_forward_failed_sources(array(7 => array('path' => '', 'reason' => null)), array('poller_output_boost_arch_1'));
        $results['carry-target'] = $carried;
        unset($GLOBALS['fixture_archives'], $GLOBALS['fixture_prepared']);

        // Metadata: a failed read, and a source whose fields have no RRD name.
        $GLOBALS['fixture_assoc_prepared'] = static fn(string $sql): bool => false;
        $results['metadata-failed'] = boost_get_rrd_metadata_batch(0, 7, 1);
        $GLOBALS['fixture_assoc_prepared'] = static fn(string $sql): array => str_contains($sql, 'poller_output_boost_local_data_ids')
            ? array(array('local_data_id' => 7, 'data_source_name' => 'value', 'rrd_name' => '', 'rrd_path' => '/rra/7.rrd'))
            : array();
        $results['metadata-null'] = boost_get_rrd_metadata_batch(0, 7, 1);

        // Worker ranges with legacy RRDtool locking.
        $GLOBALS['fixture_legacy'] = true;
        $GLOBALS['start'] = time();
        $GLOBALS['max_run_duration'] = 60;
        $results['range-invalid'] = boost_process_local_data_ids(-1, 7, 1, null, array('poller_output_boost_arch_1'));
        $row = static fn(int $id, int $time): array => array('local_data_id' => $id, 'data_template_id' => 1, 'rrd_name' => 'value', 'timestamp' => (string) $time, 'output' => '1');
        $GLOBALS['fixture_assoc'] = static fn(string $sql) => str_contains($sql, 'UNION ALL') ? array($row(7, 1700000000)) : false;
        $GLOBALS['fixture_assoc_prepared'] = static fn(string $sql) => str_contains($sql, 'poller_output_boost_local_data_ids') ? false : array();
        $results['range-metadata'] = boost_process_local_data_ids(0, 8, 1, null, array('poller_output_boost_arch_1', 'poller_output_boost_arch_2'));
        // A source whose metadata row names no file or field was removed: all its rows are skipped.
        $GLOBALS['fixture_assoc'] = static fn(string $sql) => array($row(7, 1700000000), $row(7, 1700000300));
        $GLOBALS['fixture_assoc_prepared'] = static fn(string $sql) => str_contains($sql, 'poller_output_boost_local_data_ids')
            ? array(array('local_data_id' => 7, 'data_source_name' => 'old', 'rrd_name' => 'other', 'rrd_path' => ''))
            : array();
        $GLOBALS['fixture_lock'] = static fn(): int => 1;
        $results['range-removed'] = boost_process_local_data_ids(0, 8, 1, null, array('poller_output_boost_arch_1'));
        // The lock for the next source cannot be taken after the first one was.
        $locks = 0;
        $GLOBALS['fixture_lock'] = static function () use (&$locks): int {
            return ++$locks === 1 ? 1 : 0;
        };
        $results['range-lock'] = boost_process_local_data_ids(0, 8, 1, null, array('poller_output_boost_arch_1'));
        unset($GLOBALS['fixture_assoc'], $GLOBALS['fixture_assoc_prepared'], $GLOBALS['fixture_lock'], $GLOBALS['fixture_legacy']);
        file_put_contents($fixture . '/result.json', json_encode(array('results' => $results, 'log' => $GLOBALS['settings_written']['log'] ?? array())));

        return;
    }
    if (in_array($mode, array('prepare-failure','archive-retry'), true) || strpos($mode, 'master-') === 0 || strpos($mode, 'prepare-') === 0) {
        file_put_contents($fixture . '/result.json', json_encode($GLOBALS['settings_written']));
        return;
    }

    if (strpos($mode, 'output-') === 0) {
        $GLOBALS['start'] = time();
        $GLOBALS['max_run_duration'] = 60;
        $archives = $mode === 'output-archives' ? array() : array('poller_output_boost_arch_pending');
        $empty = $mode === 'output-empty';
        $result = boost_output_rrd_data(1, $empty ? 0 : 1, $empty ? 0 : 1, $archives);
        if ($mode === 'output-legacy-lock') {
            file_put_contents($fixture . '/result.json', json_encode(array($result, !empty($GLOBALS['closed_writer']), $GLOBALS['legacy_lock_attempts'] ?? 0, $GLOBALS['legacy_deletes'] ?? 0)));
        } else {
            file_put_contents($fixture . '/result.json', json_encode(array($result, !empty($GLOBALS['closed_writer']))));
        }
        return;
    }

    $GLOBALS['debug'] = true;
    $children = boost_launch_children(str_repeat('a', 32), array('poller_output_boost_arch_fixture'), array(
        1 => array('total_rows' => 1, 'data_sources' => 1),
        2 => array('total_rows' => 1, 'data_sources' => 1),
    ));
    $pids = array_column($children, 'pid');
    if ($mode === 'launch-failure') {
        $children[] = array('process' => false, 'child' => 3, 'pid' => 0);
    }
    $start = hrtime(true);
    $result = boost_wait_children($children, 1);
    $write = boost_process_output(1, array(array(1700000060, 42)), 'fixture.rrd', array('value' => true), false);
    file_put_contents($fixture . '/result.json', json_encode(array($result, $pids, (hrtime(true) - $start) / 1000000000, $write)));
});
