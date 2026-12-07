<?php

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

$fixture = getenv('BOOST_FIXTURE');
$mode = getenv('BOOST_MODE');
$config = array('base_path' => $fixture, 'library_path' => $fixture . '/lib');
$writes = array();
$updates = array();
$messages = array();
$dead_letters = array();
$metadata_fallbacks = 0;
define('COPYRIGHT_YEARS', '2026');
define('BOOST_TIMER_START', 0);
define('BOOST_TIMER_END', 1);
define('SQL_NO_CACHE', '');
define('POLLER_VERBOSITY_HIGH', 4);
define('POLLER_VERBOSITY_NONE', 1);
require_once dirname(__DIR__) . '/Helpers/PhpSource.php';
eval(test_php_function_source(file_get_contents(dirname(__DIR__, 2) . '/lib/functions.php'), 'array_rekey'));
foreach (array('boost_is_valid_archive_table', 'boost_parse_archive_table_list') as $function) {
    eval(test_php_function_source(file_get_contents(dirname(__DIR__, 2) . '/lib/boost.php'), $function));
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
    $GLOBALS['messages'][] = $message;
}
function boost_debug(...$args) {}
function boost_timer(...$args) {}
function read_config_option($key)
{
    if ($key === 'path_boost_log') {
        return '';
    }
    return $key === 'boost_rrd_update_string_length' && $GLOBALS['mode'] === 'split-failure' ? 1 : 1000;
}
function get_installed_rrdtool_version()
{
    return '1.7';
}
function get_rrdtool_version(...$args)
{
    return '1.7';
}
function cacti_version_compare($a, $b, $operator)
{
    return version_compare($a, $b, $operator);
}
function boost_error_handler($number, $message)
{
    throw new RuntimeException($message);
}
function boost_get_arch_table_names(...$args)
{
    return $GLOBALS['mode'] === 'archive-failure' ? false : array('poller_output_boost_arch_fixture');
}
function boost_get_rrd_filename_and_template($id, $data_template_id = null)
{
    $GLOBALS['metadata_fallbacks']++;
    // A lookup that failed with the session is not a removed data source.
    if ($GLOBALS['mode'] === 'lookup-failure' && $id === 42) {
        return false;
    }
    if ($GLOBALS['mode'] === 'deleted-source' && $id === 42) {
        return array('rrd_template' => '', 'rrd_path' => '');
    }
    return array('rrd_template' => $GLOBALS['mode'] === 'finite-sample' ? 'value:peer' : 'value', 'rrd_path' => 'sample-' . $id . '.rrd');
}
function db_fetch_assoc_prepared($sql, $params = array())
{
    if (str_contains($sql, 'FROM poller_output_boost_local_data_ids AS bpt')) {
        $ids = $GLOBALS['mode'] === 'finite-sample' ? array(42) : array(42, 43);
        if (in_array($GLOBALS['mode'], array('lookup-failure', 'deleted-source'), true)) {
            $ids = array(43);
        }
        $rows = array();
        foreach ($ids as $id) {
            foreach ($GLOBALS['mode'] === 'finite-sample' ? array('value', 'peer') : array('value') as $name) {
                $rows[] = array('local_data_id' => $id, 'data_source_name' => $name, 'rrd_name' => $name, 'rrd_path' => 'sample-' . $id . '.rrd');
            }
        }

        return $rows;
    }
    if ($GLOBALS['mode'] === 'finite-sample') {
        if (str_contains($sql, 'poller_data_template_field_mappings')) {
            return array(array('keyname' => '1_cached', 'data_source_name' => 'value'), array('keyname' => '1_peer', 'data_source_name' => 'peer'));
        }
        if (str_contains($sql, 'dif.data_name')) {
            return array(array('data_name' => 'uncached', 'data_source_name' => 'value'), array('data_name' => 'peer', 'data_source_name' => 'peer'));
        }
    }
    return array();
}
function db_fetch_assoc($sql)
{
    if ($GLOBALS['mode'] === 'finite-sample') {
        $sample = getenv('BOOST_SAMPLE');
        $format = getenv('BOOST_FORMAT');
        $first = array('local_data_id' => 42, 'data_template_id' => 1, 'timestamp' => '1699999800', 'rrd_name' => $format === 'scalar' ? 'value' : '', 'output' => $format === 'scalar' ? $sample : $format . ':' . $sample . ' peer:7');
        return $format === 'scalar' ? array($first, array_replace($first, array('rrd_name' => 'peer', 'output' => '7'))) : array($first);
    }
    if ($GLOBALS['mode'] === 'multi') {
        // Templated and untemplated sources, each with unmapped MULTI and invalid output.
        return array(
            array('local_data_id' => 42, 'data_template_id' => 1, 'timestamp' => '1699999800', 'rrd_name' => '', 'output' => 'in:21 out:5'),
            array('local_data_id' => 43, 'data_template_id' => 0, 'timestamp' => '1699999800', 'rrd_name' => '', 'output' => 'in:22'),
            array('local_data_id' => 44, 'data_template_id' => 1, 'timestamp' => '1699999800', 'rrd_name' => '', 'output' => 'garbage'),
            array('local_data_id' => 45, 'data_template_id' => 0, 'timestamp' => '1699999800', 'rrd_name' => '', 'output' => 'garbage'),
        );
    }
    return array(
        array('local_data_id' => 42, 'data_template_id' => 1, 'timestamp' => '1699999800', 'rrd_name' => 'value', 'output' => '21'),
        array('local_data_id' => in_array($GLOBALS['mode'], array('next-id-failure', 'lookup-failure', 'deleted-source'), true) ? 43 : 42,
            'data_template_id' => 1, 'timestamp' => '1699999860', 'rrd_name' => 'value', 'output' => '22')
    );
}
function db_execute($sql)
{
    $GLOBALS['writes'][] = array($sql, array());
    return true;
}
function db_execute_prepared($sql, $params)
{
    $GLOBALS['writes'][] = array($sql, $params);
    if (str_contains($sql, 'DELETE FROM poller_output_boost_arch_')) {
        return $GLOBALS['mode'] !== 'delete-failure';
    }
    if (str_contains($sql, 'INSERT IGNORE INTO `poller_output_boost`')) {
        return $GLOBALS['mode'] !== 'carry-failure';
    }
    return $GLOBALS['mode'] !== 'assignment-failure';
}
function rrdtool_last_rejection()
{
    // RRDtool refuses the first source's schema; a lost reply has no reason.
    return $GLOBALS['mode'] === 'last-failure' ? null : "unknown DS name 'value'";
}
function rrdtool_rejection_is_permanent($reason)
{
    return false;
}
// The move is covered by the database contract; this boundary records the request.
function poller_dead_letter_rejected($id, $path, $reason, $tables)
{
    $GLOBALS['dead_letters'][] = array($id, $path, $reason, $tables);
    return 0;
}
function boost_rrdtool_function_update($id, $path, $template, $output, $pipe)
{
    $GLOBALS['updates'][] = array($id, $template, $output);
    // Only the first data source fails; a later one must still be written.
    return in_array($GLOBALS['mode'], array('next-id-failure', 'split-failure', 'last-failure', 'carry-failure'), true) && $id === 42 ? 'ERROR injected' : 'OK';
}
register_shutdown_function(function () use ($fixture) {
    $GLOBALS['get_memory'] = false;
    $handler = function () {
        throw new RuntimeException('Unexpected warning');
    };
    set_error_handler($handler);
    $result = boost_process_local_data_ids(0, 43, 2, false, array('poller_output_boost_arch_fixture'));
    $restored = set_error_handler($handler) === $handler;
    restore_error_handler();
    file_put_contents($fixture . '/result.json', json_encode(array(
        'result' => $result, 'writes' => $GLOBALS['writes'], 'updates' => $GLOBALS['updates'], 'handler_restored' => $restored,
        'messages' => $GLOBALS['messages'], 'dead_letters' => $GLOBALS['dead_letters'], 'metadata_fallbacks' => $GLOBALS['metadata_fallbacks']
    )));
});
