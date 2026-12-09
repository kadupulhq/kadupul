#!/usr/bin/env php
<?php

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
} else {
    declare(ticks=100);
}

ini_set('output_buffering', 'Off');

require(__DIR__ . '/include/cli_check.php');
require_once($config['base_path'] . '/lib/poller.php');
require_once($config['base_path'] . '/lib/boost.php');
require_once($config['base_path'] . '/lib/dsstats.php');

/*  display_version - displays version information */
function display_version()
{
    $version = get_cacti_version();
    print "Kadupul Boost RRD Update Poller, Version $version " . COPYRIGHT_YEARS . "\n";
}

/*	display_help - displays the usage of the function */
function display_help()
{
    display_version();

    print "\nusage: poller_recovery.php [--verbose] [--force] [--debug]\n\n";
    print "Kadupul's Remote Poller Recovery Script.  This poller will transfer all offline boost records\n";
    print "to the Main Kadupul Pollers boost table\n";
    print "Optional:\n";
    print "    --verbose - Show details logs at the command line\n";
    print "    --force   - Force the execution of a update process\n";
    print "    --debug   - Display verbose output during execution\n\n";
}

function sig_handler($signo)
{
    switch ($signo) {
        case SIGTERM:
        case SIGINT:
            cacti_log('RECOVERY WARNING: Recovery Poller terminated by user', false, 'POLLER');

            /* tell the main poller that we are done */
            db_execute("REPLACE INTO settings (name, value) VALUES ('boost_poller_status', 'terminated - end time:" . date('Y-m-d G:i:s') . "')");

            exit;
            break;
        default:
            /* ignore all other signals */
    }

}

function debug($string)
{
    global $debug;

    if ($debug) {
        print trim($string) . "\n";
    }
}

/**
 * Deliver one recovery batch and remove only rows that were acknowledged remotely.
 *
 * @param array $rows Buffered samples selected for this batch.
 * @param int $max_allowed_packet Remote database packet limit.
 * @param mixed $remote_db_cnn_id Remote database connection.
 * @param mixed $local_db_cnn_id Local database connection.
 * @param int $records_inserted Number of rows in successful insert packets.
 * @param string $source_table Allowlisted local queue being acknowledged.
 *
 * @return bool Whether every packet was delivered and its matching local row removed.
 */
function poller_recovery_transfer_rows(array $rows, int $max_allowed_packet, $remote_db_cnn_id, $local_db_cnn_id, int &$records_inserted, string $source_table = 'poller_output_boost'): bool
{
    if (!in_array($source_table, array('poller_output_boost', 'poller_output'), true)) {
        return false;
    }

    // A non-object handle would silently select the default (local) database.
    if (!is_object($remote_db_cnn_id) || !is_object($local_db_cnn_id)) {
        cacti_log('RECOVERY: A database connection is unavailable; samples were retained.', false, 'POLLER');

        return false;
    }

    if ($max_allowed_packet < 1) {
        $max_allowed_packet = 1000000;
    }

    $sql_prefix = 'INSERT INTO poller_output_boost (local_data_id, rrd_name, time, output) VALUES ';
    $sql_suffix = ' ON DUPLICATE KEY UPDATE output=VALUES(output)';
    // Include the SQL envelope and the protocol command byte in every packet.
    $overhead = strlen($sql_prefix) + strlen($sql_suffix) + 1;
    $packet_size = $overhead;
    $sql_array = array();

    foreach ($rows as $row) {
        $sql = '(' . (int) $row['local_data_id'] . ',' . db_qstr($row['rrd_name'], $remote_db_cnn_id) . ',' . db_qstr($row['time'], $remote_db_cnn_id) . ',' . db_qstr($row['output'], $remote_db_cnn_id) . ')';
        $sql_size = strlen($sql);

        if ($overhead + $sql_size > $max_allowed_packet) {
            cacti_log('RECOVERY: A buffered sample exceeds max_allowed_packet; local samples were retained.', false, 'POLLER');

            return false;
        }

        if (cacti_sizeof($sql_array) > 0 && ($packet_size + 1 + $sql_size) > $max_allowed_packet) {
            $record_count = cacti_sizeof($sql_array);

            cacti_log('RECOVERY: Writing ' . $record_count . ' records (' . $packet_size . ' bytes) to main (partial).', false, 'POLLER');

            if (db_execute($sql_prefix . implode(',', $sql_array) . $sql_suffix, true, $remote_db_cnn_id) === false) {
                cacti_log('RECOVERY: Partial packet delivery failed; local samples were retained.', false, 'POLLER');

                return false;
            }

            $records_inserted += $record_count;
            $sql_array = array();
            $packet_size = $overhead;
        }

        $packet_size += $sql_size + (cacti_sizeof($sql_array) > 0 ? 1 : 0);
        $sql_array[] = $sql;
    }

    if (cacti_sizeof($sql_array) > 0) {
        $record_count = cacti_sizeof($sql_array);

        cacti_log('RECOVERY: Writing ' . $record_count . ' records (' . $packet_size . ' bytes) to main (last slice).', false, 'POLLER');

        if (db_execute($sql_prefix . implode(',', $sql_array) . $sql_suffix, true, $remote_db_cnn_id) === false) {
            cacti_log('RECOVERY: Final packet delivery failed; local samples were retained.', false, 'POLLER');

            return false;
        }

        $records_inserted += $record_count;
    }

    $records_deleted = 0;

    foreach (array_chunk($rows, 250) as $delete_rows) {
        $conditions = array();
        $params     = array();

        foreach ($delete_rows as $row) {
            $conditions[] = '(local_data_id = ? AND rrd_name = ? AND time = ? AND CAST(CONVERT(output USING utf8mb4) AS BINARY) = CAST(CONVERT(? USING utf8mb4) AS BINARY))';
            $params[] = $row['local_data_id'];
            $params[] = $row['rrd_name'];
            $params[] = $row['time'];
            $params[] = $row['output'];
        }

        if (db_execute_prepared('DELETE FROM ' . $source_table . ' WHERE ' . implode(' OR ', $conditions), $params, true, $local_db_cnn_id) === false) {
            cacti_log('RECOVERY: Local acknowledgement cleanup failed; remaining samples were retained for retry.', false, 'POLLER');

            return false;
        }

        $records_deleted += (int) db_affected_rows($local_db_cnn_id);
    }

    if ($records_deleted < cacti_sizeof($rows)) {
        cacti_log('RECOVERY: Acknowledged samples changed before cleanup; remaining samples were retained for retry.', false, 'POLLER');

        return false;
    }

    return true;
}

/* process calling arguments */
$parms = $_SERVER['argv'];
array_shift($parms);

$debug          = false;
$forcerun       = false;
$verbose        = false;
$poller_id      = $config['poller_id'];

if (cacti_sizeof($parms)) {
    foreach ($parms as $parameter) {
        if (strpos($parameter, '=')) {
            list($arg, $value) = explode('=', $parameter);
        } else {
            $arg = $parameter;
            $value = '';
        }

        switch ($arg) {
            case '-d':
            case '--debug':
                $debug = true;
                break;
            case '-f':
            case '--force':
                $forcerun = true;
                break;
            case '--verbose':
                $verbose = true;
                break;
            case '--version':
            case '-V':
            case '-v':
                display_version();
                exit;
            case '--help':
            case '-H':
            case '-h':
                display_help();
                exit;
            default:
                print 'ERROR: Invalid Parameter ' . $parameter . "\n\n";
                display_help();
                exit;
        }
    }
}

global $local_db_cnn_id, $remote_db_cnn_id;

if (!is_object($local_db_cnn_id) || !is_object($remote_db_cnn_id)) {
    cacti_log('RECOVERY: Database connection unavailable; recovery samples were retained.', false, 'POLLER');

    exit(1);
}

$recovery_pid = db_fetch_cell("SELECT value FROM settings WHERE name='recovery_pid'", '', true, $local_db_cnn_id);
$packet_data  = db_fetch_row("SHOW GLOBAL VARIABLES LIKE 'max_allowed_packet'", true, $remote_db_cnn_id);

if (isset($packet_data['Value'])) {
    $max_allowed_packet = $packet_data['Value'];
} else {
    $max_allowed_packet = 1E6;
}

/* check for an invalid run location */
if ($poller_id == 1) {
    print "ERROR: This command is only to be run on remote Kadupul Data Collectors\n";
    exit(1);
}

/* install signal handlers for UNIX only */
if (function_exists('pcntl_signal')) {
    pcntl_signal(SIGTERM, 'sig_handler');
    pcntl_signal(SIGINT, 'sig_handler');
}

/* take time and log performance data */
$start = microtime(true);

/* configuration variables */
$record_limit = 150000;
$sleep_time   = 1;

/* global counter variables */
$records_inserted = 0;
$recovery_failed  = false;

debug('About to start recovery processing');

if (!empty($recovery_pid)) {
    // False reads as "stale, clear the row and run", so a pid this account cannot
    // signal still counts as stale, as before. The bound keeps a value pid_t cannot
    // hold from narrowing to -1, reading as live, and stopping recovery for good.
    $pid = cacti_process_signalable($recovery_pid, false);
    if ($pid === false) {
        /* we found a stale PID, so we delete it from the table */
        db_execute("DELETE FROM settings WHERE name='recovery_pid'", true, $local_db_cnn_id);

        $run = true;
    } else {
        $run = false;
    }
} else {
    $run = true;
}

if ($run) {
    $my_pid = getmypid();

    cacti_log('RECOVERY: No pid exists, starting recovery process (PID=' . $my_pid . ')!', false, 'POLLER');

    db_execute_prepared(
        'REPLACE INTO settings
        (name, value)
        VALUES ("recovery_pid", ?)',
        array($my_pid),
        true,
        $local_db_cnn_id
    );

    /* let the console know you are in recovery mode */
    db_execute_prepared(
        'UPDATE poller
        SET status = "5"
        WHERE id = ?',
        array($poller_id),
        true,
        $remote_db_cnn_id
    );

    poller_push_reindex_data_to_poller(0, 0, true);

    // Both queues can contain the only copy of an offline sample.
    $source_table = 'poller_output_boost';
    while (true) {
        cacti_log('RECOVERY: Getting max_time for ' . $record_limit . ' records.', false, 'POLLER');

        $max_time = db_fetch_cell("SELECT MAX(time)
			FROM (
				SELECT time
				FROM $source_table
				ORDER BY time ASC
				LIMIT $record_limit
			) AS rs", '', true, $local_db_cnn_id);

        if ($max_time === false) {
            cacti_log('RECOVERY: Unable to read the local queue; recovery remains pending.', false, 'POLLER');
            $recovery_failed = true;

            break;
        } elseif (empty($max_time)) {
            if ($source_table === 'poller_output_boost') {
                $source_table = 'poller_output';
                continue;
            }

            db_execute("DELETE FROM settings WHERE name='recovery_pid'", true, $local_db_cnn_id);

            break;
        } else {
            cacti_log('RECOVERY: Fetching records till time: ' . $max_time . ' from poller DB', false, 'POLLER');

            $rows = db_fetch_assoc_prepared(
                "SELECT *
				FROM $source_table
				WHERE time <= ?
				ORDER BY time ASC, local_data_id ASC",
                array($max_time),
                true,
                $local_db_cnn_id
            );

            if (!is_array($rows) || !cacti_sizeof($rows)) {
                cacti_log('RECOVERY: Unable to fetch the selected samples; recovery remains pending.', false, 'POLLER');
                $recovery_failed = true;

                break;
            }

            if (cacti_sizeof($rows)) {
                if (!poller_recovery_transfer_rows($rows, $max_allowed_packet, $remote_db_cnn_id, $local_db_cnn_id, $records_inserted, $source_table)) {
                    $recovery_failed = true;

                    break;
                }
            }

            sleep($sleep_time);
        }
    }

    if ($recovery_failed) {
        cacti_log('RECOVERY: Delivery stopped after an error. Local recovery samples remain available for retry.', false, 'POLLER');
        cacti_log('RECOVERY STATS: Records:' . $records_inserted, false, 'SYSTEM');

        exit(1);
    }

    /* let the console know you are in online mode */
    db_execute_prepared('UPDATE poller
        SET status="2"
        WHERE id= ?', array($poller_id), false, $remote_db_cnn_id);
} else {
    debug('Recovery process still running, exiting');
    cacti_log('RECOVERY: Recovery process still running for Poller ' . $poller_id . '.  PID is ' . $recovery_pid, false, 'POLLER');
    exit(1);
}

$end = microtime(true);

cacti_log('RECOVERY STATS: Time:' . round($end - $start, 2) . ' Records:' . $records_inserted, false, 'SYSTEM');

exit(0);
