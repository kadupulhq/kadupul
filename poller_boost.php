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
require_once($config['base_path'] . '/lib/rrdcheck.php');
require_once($config['base_path'] . '/lib/rrd.php');

/* get the boost polling cycle */
$max_run_duration = read_config_option('boost_rrd_update_max_runtime');

/* process calling arguments */
$parms = $_SERVER['argv'];
array_shift($parms);

$debug              = false;
$forcerun           = false;
$verbose            = false;
$child              = false;
$run_id             = '';
$archive_table      = '';
$worker_total_rows  = null;
$worker_data_sources = null;

/* for releasing lock on SIGNAL */
$current_lock = false;

global $child, $next_run_time, $archive_table, $current_lock, $boost_run_arch_tables, $boost_worker_workloads;

/** @var array<int, string> Archive tables claimed by this master run. */
$boost_run_arch_tables = array();

/** @var array<int, array{total_rows: int, data_sources: int}> Parent-computed child workloads. */
$boost_worker_workloads = array();

if (cacti_sizeof($parms)) {
    foreach ($parms as $parameter) {
        if (strpos($parameter, '=')) {
            list($arg, $value) = explode('=', $parameter, 2);
        } else {
            $arg = $parameter;
            $value = '';
        }

        switch ($arg) {
            case '--child':
                $child = $value;
                break;
            case '--run':
                $run_id = $value;
                break;
            case '--archive-tables':
                $owned_tables = boost_parse_archive_table_list($value);
                if ($owned_tables !== false) {
                    $boost_run_arch_tables = $owned_tables;
                }
                break;
            case '--total-rows':
                if (preg_match('/^\d+$/D', $value) === 1) {
                    $worker_total_rows = (int) $value;
                }
                break;
            case '--data-sources':
                if (preg_match('/^\d+$/D', $value) === 1) {
                    $worker_data_sources = (int) $value;
                }
                break;
            case '-d':
            case '--debug':
                $debug = true;
                break;
            case '-f':
            case '--force':
                $forcerun = true;
                cacti_log('WARNING: Boost Poller forced by command line.', true, 'BOOST');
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

require_once __DIR__ . '/lib/rrd_maintenance.php';
$queue_remote = (int) ($config['poller_id'] ?? 1) > 1;
$queue_online = ($config['connection'] ?? 'online') === 'online';
if ((!$queue_remote || $queue_online)
    && !rrd_maintenance_poller_preflight(!$queue_remote, $queue_remote ? $remote_db_cnn_id : false)) {
    exit(1);
}

/* install signal handlers for UNIX only */
if (function_exists('pcntl_signal')) {
    pcntl_signal(SIGTERM, 'sig_handler');
    pcntl_signal(SIGINT, 'sig_handler');
}

/* take time and log performance data */
$start = microtime(true);
$start_time = time();
$rrd_updates = -1;
$run_failed = false;

/* let's give this script lot of time to run for ever */
ini_set('max_execution_time', '0');
boost_memory_limit();

if ($child == false) {
    $current_time  = time();

    /* find out if it's time to collect device information
     * support both old and new formats.
     */
    $boost_last_run_time = read_config_option('boost_last_run_time');
    if (!empty($boost_last_run_time) && !is_numeric($boost_last_run_time)) {
        $last_run_time = strtotime($boost_last_run_time);
    } elseif (empty($boost_last_run_time)) {
        $last_run_time = time() - 3600;
    } else {
        $last_run_time = $boost_last_run_time;
    }

    $boost_next_run_time = read_config_option('boost_next_run_time');
    if (!empty($boost_next_run_time) && !is_numeric($boost_next_run_time)) {
        $next_run_time = strtotime($boost_next_run_time);
    } elseif (empty($boost_next_run_time)) {
        $next_run_time = time() + 3600;
    } else {
        $next_run_time = $boost_next_run_time;
    }

    $seconds_offset = boost_interval_seconds();

    $pending_archives = boost_get_arch_table_names();
    $run_now = boost_time_to_run($forcerun, $current_time, $last_run_time, $next_run_time) || cacti_sizeof($pending_archives);

    if ($run_now) {
        /**
         * Check to see if the boost log is enabled and the file exists and
         * is writable.  If it does not exist, create an empty file.
         */
        $debug_log = boost_debug_log_path();
        if ($debug_log != '') {
            if (!file_exists($debug_log)) {
                if (is_writable(dirname($debug_log))) {
                    touch($debug_log);
                } else {
                    cacti_log(sprintf('WARNING: Boost Debug Log %s is not writable.  Change the path to a writable location', $debug_log), true, 'BOOST');
                }
            }
        }

        /**
         * Check to see if there are any poller items to process and if not
         * exit cleanly
         */
        $poller_items = db_fetch_row('SELECT * FROM poller_output_boost LIMIT 1');
        if (!cacti_sizeof($poller_items) && !cacti_sizeof($pending_archives)) {
            cacti_log('INFO: Boost has no items in poller_output_boost to process during this cycle.', true, 'BOOST');
            exit(0);
        }

        /* we will warn if the process is taking extra long */
        if (!register_process_start('boost', 'master', $config['poller_id'], read_config_option('boost_rrd_update_max_runtime') * 3)) {
            exit(0);
        }

        boost_debug('Time to Run Boost, Force Run is ' . ($forcerun ? 'true!' : 'false.'));

        /* Check if processes are running and stop them before claiming archives. */
        if (!boost_kill_running_processes()) {
            set_config_option('boost_poller_status', 'failed - stale workers');
            set_config_option('boost_last_run_time', $last_run_time);
            set_config_option('boost_last_end_time', time());
            cacti_log('ERROR: Boost could not stop every stale worker; archives retained for retry.', true, 'BOOST');
            unregister_process('boost', 'master', $config['poller_id'], getmypid());

            exit(1);
        }

        /* Truncate the rrd_update_counter table */
        db_execute('TRUNCATE TABLE poller_output_boost_processes');

        /* Each run counts only the partitions it started */
        $run_id = bin2hex(random_bytes(16));

        /* Prepare the boost distribution */
        cacti_log('INFO: Boost preparing tables ...', true, 'BOOST');
        $time_start = time();
        $continue = boost_prepare_process_table();
        $time_end = time();
        cacti_log('INFO: Boost prepare tables took ' . ($time_end - $time_start) . ' seconds.', true, 'BOOST');

        /* prune old memory stats */
        boost_prune_memstats();

        /* Launch the boost children */
        if ($continue) {
            if ((int) ($config['poller_id'] ?? 1) === 1 && read_config_option('boost_processing_mode') === 'queue') {
                $expected_children = count($boost_worker_workloads);
                $deadline = hrtime(true) + max(1, (int) read_config_option('boost_rrd_update_max_runtime')) * 3 * 1000000000;
                $children_ok = false;

                cacti_log('INFO: Boost queueing ' . $expected_children . ' partitions ...', true, 'BOOST');

                /* sig_handler() exits, which skips the finally below. Clear only
                 * our own value so a newer master's run is never wiped. Registered
                 * before the value is set so a signal in between cannot leave it. */
                $clear_active_run = function () use ($run_id) {
                    if (read_config_option('boost_active_run', true) === $run_id) {
                        set_config_option('boost_active_run', '');
                    }
                };
                register_shutdown_function($clear_active_run);

                /* A worker only runs a partition of the run named here. One that
                 * passed this check just before the clear below may still start a
                 * child for this run. That is safe: its status row carries the old
                 * run id and no later run counts it, the archives it touches stay
                 * until a run verifies them, and the next master ends running
                 * boost children (boost_kill_running_processes covers every
                 * boost task, including queue-started children). */
                set_config_option('boost_active_run', $run_id);

                try {
                    boost_dispatch_partitions($run_id, $boost_worker_workloads, $boost_run_arch_tables, $config['base_path']);

                    while (true) {
                        $reported = (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM poller_output_boost_processes WHERE run_id = ?', array($run_id));

                        if ($reported >= $expected_children) {
                            $children_ok = true;
                            break;
                        }

                        /* The count above also runs once after the deadline. */
                        if (hrtime(true) >= $deadline) {
                            break;
                        }

                        sleep(1);
                    }

                    if (!$children_ok) {
                        cacti_log($reported === 0
                            ? 'ERROR: no Boost queue worker reported; run "bin/console messenger:consume boost"'
                            : 'ERROR: Boost queue run timed out: ' . $reported . ' of ' . $expected_children . ' partitions reported; check "bin/console messenger:consume boost" worker capacity and logs.', true, 'BOOST');
                    }
                } catch (\Throwable $e) {
                    cacti_log('ERROR: Boost could not queue its partitions (' . $e::class . '); archives retained for retry.', true, 'BOOST');
                } finally {
                    $clear_active_run();
                }
            } else {
                cacti_log('INFO: Boost spawning child processes ...', true, 'BOOST');
                $children = boost_launch_children($run_id, $boost_run_arch_tables, $boost_worker_workloads);
                $expected_children = count($children);
                $children_ok = boost_wait_children($children, max(1, (int) read_config_option('boost_rrd_update_max_runtime')) * 3);
            }

            cacti_log('INFO: Boost last child processes ended.', true, 'BOOST');

            /* A sum alone hides a failed child behind successful updates. */
            $failed_children = db_fetch_cell_prepared('SELECT COUNT(*) FROM poller_output_boost_processes WHERE run_id = ? AND status < 0', array($run_id));
            $rrd_updates = db_fetch_cell_prepared('SELECT COALESCE(SUM(CAST(status AS SIGNED)), 0) FROM poller_output_boost_processes WHERE run_id = ?', array($run_id));
            $reported_children = db_fetch_cell_prepared('SELECT COUNT(*) FROM poller_output_boost_processes WHERE run_id = ?', array($run_id));
            $run_failed = !$children_ok || !is_numeric($reported_children) || (int) $reported_children !== $expected_children
                || !($failed_children === 0 || $failed_children === '0')
                || !is_numeric($rrd_updates) || $rrd_updates < 0;

            if (!$run_failed) {
                cacti_log('INFO: Boost removing archive tables ...', true, 'BOOST');
                $run_failed = !boost_drop_owned_archives($boost_run_arch_tables);
                if (!$run_failed && db_execute('TRUNCATE TABLE poller_output_boost_local_data_ids') === false) {
                    cacti_log('WARNING: Boost could not reset its completed data source assignment table.', true, 'BOOST');
                }
            }

            if ($run_failed) {
                set_config_option('boost_poller_status', 'failed - end time:' . date('Y-m-d H:i:s'));
                set_config_option('boost_last_run_time', $last_run_time);
                cacti_log('ERROR: Boost child failure or unverifiable results; owned archives retained for retry.', true, 'BOOST');
            } else {
                set_config_option('boost_poller_status', 'complete - end time:' . date('Y-m-d H:i:s'));
                set_config_option('boost_last_run_time', $current_time);
                boost_log_statistics((int) $rrd_updates);
                $next_run_time = $current_time + $seconds_offset;

                /* As before, the bottom hooks follow archive removal and only a run that wrote samples. */
                if ($rrd_updates > 0) {
                    dsstats_boost_bottom();
                    rrdcheck_boost_bottom();
                    api_plugin_hook('boost_poller_bottom');
                }
            }
        } else {
            $run_failed = true;
            set_config_option('boost_poller_status', 'failed - preparation');
            set_config_option('boost_last_run_time', $last_run_time);
            cacti_log('ERROR: Boost preparation failed; archives retained for retry.', true, 'BOOST');
        }

        cacti_log('INFO: Boost unregistering master process', true, 'BOOST');

        unregister_process('boost', 'master', $config['poller_id'], getmypid());

        /* log the end time of the process */
        set_config_option('boost_last_end_time', time());
    } else {
        set_config_option('boost_poller_status', 'complete');
    }

    /* store the next run time so that people understand */
    if (!$run_failed && ($rrd_updates > 0 || $rrd_updates == -1)) {
        if (empty($next_run_time)) {
            $next_run_time = time() + $seconds_offset;
        }

        set_config_option('boost_next_run_time', $next_run_time);
    }

    boost_purge_cached_png_files($forcerun);

    exit($run_failed ? 1 : 0);
} else {
    cacti_log('INFO: Boost register child process ' . $child, true, 'BOOST');

    if (preg_match('/^[0-9a-f]{32}$/D', $run_id) !== 1 || (int) $child < 1
        || !cacti_sizeof($boost_run_arch_tables) || $worker_total_rows === null || $worker_data_sources === null
        || $worker_total_rows < 0 || $worker_data_sources < 0
        || (($worker_total_rows === 0) !== ($worker_data_sources === 0))) {
        print "ERROR: Boost child requires a valid run, partition, archive ownership and measured workload from the master process.\n";
        exit(1);
    }

    /* we will warn if the process is taking extra long */
    if (!register_process_start('boost', 'child', $child, read_config_option('boost_rrd_update_max_runtime') * 3)) {
        exit(0);
    }

    /* output all the rrd data to the rrd files */
    $rrd_updates = boost_output_rrd_data((int) $child, $worker_total_rows, $worker_data_sources, $boost_run_arch_tables);
    if ($rrd_updates === false) {
        $rrd_updates = -1;
    }

    db_execute_prepared(
        'INSERT INTO poller_output_boost_processes
        (run_id, process_handler, status) VALUES (?, ?, ?)
        ON DUPLICATE KEY UPDATE status = VALUES(status)',
        array($run_id, (int) $child, $rrd_updates)
    );

    boost_log_child_statistics($rrd_updates, $child);

    unregister_process('boost', 'child', $child);

    exit($rrd_updates < 0 ? 1 : 0);
}

/** Release the current Boost registration and legacy lock after a signal. */
function sig_handler($signo)
{
    global $child, $config, $current_lock;

    switch ($signo) {
        case SIGTERM:
        case SIGINT:
            cacti_log('WARNING: Boost Poller terminated by user', true, 'BOOST');

            /* tell the main poller that we are done */
            set_config_option('boost_poller_status', 'terminated - end time:' . date('Y-m-d H:i:s'));

            if ($child) {
                unregister_process('boost', 'child', $child, getmypid());
            } else {
                unregister_process('boost', 'master', $config['poller_id'], getmypid());
            }

            exit;
            break;
        default:
            /* ignore all other signals */
    }

    if (cacti_version_compare(get_rrdtool_version(), '1.5', '<')) {
        if ($current_lock !== false && $child) {
            db_execute("SELECT RELEASE_LOCK('boost.single_ds.$current_lock')");
        } elseif (!$child) {
            db_execute("SELECT RELEASE_ALL_LOCKS()");
        }
    }
}

/**
 * Hand the run's measured partitions and immutable archive ownership to Messenger.
 *
 * @param array<int, array{total_rows: int, data_sources: int}> $workloads
 * @param array<int, string> $archive_tables
 */
function boost_dispatch_partitions(string $run_id, array $workloads, array $archive_tables, string $base_path): void
{
    $archives = new \Kadupul\Graphing\Domain\BoostArchiveSet(array_values($archive_tables));
    $kernel = require $base_path . '/config/bootstrap.php';

    try {
        $kernel->boot();
        $kernel->getContainer()->get(\Kadupul\Graphing\Infrastructure\Symfony\BoostPartitionDispatcher::class)
            ->dispatch($run_id, $workloads, $archives);
    } finally {
        $kernel->shutdown();
    }
}

/**
 * Drop exactly the immutable archive set claimed by a completed run.
 *
 * @param array<int, string> $archive_tables
 */
function boost_drop_owned_archives(array $archive_tables): bool
{
    $owned = boost_parse_archive_table_list(implode(',', $archive_tables));
    if ($owned === false) {
        cacti_log('ERROR: Boost refusing to drop an invalid archive ownership set.', true, 'BOOST');

        return false;
    }

    foreach ($owned as $table) {
        cacti_log('INFO: Boost removing owned archive table: ' . $table, true, 'BOOST');
    }

    $quoted = '`' . implode('`, `', $owned) . '`';
    if (db_execute('DROP TABLE IF EXISTS ' . $quoted) === false) {
        cacti_log('ERROR: Boost could not drop its completed archive ownership set.', true, 'BOOST');

        return false;
    }

    return true;
}

/**
 * Stop stale Boost tasks and verify they exited before claiming archives.
 *
 * @return bool True only when no previous Boost process remains alive
 */
function boost_kill_running_processes()
{
    $processes = db_fetch_assoc_prepared(
        'SELECT *
        FROM processes
        WHERE tasktype = "boost"
        AND pid != ?',
        array(getmypid())
    );

    $remaining = array();
    foreach ($processes as $p) {
        if (!cacti_process_still_running($p['pid'])) {
            unregister_process($p['tasktype'], $p['taskname'], $p['taskid'], $p['pid']);

            continue;
        }

        cacti_log(sprintf('WARNING: Stopping Boost %s PID %d before another boost process starts.', ucfirst($p['taskname']), $p['pid']), true, 'BOOST');
        if (!cacti_process_kill($p['pid'], SIGTERM, 'BOOST') && !cacti_process_kill_denied($p['pid'])) {
            unregister_process($p['tasktype'], $p['taskname'], $p['taskid'], $p['pid']);

            continue;
        }
        $remaining[(string) $p['pid']] = $p;
    }

    $deadline = hrtime(true) + 5000000000;
    while ($remaining && hrtime(true) < $deadline) {
        foreach ($remaining as $pid => $p) {
            if (!cacti_process_still_running($pid)) {
                unregister_process($p['tasktype'], $p['taskname'], $p['taskid'], $p['pid']);
                unset($remaining[$pid]);
            }
        }
        if ($remaining) {
            usleep(100000);
        }
    }

    foreach ($remaining as $p) {
        cacti_log(sprintf('ERROR: Boost %s PID %d did not stop; leaving it registered.', ucfirst($p['taskname']), $p['pid']), true, 'BOOST');
    }

    return $remaining === array();
}

/** @return int|false Number of registered native Boost children */
function boost_processes_running()
{
    $running = db_fetch_cell('SELECT COUNT(*)
        FROM processes
        WHERE tasktype = "boost"
        AND taskname = "child"');

    return $running;
}

/**
 * Atomically replace the live Boost queue with a new empty table.
 *
 * A retry in the same second can encounter an archive retained by an earlier
 * run, so table-name collisions advance to another suffix. Other DDL failures
 * fail closed while the live queue remains in place.
 *
 * @return string|false The new archive table, or false when rotation failed
 */
function boost_rotate_output_table()
{
    $base_time = time();

    for ($attempt = 0; $attempt < 64; $attempt++) {
        $suffix = $base_time + $attempt;
        $archive = 'poller_output_boost_arch_' . $suffix;
        $replacement = 'poller_output_boost_' . $suffix;

        if (db_table_exists($archive) || db_table_exists($replacement)) {
            continue;
        }

        if (db_execute('CREATE TABLE `' . $replacement . '` LIKE poller_output_boost') === false) {
            if (db_table_exists($replacement)) {
                continue;
            }

            cacti_log('ERROR: Boost could not create its replacement live output table.', true, 'BOOST');

            return false;
        }

        if (db_execute('RENAME TABLE poller_output_boost TO `' . $archive . '`, `' . $replacement . '` TO poller_output_boost') !== false) {
            cacti_log('INFO: Boost rotated poller_output_boost into archive table: ' . $archive, true, 'BOOST');

            return $archive;
        }

        if (db_execute('DROP TABLE IF EXISTS `' . $replacement . '`') === false) {
            cacti_log('ERROR: Boost could not remove a failed replacement output table.', true, 'BOOST');

            return false;
        }

        if (!(db_table_exists($archive) && db_table_exists('poller_output_boost'))) {
            cacti_log('ERROR: Boost could not atomically rotate the live output table.', true, 'BOOST');

            return false;
        }
    }

    cacti_log('ERROR: Boost could not allocate a unique archive table name.', true, 'BOOST');

    return false;
}

/**
 * Choose the archives one run claims: the oldest tables, in name order, up to
 * the ownership limit and the size of one child argument. Names sort by
 * rotation time, so claiming a contiguous oldest prefix keeps every source's
 * samples in time order across runs; newer archives wait for a later run.
 *
 * @param array<string, string> $tables Valid archive names sorted by name
 * @return array<string, string>
 */
function boost_claim_archive_prefix(array $tables, bool $windows): array
{
    /* BoostArchiveSet::MAX_TABLES and boost_parse_archive_table_list() hold the same limit. */
    $claim_limit = 1024;
    /* Windows limits a whole command line to 32767 characters. */
    $claim_bytes = $windows ? 24576 : 120000;
    $claimed     = array();
    $bytes       = 0;
    foreach ($tables as $key => $table) {
        $bytes += strlen($table) + 1;
        if (count($claimed) >= $claim_limit || $bytes > $claim_bytes) {
            break;
        }
        $claimed[$key] = $table;
    }

    return $claimed;
}

/**
 * Read "Maximum Records" as a row budget. The setting is a free text box, so a
 * value that is not a whole number from 1 up disables the bound, as before
 * the budget existed, rather than becoming a budget of one row ("1,000,000")
 * or a LIMIT that overflows.
 */
function boost_row_budget_setting(mixed $value): int
{
    $budget = filter_var($value, FILTER_VALIDATE_INT, array('options' => array('min_range' => 1, 'max_range' => PHP_INT_MAX - 1)));

    return $budget === false ? 0 : $budget;
}

/**
 * Bound a claim by queued rows: whole archives in name order while their rows
 * fit $budget, and always the oldest, so a table larger than the budget still
 * drains. The budget is "Maximum Records", the queue size that already forces
 * a run, so a backlog above it drains one budget per run instead of failing
 * every run on its deadline. Each count is exact but reads at most one row
 * past what is left of the budget; TABLE_ROWS estimates for InnoDB can be far
 * too low and would let a run claim more than it can finish.
 *
 * @param array<string, string> $tables Valid archive names sorted by name
 * @return array<string, string>|false False when a table cannot be counted
 */
function boost_claim_row_budget(array $tables, int $budget): array|false
{
    if ($budget <= 0) {
        return $tables;
    }

    $claimed = array();
    $rows    = 0;
    foreach ($tables as $key => $table) {
        $remaining = $budget - $rows;
        $count     = db_fetch_cell('SELECT COUNT(*) FROM (SELECT 1 FROM `' . $table . '` LIMIT ' . ($remaining + 1) . ') AS bounded_rows');
        if (!is_numeric($count)) {
            cacti_log('ERROR: Boost could not count the rows of archive table: ' . $table, true, 'BOOST');

            return false;
        }
        if ($claimed !== array() && (int) $count > $remaining) {
            break;
        }
        $claimed[$key] = $table;
        $rows += (int) $count;
        if ($rows >= $budget) {
            break;
        }
    }

    return $claimed;
}

/**
 * Rotate the live queue, freeze archive ownership and measure every partition.
 *
 * Sources are assigned by a run-salted hash so sequential source IDs do not
 * create correlated worker hot spots. Children receive the measured counts
 * and only read this immutable assignment table.
 *
 * @return bool True when ownership and every workload are ready to dispatch
 */
function boost_prepare_process_table()
{
    global $start_time, $archive_table, $max_run_duration, $run_id, $boost_run_arch_tables, $boost_worker_workloads, $config;

    boost_debug('Parallel Process Setup Begins.');

    $boost_poller_status = read_config_option('boost_poller_status');
    if (!$boost_poller_status) {
        $boost_poller_status = 'not started';
    }

    /* detect a process that has overrun its warning time */
    if (substr_count($boost_poller_status, 'running')) {
        $status_array = explode(':', $boost_poller_status);

        if (!empty($status_array[1])) {
            $previous_start_time = strtotime($status_array[1]);

            if ($previous_start_time + $max_run_duration < $start_time) {
                cacti_log('WARNING: Detected Poller Boost Overrun, Possible Boost Poller Crash', true, 'BOOST SVR');
                admin_email(__('Kadupul System Warning'), __('WARNING: Detected Poller Boost Overrun, Possible Boost Poller Crash', 'BOOST SVR'));
            }
        }
    }

    set_config_option('boost_poller_status', 'running - start time:' . date('Y-m-d H:i:s'));

    $delayed_inserts = db_fetch_row("SHOW STATUS LIKE 'Not_flushed_delayed_rows'");
    while (cacti_sizeof($delayed_inserts) && $delayed_inserts['Value']) {
        cacti_log('BOOST WAIT: Waiting 1s for delayed inserts are made', true, 'SYSTEM');
        usleep(1000000);
        $delayed_inserts = db_fetch_row("SHOW STATUS LIKE 'Not_flushed_delayed_rows'");
    }

    $archive_table = boost_rotate_output_table();
    if ($archive_table === false) {
        return false;
    }

    $arch_tables = boost_get_arch_table_names($archive_table);
    $claimed_all = true;
    if (is_array($arch_tables)) {
        $claimed = boost_claim_row_budget(
            boost_claim_archive_prefix($arch_tables, $config['cacti_server_os'] == 'win32'),
            boost_row_budget_setting(read_config_option('boost_rrd_update_max_records'))
        );
        if ($claimed === false) {
            return false;
        }
        $claimed_all = count($claimed) === count($arch_tables);
        if (!$claimed_all) {
            cacti_log(sprintf('WARNING: Boost found %d retained archive tables; this run claims the oldest %d within its table and queued row limits.', count($arch_tables), count($claimed)), true, 'BOOST');
            $arch_tables = $claimed;
        }
    }
    $owned = is_array($arch_tables) ? boost_parse_archive_table_list(implode(',', $arch_tables)) : false;
    if ($owned === false || ($claimed_all && !in_array($archive_table, $owned, true))) {
        cacti_log('ERROR: Boost could not freeze a valid archive ownership set.', true, 'BOOST');

        return false;
    }
    $boost_run_arch_tables = $owned;

    if (db_execute('CREATE TABLE IF NOT EXISTS poller_output_boost_local_data_ids (
        local_data_id int unsigned NOT NULL default 0,
        process_handler int unsigned NOT NULL default 0,
        PRIMARY KEY USING BTREE (process_handler, local_data_id))
        ENGINE=InnoDB ROW_FORMAT=Dynamic') === false) {
        cacti_log('ERROR: Boost could not create its data source assignment table.', true, 'BOOST');

        return false;
    }

    $progress_engine = db_fetch_cell("SELECT ENGINE
        FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = SCHEMA()
        AND TABLE_NAME = 'poller_output_boost_local_data_ids'");
    if (!is_string($progress_engine) || strtoupper($progress_engine) !== 'INNODB') {
        if (db_execute('ALTER TABLE poller_output_boost_local_data_ids ENGINE=InnoDB ROW_FORMAT=Dynamic') === false) {
            cacti_log('ERROR: Boost could not make its data source assignment table durable and scalable.', true, 'BOOST');

            return false;
        }
    }

    if (db_execute('TRUNCATE TABLE poller_output_boost_local_data_ids') === false) {
        cacti_log('ERROR: Boost could not reset its data source assignment table.', true, 'BOOST');

        return false;
    }

    $processes = boost_clamp_parallel(read_config_option('boost_parallel'));
    foreach ($owned as $table) {
        if (db_execute_prepared("INSERT IGNORE INTO poller_output_boost_local_data_ids
			(local_data_id, process_handler)
			SELECT DISTINCT local_data_id, MOD(CRC32(CONCAT(local_data_id, ':', ?)), ?) + 1
			FROM `$table`", array($run_id, $processes)) === false) {
            cacti_log('ERROR: Boost could not assign data sources from archive table: ' . $table, true, 'BOOST');

            return false;
        }
    }

    $data_ids = db_fetch_cell('SELECT COUNT(*) FROM poller_output_boost_local_data_ids');
    if (!is_numeric($data_ids)) {
        cacti_log('ERROR: Boost could not count its assigned data sources.', true, 'BOOST');

        return false;
    }
    $data_ids = (int) $data_ids;

    $boost_worker_workloads = array();
    for ($process = 1; $process <= $processes; $process++) {
        $boost_worker_workloads[$process] = array('total_rows' => 0, 'data_sources' => 0);
    }

    $worker_sources = db_fetch_assoc('SELECT process_handler, COUNT(*) AS data_sources
        FROM poller_output_boost_local_data_ids
        GROUP BY process_handler');
    if (!is_array($worker_sources)) {
        cacti_log('ERROR: Boost could not calculate its child data source workloads.', true, 'BOOST');

        return false;
    }
    foreach ($worker_sources as $workload) {
        $process = (int) $workload['process_handler'];
        if (!isset($boost_worker_workloads[$process])) {
            cacti_log('ERROR: Boost found a data source assignment outside the configured child range.', true, 'BOOST');

            return false;
        }
        $boost_worker_workloads[$process]['data_sources'] = (int) $workload['data_sources'];
    }

    $total_rows = 0;
    foreach ($owned as $table) {
        $worker_rows = db_fetch_assoc("SELECT bpt.process_handler, COUNT(*) AS total_rows
			FROM `$table` AS archive_rows
			INNER JOIN poller_output_boost_local_data_ids AS bpt
			ON bpt.local_data_id = archive_rows.local_data_id
			GROUP BY bpt.process_handler");
        if (!is_array($worker_rows)) {
            cacti_log('ERROR: Boost could not calculate child workloads for archive table: ' . $table, true, 'BOOST');

            return false;
        }

        $table_rows = 0;
        foreach ($worker_rows as $workload) {
            $process = (int) $workload['process_handler'];
            if (!isset($boost_worker_workloads[$process])) {
                cacti_log('ERROR: Boost found an archive workload outside the configured child range.', true, 'BOOST');

                return false;
            }
            $rows = (int) $workload['total_rows'];
            $boost_worker_workloads[$process]['total_rows'] += $rows;
            $table_rows += $rows;
        }
        $total_rows += $table_rows;
        cacti_log('INFO: Boost owned archive table ' . $table . ' has ' . $table_rows . ' entries.', true, 'BOOST');
    }

    $workload_rows = array_sum(array_column($boost_worker_workloads, 'total_rows'));
    $workload_sources = array_sum(array_column($boost_worker_workloads, 'data_sources'));
    if ($workload_rows !== $total_rows || $workload_sources !== $data_ids
        || (($total_rows === 0) !== ($data_ids === 0))) {
        cacti_log(sprintf('ERROR: Boost workloads account for %d rows and %d of %d data sources.', $workload_rows, $workload_sources, $data_ids), true, 'BOOST');

        return false;
    }

    cacti_log('INFO: Boost processing ' . $total_rows . ' entries from ' . $data_ids . ' randomized data sources.', true, 'BOOST');
    boost_debug('Parallel Process Setup Complete. Ready to spawn children.');

    return true;
}

/** Remove memory statistics for worker slots above the configured parallelism. */
function boost_prune_memstats()
{
    $processes = boost_clamp_parallel(read_config_option('boost_parallel'));

    db_execute_prepared(
        'DELETE FROM settings
        WHERE name LIKE "boost_peak_memory%"
        AND REPLACE(name, "boost_peak_memory_", "") > ?',
        array($processes)
    );
}

/**
 * Launch native workers with the same immutable ownership used by queue mode.
 *
 * @param array<int, string> $archive_tables
 * @param array<int, array{total_rows: int, data_sources: int}> $workloads
 * @return array<int, array{process: resource|false, pid: int, child: int, exit: int}>
 */
function boost_launch_children($run_id, array $archive_tables, array $workloads)
{
    global $config, $debug;

    $owned = boost_parse_archive_table_list(implode(',', $archive_tables));
    if ($owned === false || $workloads === array() || array_keys($workloads) !== range(1, count($workloads))) {
        cacti_log('ERROR: Boost refusing to launch children without valid ownership and workloads.', true, 'BOOST');

        return array();
    }
    $processes = count($workloads);
    $archive_argument = implode(',', $owned);

    $php_binary = read_config_option('path_php_binary');
    $boost_log = boost_debug_log_path();
    $children = array();

    /* The master owns native children even if it exits before supervision. */
    register_shutdown_function(function () use (&$children) {
        foreach ($children as $child) {
            if (is_resource($child['process'])) {
                proc_terminate($child['process'], 9);
                proc_close($child['process']);
                unregister_process('boost', 'child', $child['child'], $child['pid']);
            }
        }
    });
    $php_binary = $php_binary ?: PHP_BINARY;
    $descriptors = array(0 => STDIN, 1 => STDOUT, 2 => STDERR);

    if ($boost_log != '') {
        if (!is_writable($boost_log)) {
            boost_debug("WARNING: Boost log '$boost_log' is not writable!");

            cacti_log("WARNING: Boost log '$boost_log' is not writable!", true, 'BOOST');
        } else {
            $descriptors[1] = array('file', $boost_log, 'a');
            $descriptors[2] = array('file', $boost_log, 'a');
        }
    }

    boost_debug("About to launch $processes processes.");

    for ($i = 1; $i <= $processes; $i++) {
        boost_debug('Launching Boost Process Number ' . $i);

        cacti_log('NOTE: Launching Boost Process Number ' . $i, true, 'BOOST', POLLER_VERBOSITY_MEDIUM);

        $workload = $workloads[$i];
        if (!isset($workload['total_rows'], $workload['data_sources'])
            || $workload['total_rows'] < 0 || $workload['data_sources'] < 0
            || (($workload['total_rows'] === 0) !== ($workload['data_sources'] === 0))) {
            cacti_log('ERROR: Boost child ' . $i . ' has an invalid measured workload.', true, 'BOOST');
            $children[] = array('process' => false, 'pid' => 0, 'child' => $i, 'exit' => -1);
            continue;
        }

        $arguments = array(
            $php_binary,
            $config['base_path'] . '/poller_boost.php',
            '--child=' . $i,
            '--run=' . $run_id,
            '--archive-tables=' . $archive_argument,
            '--total-rows=' . $workload['total_rows'],
            '--data-sources=' . $workload['data_sources'],
        );
        if ($debug) {
            $arguments[] = '--debug';
        }
        $process = proc_open($arguments, $descriptors, $pipes);
        $status = is_resource($process) ? proc_get_status($process) : array();
        $children[] = array('process' => $process, 'pid' => $status['pid'] ?? 0, 'child' => $i, 'exit' => $status['exitcode'] ?? -1);
    }

    return $children;
}

/**
 * Supervise actual children, including exits before database registration.
 *
 * @param array<int, array{process: resource|false, pid: int, child: int, exit?: int}> $children
 * @param int $timeout Maximum supervision time in seconds
 */
function boost_wait_children($children, $timeout)
{
    $deadline = hrtime(true) + max(1, $timeout) * 1000000000;
    $success = true;
    while ($children) {
        foreach ($children as $key => $child) {
            $process = $child['process'];
            if (!is_resource($process)) {
                $success = false;
                unset($children[$key]);
                continue;
            }
            $status = proc_get_status($process);
            if ($status['running'] && hrtime(true) < $deadline) {
                continue;
            }
            if ($status['running']) {
                proc_terminate($process, 9);
                $success = false;
            }
            $closed = proc_close($process);
            $exit = ($child['exit'] ?? -1) >= 0 ? $child['exit'] : ($status['exitcode'] >= 0 ? $status['exitcode'] : $closed);
            $success = $success && $exit === 0;
            unregister_process('boost', 'child', $child['child'], $child['pid']);
            unset($children[$key]);
        }
        if ($children) {
            usleep(100000);
        }
    }
    return $success;
}

/** Resolve the configured minute interval before any master scheduling arithmetic. */
function boost_interval_seconds(): int
{
    $configured = read_config_option('boost_rrd_update_interval');
    $minutes = (is_string($configured) || is_int($configured)) && ctype_digit((string) $configured)
        ? filter_var(ltrim((string) $configured, '0'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => intdiv(PHP_INT_MAX, 60)]])
        : false;
    if ($minutes === false) {
        $minutes = 120;
        set_config_option('boost_rrd_update_interval', 120);
    }
    return $minutes * 60;
}

/** Decide whether the scheduled master should claim a new archive set now. */
function boost_time_to_run($forcerun, $current_time, $last_run_time, $next_run_time)
{
    $run_now = false;

    boost_debug("Checking if Boost is ready to run.");

    if ((read_config_option('boost_rrd_update_enable') == 'on') || $forcerun) {
        /* turn on the system level updates as that is what dictates "on/off" */
        if (!$forcerun && read_config_option('boost_rrd_update_system_enable') != 'on') {
            set_config_option('boost_rrd_update_system_enable', 'on');
        }

        $seconds_offset = boost_interval_seconds();

        boost_debug("Last Runtime was " . date('Y-m-d H:i:s', $last_run_time) . " ($last_run_time).");
        boost_debug("Next Runtime is " . date('Y-m-d H:i:s', $next_run_time) . " ($next_run_time).");

        /* determine the next start time */
        if (empty($last_run_time)) {
            /* since the poller has never run before, let's fake it out */
            $next_run_time = $current_time + $seconds_offset;

            set_config_option('boost_last_run_time', $current_time);
            set_config_option('boost_next_run_time', $next_run_time);

            $run_now = false;
        } else {
            $next_run_time = $last_run_time + $seconds_offset;
            if ($current_time >= $next_run_time) {
                $run_now = true;
                set_config_option('boost_next_run_time', $next_run_time);
            }
        }

        /* determine if you must output boost table now */
        $current_records = boost_get_total_rows();
        $max_records     = read_config_option('boost_rrd_update_max_records');

        boost_debug('Records Found:' . $current_records . ', Max Threshold:' . $max_records . '.');

        if ($current_records > $max_records) {
            $run_now = true;
            set_config_option('boost_next_run_time', $next_run_time);
        }

        if ($forcerun) {
            $run_now = true;
            set_config_option('boost_next_run_time', $next_run_time);
        }
    } else {
        $pollers = db_fetch_cell('SELECT COUNT(*) FROM poller WHERE disabled = ""');

        if ($pollers === false || $pollers === null) {
            boost_debug('Unable to determine the number of active Data Collectors; preserving the Boost system setting.');
        } elseif ((int) $pollers > 1) {
            boost_debug('Someone attempted to disable boost through there are multiple Data Collectors Defined!');

            set_config_option('boost_rrd_update_system_enable', 'on');
        } elseif (read_config_option('boost_rrd_update_system_enable') == 'on') {
            /* turn off the system level updates, we want to disable */
            set_config_option('boost_rrd_update_system_enable', '');
        }

        /* we are force to run until boost is finished */
        $rows = boost_get_total_rows();

        if ($rows > 0) {
            $run_now = true;
        }
    }

    return $run_now;
}

/**
 * Process every source range assigned to one scheduled Boost worker.
 *
 * @param int $child Worker partition number
 * @param int $total_rows Parent-counted archive rows for this worker
 * @param int $data_sources Parent-counted data sources for this worker
 * @param array<int, string> $archive_tables Immutable archive ownership
 * @return int Processed rows, zero for an empty partition, or -1 on failure
 */
function boost_output_rrd_data($child, $total_rows, $data_sources, array $archive_tables)
{
    global $start, $max_run_duration, $get_memory, $memory_used;

    $owned = boost_parse_archive_table_list(implode(',', $archive_tables));
    if ($owned === false || $child < 1 || $total_rows < 0 || $data_sources < 0
        || (($total_rows === 0) !== ($data_sources === 0))) {
        cacti_log('ERROR: Boost child received invalid archive ownership or workload.', true, 'BOOST');

        return -1;
    }
    if ($total_rows === 0) {
        return 0;
    }

    $rrdtool_pipe = rrd_init(true, false, true);
    if ($rrdtool_pipe === false) {
        cacti_log('ERROR: RRD initialization failed; pending Boost samples were retained.', true, 'BOOST');

        return -1;
    }

    /* Session variables disappear when the database layer reconnects. */
    $session_token = bin2hex(random_bytes(8));
    if (db_execute_prepared('SET @boost_child_session = ?', array($session_token)) === false) {
        rrd_close($rrdtool_pipe);

        return -1;
    }

    /* let's set and track memory usage will we */
    if (!function_exists('memory_get_peak_usage')) {
        $get_memory   = true;
        $memory_used  = memory_get_usage();
    } else {
        $get_memory   = false;
    }

    boost_debug("Processes:$child, TotalRows:$total_rows, DataSources:$data_sources");

    $max_per_select = max(1, (int) read_config_option('boost_rrd_update_max_records_per_select'));
    $passes = max(1, (int) ceil($total_rows / $max_per_select));
    $ids_per_pass = max(1, (int) ceil($data_sources / $passes));
    $remaining_sources = $data_sources;
    $processed_rows = 0;
    $after_id = 0;
    $curpass = 1;
    $runtime_exceeded = false;

    while ($remaining_sources > 0) {
        if (db_fetch_cell('SELECT @boost_child_session') !== $session_token) {
            cacti_log('ERROR: Boost child ' . $child . ' lost its database session; owned archives retained for retry.', true, 'BOOST');
            rrd_close($rrdtool_pipe);

            return -1;
        }

        $pass_sources = min($remaining_sources, $ids_per_pass);
        boost_debug("Processing $curpass of $passes for Boost Process $child");
        $batch = db_fetch_row_prepared("SELECT COUNT(*) AS data_sources, COALESCE(MAX(local_data_id), 0) AS last_id
			FROM (
				SELECT local_data_id
				FROM poller_output_boost_local_data_ids
				WHERE process_handler = ?
				AND local_data_id > ?
				ORDER BY local_data_id ASC
				LIMIT $pass_sources
			) AS assigned", array($child, $after_id));
        $batch_sources = is_array($batch) ? (int) ($batch['data_sources'] ?? 0) : 0;
        $last_id = is_array($batch) ? (int) ($batch['last_id'] ?? 0) : 0;
        if ($batch === false || $batch_sources !== $pass_sources || $last_id <= $after_id) {
            cacti_log(sprintf('ERROR: Boost child %d selected %d of %d expected data sources after ID %d.', $child, $batch_sources, $pass_sources, $after_id), true, 'BOOST');
            rrd_close($rrdtool_pipe);

            return -1;
        }

        $pass_rows = boost_process_local_data_ids($after_id, $last_id, $child, $rrdtool_pipe, $owned);
        if (!is_int($pass_rows) || $pass_rows < 0) {
            rrd_close($rrdtool_pipe);

            return -1;
        }

        $processed_rows += $pass_rows;
        $remaining_sources -= $batch_sources;
        $after_id = $last_id;
        $curpass++;

        if (((time() - $start) > $max_run_duration) && !$runtime_exceeded) {
            cacti_log('WARNING: RRD On Demand Updater Exceeded Runtime Limits. Continuing to Process!!!', true, 'BOOST');
            $runtime_exceeded = true;
        }
    }

    if (db_fetch_cell('SELECT @boost_child_session') !== $session_token) {
        cacti_log('ERROR: Boost child ' . $child . ' lost its database session; owned archives retained for retry.', true, 'BOOST');
        rrd_close($rrdtool_pipe);

        return -1;
    }

    boost_debug('Processing Complete for Boost Process ' . $child . '. It took ' . ($curpass - 1) . ' passes.');
    if (function_exists('memory_get_peak_usage')) {
        set_config_option('boost_peak_memory_' . $child, memory_get_peak_usage());
    } else {
        set_config_option('boost_peak_memory_' . $child, $memory_used);
    }

    rrd_close($rrdtool_pipe);

    return $processed_rows;
}

/**
 * Build one archive SELECT for a worker's immutable source range.
 *
 * @param string $table Validated archive table name
 * @param int $after_id Exclusive source cursor
 * @param int $last_id Inclusive end of the source range
 * @param int $child Worker partition number
 */
function boost_archive_select_sql($table, $after_id, $last_id, $child)
{
    return "SELECT archive_rows.local_data_id, dl.data_template_id,
			UNIX_TIMESTAMP(archive_rows.time) AS timestamp, archive_rows.rrd_name, archive_rows.output
		FROM `$table` AS archive_rows
		INNER JOIN poller_output_boost_local_data_ids AS bpt
		ON archive_rows.local_data_id = bpt.local_data_id
		INNER JOIN data_local AS dl
		ON archive_rows.local_data_id = dl.id
		WHERE bpt.local_data_id > " . (int) $after_id . '
		AND bpt.local_data_id <= ' . (int) $last_id . '
		AND bpt.process_handler = ' . (int) $child;
}

/**
 * Load RRD paths and templates for one worker range in a single query.
 *
 * Joining through the assignment table avoids a large IN list and replaces
 * one metadata query per data source with one query per worker pass.
 *
 * @param int $after_id Exclusive source cursor
 * @param int $last_id Inclusive end of the source range
 * @param int $child Worker partition number
 * @return array<int, array{rrd_path: string, rrd_template: string}>|false
 */
function boost_get_rrd_metadata_batch($after_id, $last_id, $child)
{
    $rows = db_fetch_assoc_prepared(
        'SELECT bpt.local_data_id, dtr.data_source_name, pi.rrd_name, pi.rrd_path
        FROM poller_output_boost_local_data_ids AS bpt
        INNER JOIN data_local AS dl
        ON dl.id = bpt.local_data_id
        INNER JOIN data_template_rrd AS dtr
        ON dtr.local_data_id = bpt.local_data_id
        INNER JOIN poller_item AS pi
        ON pi.local_data_id = dtr.local_data_id
        AND (pi.rrd_name = dtr.data_source_name OR pi.rrd_name = ?)
        WHERE bpt.process_handler = ?
        AND bpt.local_data_id > ?
        AND bpt.local_data_id <= ?
        AND (dl.data_template_id = 0 OR EXISTS (
            SELECT 1
            FROM graph_templates_item AS gti
            WHERE gti.task_item_id = dtr.id
        ))
        ORDER BY bpt.local_data_id, dtr.data_source_name',
        array('', $child, $after_id, $last_id)
    );
    if ($rows === false) {
        return false;
    }

    $metadata = array();
    foreach ($rows as $row) {
        $local_data_id = (int) $row['local_data_id'];
        if (!isset($metadata[$local_data_id])) {
            $metadata[$local_data_id] = array(
                'rrd_path' => '',
                'all_nulls' => true,
                'ds_null' => array(),
                'ds_nnull' => array(),
            );
        }
        if ($metadata[$local_data_id]['rrd_path'] === '') {
            $metadata[$local_data_id]['rrd_path'] = (string) $row['rrd_path'];
        }

        $data_source_name = (string) $row['data_source_name'];
        $rrd_name = (string) $row['rrd_name'];
        if ($rrd_name === '') {
            $metadata[$local_data_id]['ds_null'][$data_source_name] = $data_source_name;
        } elseif ($rrd_name === $data_source_name) {
            $metadata[$local_data_id]['ds_nnull'][$data_source_name] = $data_source_name;
            $metadata[$local_data_id]['all_nulls'] = false;
        }
    }

    foreach ($metadata as $local_data_id => $entry) {
        /* The database orders names by its collation, as the per-source lookup does. */
        $fields = $entry['all_nulls'] ? $entry['ds_null'] : $entry['ds_nnull'];
        $metadata[$local_data_id] = array(
            'rrd_path' => $entry['rrd_path'],
            'rrd_template' => trim(implode(':', $fields)),
        );
    }

    return $metadata;
}

/**
 * Write one immutable worker range to RRDTool without mutating archive rows.
 *
 * @param int $after_id Exclusive source cursor
 * @param int $last_id Inclusive end of the source range
 * @param int $child Worker partition number
 * @param mixed $rrdtool_pipe RRDtool pipe
 * @param array<int, string> $archive_tables Immutable archive ownership
 * @return int Processed archive rows, or -1 when any write cannot be verified
 */
function boost_process_local_data_ids($after_id, $last_id, $child, $rrdtool_pipe, array $archive_tables)
{
    global $config, $boost_sock, $boost_timeout, $debug, $get_memory, $memory_used, $current_lock;

    /* cache this call as it takes time */
    static $rrdtool_version = null;
    static $rrdtool_legacy = null;
    static $rrd_field_names = array();

    include_once($config['library_path'] . '/rrd.php');

    $owned = boost_parse_archive_table_list(implode(',', $archive_tables));
    if ($owned === false || $after_id < 0 || $last_id <= $after_id || $child < 1) {
        return -1;
    }
    $archive_tables = $owned;
    $previous_error_reporting = error_reporting();

    /* suppress warnings */
    if (defined('E_DEPRECATED')) {
        error_reporting(E_ALL ^ E_DEPRECATED);
    } else {
        error_reporting(E_ALL);
    }

    /* gather, repair if required and cache the rrdtool version */
    if ($rrdtool_version === null) {
        $rrdtool_ins_version = get_installed_rrdtool_version();
        $rrdtool_version     = get_rrdtool_version();

        if ($rrdtool_ins_version != $rrdtool_version) {
            boost_debug('NOTE: Updating Stored RRDtool version to installed version ' . $rrdtool_ins_version);

            cacti_log('NOTE: Updating Stored RRDtool version to installed version ' . $rrdtool_ins_version, true, 'BOOST');

            set_config_option('rrdtool_version', $rrdtool_ins_version);
            $rrdtool_version = get_rrdtool_version(true);
        }
    }
    if ($rrdtool_legacy === null) {
        $rrdtool_legacy = cacti_version_compare($rrdtool_version, '1.5', '<');
    }

    /* install the boost error handler */
    set_error_handler('boost_error_handler');

    /* load system variables needed */
    $upd_string_len = read_config_option('boost_rrd_update_string_length');

    if (!cacti_sizeof($rrd_field_names)) {
        $rrd_field_names = array_rekey(
            db_fetch_assoc_prepared('SELECT ' . SQL_NO_CACHE . '
                CONCAT(data_template_id, "_", data_name) AS keyname, data_source_names AS data_source_name
                FROM poller_data_template_field_mappings'),
            'keyname',
            array('data_source_name')
        );
    }

    if (count($archive_tables) === 1) {
        $table = reset($archive_tables);
        $query_string = boost_archive_select_sql($table, $after_id, $last_id, $child)
            . ' ORDER BY archive_rows.local_data_id ASC, archive_rows.time ASC, archive_rows.rrd_name ASC';
    } else {
        $queries = array();
        foreach ($archive_tables as $table) {
            $queries[] = boost_archive_select_sql($table, $after_id, $last_id, $child);
        }
        $query_string = 'SELECT * FROM (' . implode(' UNION ALL ', $queries)
            . ') AS owned_rows ORDER BY local_data_id ASC, timestamp ASC, rrd_name ASC';
    }

    boost_timer('get_records', BOOST_TIMER_START);
    $results = db_fetch_assoc($query_string);
    if ($results === false) {
        restore_error_handler();
        error_reporting($previous_error_reporting);

        return -1;
    }
    boost_timer('get_records', BOOST_TIMER_END);

    $rrd_metadata = array();
    if (cacti_sizeof($results)) {
        boost_timer('rrd_metadata_batch', BOOST_TIMER_START);
        $rrd_metadata = boost_get_rrd_metadata_batch($after_id, $last_id, $child);
        boost_timer('rrd_metadata_batch', BOOST_TIMER_END);
        if ($rrd_metadata === false) {
            restore_error_handler();
            error_reporting($previous_error_reporting);

            return -1;
        }
    }

    /* log memory */
    if ($get_memory) {
        $cur_memory = memory_get_usage();

        if ($cur_memory > $memory_used) {
            $memory_used = $cur_memory;
        }
    }

    if (cacti_sizeof($results)) {
        /* create an array keyed off of each .rrd file */
        $local_data_id  = -1;
        $time           = -1;
        $buflen         = 0;
        $outarray       = array();
        $locked         = false;
        $last_update    = -1;
        $reset_template = true;

        $unused_data_source_names = array();

        /* we are going to blow away all record if ok */
        $vals_in_buffer = 0;

        /* One unwritable RRD must not hold back the rest of the pass. */
        $failed_ids = array();

        /* A source removed after the archive SELECT is safe to ignore. */
        $removed_ids = array();

        boost_timer('results_cycle', BOOST_TIMER_START);

        /* go through each poller_output_boost entries and process */
        foreach ($results as $item) {
            if ($local_data_id == $item['local_data_id'] && cacti_sizeof($unused_data_source_names) && isset($unused_data_source_names[$item['rrd_name']])) {
                continue;
            }

            if (isset($failed_ids[$item['local_data_id']])) {
                continue;
            }

            if (isset($removed_ids[$item['local_data_id']])) {
                continue;
            }

            $item['timestamp'] = trim($item['timestamp']);

            if (!$locked) {
                /* acquire lock in order to prevent race conditions, only a problem pre-rrdtool 1.5 */
                if ($rrdtool_legacy) {
                    if (!boost_acquire_legacy_lock($item['local_data_id'])) {
                        cacti_log('ERROR: Boost writer lock attempts exhausted for data source ' . (int) $item['local_data_id'] . '; queued samples retained', false, 'BOOST');
                        restore_error_handler();
                        error_reporting($previous_error_reporting);

                        return -1;
                    }
                }

                $current_lock = $item['local_data_id'];

                $locked = true;
            }

            /**
             * if the local_data_id changes, we need to flush the buffer
             * and discover the template for the next RRDfile.
             */
            if ($local_data_id != $item['local_data_id']) {
                $unused_data_source_names = array_rekey(
                    db_fetch_assoc_prepared(
                        'SELECT DISTINCT dtr.data_source_name, dtr.data_source_name
                        FROM data_template_rrd AS dtr
                        LEFT JOIN graph_templates_item AS gti
                        ON dtr.id = gti.task_item_id
                        WHERE dtr.local_data_id = ?
                        AND gti.task_item_id IS NULL',
                        array($item['local_data_id'])
                    ),
                    'data_source_name',
                    'data_source_name'
                );
                if (cacti_sizeof($unused_data_source_names) && isset($unused_data_source_names[$item['rrd_name']])) {
                    continue;
                }

                $reset_template = true;

                if (isset($nt_rrd_field_names)) {
                    unset($nt_rrd_field_names);
                }

                /* release the previous lock */
                if ($rrdtool_legacy) {
                    db_execute("SELECT RELEASE_LOCK('boost.single_ds.$local_data_id')");
                }

                $current_lock = false;

                /* acquire lock in order to prevent race conditions, only a problem pre-rrdtool 1.5 */
                if ($rrdtool_legacy) {
                    if (!boost_acquire_legacy_lock($item['local_data_id'])) {
                        cacti_log('ERROR: Boost writer lock attempts exhausted for data source ' . (int) $item['local_data_id'] . '; queued samples retained', false, 'BOOST');
                        restore_error_handler();
                        error_reporting($previous_error_reporting);

                        return -1;
                    }
                }

                $current_lock = $item['local_data_id'];

                /* update the rrd for the previous local_data_id */
                if ($vals_in_buffer) {
                    /* place the latest update at the end of the output array */
                    $outarray[] = $tv_tmpl;

                    /* new process output function */
                    if (!boost_process_output($local_data_id, $outarray, $rrd_path, $rrd_tmplp, $rrdtool_pipe)) {
                        $failed_ids[$local_data_id] = array('path' => $rrd_path, 'reason' => rrdtool_last_rejection());
                    }

                    $buflen = 0;
                    $vals_in_buffer = 0;
                    $outarray = array();
                }

                /* reset the rrd file path and templates, assume non multi output */
                boost_timer('rrd_filename_and_template', BOOST_TIMER_START);
                $rrd_data     = $rrd_metadata[(int) $item['local_data_id']] ??
                    boost_get_rrd_filename_and_template($item['local_data_id'], (int) $item['data_template_id']);

                /* A failed lookup is not a removed data source; keep its samples queued. */
                if ($rrd_data === false) {
                    boost_timer('rrd_filename_and_template', BOOST_TIMER_END);
                    $local_data_id = $item['local_data_id'];
                    $failed_ids[$local_data_id] = array('path' => '', 'reason' => null);
                    continue;
                }
                if ($rrd_data['rrd_path'] === '' && $rrd_data['rrd_template'] === '') {
                    boost_timer('rrd_filename_and_template', BOOST_TIMER_END);
                    $local_data_id = $item['local_data_id'];
                    $removed_ids[$local_data_id] = true;
                    continue;
                }

                $rrd_tmpl     = $rrd_data['rrd_template'];
                $template_len = strlen($rrd_tmpl);

                /**
                 * take the template and turn into an associative array of
                 * data source names with a default of 'U' for each value
                 * and creating the first value to include the timestamp.
                 * We will use this for missing data detection.
                 */
                $rrd_tmplp   = array_fill_keys(array_values(explode(':', $rrd_tmpl)), 'U');
                $rrd_tmplpts = array('timestamp' => '') + $rrd_tmplp;

                $rrd_path    = $rrd_data['rrd_path'];
                boost_timer('rrd_filename_and_template', BOOST_TIMER_END);

                if ($rrdtool_legacy) {
                    boost_timer('rrd_lastupdate', BOOST_TIMER_START);
                    $last_update = boost_rrdtool_get_last_update_time($rrd_path, $rrdtool_pipe);
                    boost_timer('rrd_lastupdate', BOOST_TIMER_END);
                } else {
                    boost_timer('rrd_lastupdate', BOOST_TIMER_START);
                    $last_update = 0;
                    boost_timer('rrd_lastupdate', BOOST_TIMER_END);
                }

                $local_data_id = $item['local_data_id'];
                $time          = $item['timestamp'];

                if ($time > $last_update || !$rrdtool_legacy) {
                    $buflen += strlen(' ' . $time);
                }

                $tv_tmpl = $rrd_tmplpts;
            } else {
                $reset_template = false;
            }

            /* don't generate error messages if the RRD has already been updated */
            if ($time < $last_update && $rrdtool_legacy) {
                cacti_log("WARNING: Stale Poller Data Found! Item Time:'" . $time . "', RRD Time:'" . $last_update . "' Ignoring Value!", true, 'BOOST', POLLER_VERBOSITY_HIGH);

                $value = 'DNP';
            } else {
                $value = trim($item['output']);
            }

            if ($time != $item['timestamp']) {
                if ($vals_in_buffer > 0) {
                    /* place the latest update at the end of the output array */
                    $outarray[] = $tv_tmpl;
                }

                if ($buflen > $upd_string_len) {
                    /* new process output function */
                    $written = boost_process_output($local_data_id, $outarray, $rrd_path, $rrd_tmplp, $rrdtool_pipe);

                    $buflen         = 0;
                    $vals_in_buffer = 0;
                    $outarray       = array();

                    if (!$written) {
                        $failed_ids[$local_data_id] = array('path' => $rrd_path, 'reason' => rrdtool_last_rejection());
                        continue;
                    }
                }

                $time = $item['timestamp'];
                $tv_tmpl = $rrd_tmplpts;
            }

            if (empty($tv_tmpl['timestamp']) && $value != 'DNP') {
                $tv_tmpl['timestamp'] = $item['timestamp'];
                $buflen += strlen($item['timestamp']) + 1;
            }

            /* single one value output */
            if (strpos($value, 'DNP') !== false) {
                /* continue, bad time */
            } elseif ((is_numeric($value)) || ($value == 'U' && $item['rrd_name'] !== '')) {
                $tv_tmpl[$item['rrd_name']] = is_finite((float) $value) ? $value : 'U';
                $buflen += strlen(':' . $tv_tmpl[$item['rrd_name']]);
                $vals_in_buffer++;
            } elseif ((function_exists('is_hexadecimal')) && (is_hexadecimal($value))) {
                $tval = hexdec($value);
                $tv_tmpl[$item['rrd_name']] = $tval;
                $buflen += strlen(':' . $tval);
                $vals_in_buffer++;
            } elseif (strpos($value, ':') !== false) {
                /* break out multiple value output to an array */
                $values = preg_split('/\s+/', $value);

                if (!$reset_template) {
                    $rrd_tmpl = '';
                } else {
                    if ($item['data_template_id'] > 0) {
                        $unused_data_source_names = array_rekey(
                            db_fetch_assoc_prepared(
                                'SELECT DISTINCT dtr.data_source_name, dtr.data_source_name
                                FROM data_template_rrd AS dtr
                                LEFT JOIN graph_templates_item AS gti
                                ON dtr.id = gti.task_item_id
                                WHERE dtr.local_data_id = ?
                                AND gti.task_item_id IS NULL',
                                array($item['local_data_id'])
                            ),
                            'data_source_name',
                            'data_source_name'
                        );
                    } else {
                        $unused_data_source_names = array();
                    }
                }

                foreach ($values as $value) {
                    $matches = explode(':', $value);

                    if (cacti_sizeof($matches) == 2) {
                        if (isset($rrd_field_names[$item['data_template_id'] . '_' . $matches[0]])) {
                            $field = $rrd_field_names[$item['data_template_id'] . '_' . $matches[0]]['data_source_name'];

                            if (cacti_sizeof($unused_data_source_names) && isset($unused_data_source_names[$field])) {
                                continue;
                            }

                            if ($reset_template) {
                                cacti_log("Parsed MULTI output field '" . $matches[0] . ':' . $field . "' [map " . $matches[0] . '->' . $field . ']', true, 'BOOST', ($debug ? POLLER_VERBOSITY_NONE : POLLER_VERBOSITY_HIGH));

                                if (trim(read_config_option('path_boost_log')) != '') {
                                    print "DEBUG: Parsed MULTI output field in path 1 '" . $matches[0] . "' [map " . $field . '->' . $field . ']' . PHP_EOL;
                                }

                                $rrd_tmpl .= ($rrd_tmpl != '' ? ':' : '') . $field;
                            }

                            if (is_numeric($matches[1]) || ($matches[1] == 'U')) {
                                $tv_tmpl[$field] = is_finite((float) $matches[1]) ? $matches[1] : 'U';
                                $buflen += strlen(':' . $tv_tmpl[$field]);
                            } elseif ((function_exists('is_hexadecimal')) && (is_hexadecimal($matches[1]))) {
                                $tval = hexdec($matches[1]);
                                $tv_tmpl[$field] = $tval;
                                $buflen += strlen(':' . $tval);
                            } else {
                                $tv_tmpl[$field] = 'U';
                                $buflen += 2;
                            }

                            $vals_in_buffer++;
                        } else {
                            /**
                             * We have to check for Non-Templated Data Source first as they may not include
                             * a graph.  So, for that case, we need the RRDfile to include all data sources
                             */
                            if ($item['data_template_id'] > 0) {
                                $nt_rrd_field_names = array_rekey(
                                    db_fetch_assoc_prepared(
                                        'SELECT DISTINCT dtr.data_source_name, dif.data_name
                                        FROM graph_templates_item AS gti
                                        INNER JOIN data_template_rrd AS dtr
                                        ON gti.task_item_id = dtr.id
                                        INNER JOIN data_input_fields AS dif
                                        ON dtr.data_input_field_id=dif.id
                                        WHERE dtr.local_data_id = ?',
                                        array($item['local_data_id'])
                                    ),
                                    'data_name',
                                    'data_source_name'
                                );
                            } else {
                                $nt_rrd_field_names = array_rekey(
                                    db_fetch_assoc_prepared(
                                        'SELECT DISTINCT dtr.data_source_name, dif.data_name
                                        FROM data_template_rrd AS dtr
                                        INNER JOIN data_input_fields AS dif
                                        ON dtr.data_input_field_id=dif.id
                                        WHERE dtr.local_data_id = ?',
                                        array($item['local_data_id'])
                                    ),
                                    'data_name',
                                    'data_source_name'
                                );
                            }

                            if (cacti_sizeof($nt_rrd_field_names)) {
                                if (isset($nt_rrd_field_names[$matches[0]])) {
                                    $field = $nt_rrd_field_names[$matches[0]];

                                    if (cacti_sizeof($unused_data_source_names) && isset($unused_data_source_names[$field])) {
                                        continue;
                                    }

                                    if ($reset_template) {
                                        cacti_log("Parsed MULTI output field in path 2 '" . $matches[0] . ':' . $matches[1] . "' [map " . $matches[0] . '->' . $field . ']', true, 'BOOST', ($debug ? POLLER_VERBOSITY_NONE : POLLER_VERBOSITY_HIGH));

                                        if (trim(read_config_option('path_boost_log')) != '') {
                                            print "DEBUG: Parsed MULTI output field '" . $matches[0] . "' [map " . $matches[1] . '->' . $field . ']' . PHP_EOL;
                                        }

                                        $rrd_tmpl .= ($rrd_tmpl != '' ? ':' : '') . $field;
                                    }

                                    if (is_numeric($matches[1]) || ($matches[1] == 'U')) {
                                        $tv_tmpl[$field] = is_finite((float) $matches[1]) ? $matches[1] : 'U';
                                        $buflen += strlen(':' . $tv_tmpl[$field]);
                                    } elseif ((function_exists('is_hexadecimal')) && (is_hexadecimal($matches[1]))) {
                                        $tval = hexdec($matches[1]);
                                        $tv_tmpl[$field] = $tval;
                                        $buflen += strlen(':' . $tval);
                                    } else {
                                        $tv_tmpl[$field] = 'U';
                                        $buflen += 2;
                                    }

                                    if (trim(read_config_option('path_boost_log')) != '') {
                                        print "DEBUG: Parsed MULTI output field '" . $matches[0] . "' [map " . $matches[1] . '->' . $nt_rrd_field_names[$matches[1]] . ']' . PHP_EOL;
                                    }
                                }

                                $vals_in_buffer++;
                            }
                        }
                    }
                }
            } else {
                if ($reset_template) {
                    if ($item['data_template_id'] > 0) {
                        $unused_data_source_names = array_rekey(
                            db_fetch_assoc_prepared(
                                'SELECT DISTINCT dtr.data_source_name, dtr.data_source_name
                                FROM data_template_rrd AS dtr
                                LEFT JOIN graph_templates_item AS gti
                                ON dtr.id = gti.task_item_id
                                WHERE dtr.local_data_id = ?
                                AND gti.task_item_id IS NULL',
                                array($item['local_data_id'])
                            ),
                            'data_source_name',
                            'data_source_name'
                        );

                        $nt_rrd_field_names = array_rekey(
                            db_fetch_assoc_prepared(
                                'SELECT DISTINCT dtr.data_source_name, dif.data_name
                                FROM graph_templates_item AS gti
                                INNER JOIN data_template_rrd AS dtr
                                ON gti.task_item_id = dtr.id
                                INNER JOIN data_input_fields AS dif
                                ON dtr.data_input_field_id=dif.id
                                WHERE dtr.local_data_id = ?',
                                array($item['local_data_id'])
                            ),
                            'data_name',
                            'data_source_name'
                        );
                    } else {
                        $unused_data_source_names = array();

                        $nt_rrd_field_names = array_rekey(
                            db_fetch_assoc_prepared(
                                'SELECT DISTINCT dtr.data_source_name, dif.data_name
                                FROM data_template_rrd AS dtr
                                INNER JOIN data_input_fields AS dif
                                ON dtr.data_input_field_id=dif.id
                                WHERE dtr.local_data_id = ?',
                                array($item['local_data_id'])
                            ),
                            'data_name',
                            'data_source_name'
                        );
                    }
                }

                $expected = '';

                if (cacti_sizeof($nt_rrd_field_names)) {
                    foreach ($nt_rrd_field_names as $field) {
                        if (cacti_sizeof($unused_data_source_names) && isset($unused_data_source_names[$field])) {
                            continue;
                        }

                        $expected .= ($expected != '' ? ' ' : '') . "$field:value";

                        if ($reset_template) {
                            $rrd_tmpl .= ($rrd_tmpl != '' ? ':' : '') . $field;
                        }

                        $tv_tmpl[$field] = 'U';
                        $buflen += 2;
                    }
                }

                cacti_log(sprintf('WARNING: Invalid output! MULTI DS[%d] Encountered [%s] Expected[%s]', $item['local_data_id'], $value, $expected), true, 'POLLER');
            }
        }

        /* process the last rrdupdate if applicable */
        if ($vals_in_buffer) {
            /* place the latest update at the end of the output array */
            $outarray[] = $tv_tmpl;

            if (!boost_process_output($local_data_id, $outarray, $rrd_path, $rrd_tmplp, $rrdtool_pipe)) {
                $failed_ids[$local_data_id] = array('path' => $rrd_path, 'reason' => rrdtool_last_rejection());
            }
        }

        /* release the last lock */
        if ($rrdtool_legacy) {
            db_execute("SELECT RELEASE_LOCK('boost.single_ds." . $item['local_data_id'] . "')");
        }

        $current_lock = false;

        boost_timer('results_cycle', BOOST_TIMER_END);

        if (cacti_sizeof($failed_ids)) {
            if (!boost_carry_forward_failed_sources($failed_ids, $archive_tables)) {
                cacti_log('ERROR: Boost could not carry forward samples for Local Data IDs ' . implode(', ', array_keys($failed_ids)) . '; owned archives retained for retry.', true, 'BOOST');
                restore_error_handler();
                error_reporting($previous_error_reporting);

                return -1;
            }

            cacti_log('WARNING: Boost returned samples for Local Data IDs ' . implode(', ', array_keys($failed_ids)) . ' to poller_output_boost after RRD update failures.', true, 'BOOST');
        }
    }

    /* restore original error handler */
    restore_error_handler();
    error_reporting($previous_error_reporting);

    return cacti_sizeof($results);
}

/**
 * Return the samples of sources RRDtool did not acknowledge to the live queue.
 *
 * The run's archives stay unchanged and are dropped only when every worker
 * succeeds, so a failed copy leaves them for the next run. A live sample with
 * the same key supersedes the returned copy, as a newer poll result would.
 * Samples RRDtool keeps refusing stay bounded by the dead-letter policy; a
 * lost reply or failed lookup is not a refusal.
 *
 * @param array<int|string, array{path: string, reason: mixed}> $failed_ids
 * @param array<int, string> $archive_tables Immutable archive ownership
 * @return bool False when any sample could not be returned
 */
function boost_carry_forward_failed_sources(array $failed_ids, array $archive_tables)
{
    $owned = boost_parse_archive_table_list(implode(',', $archive_tables));
    if ($owned === false) {
        return false;
    }

    /* A run that claimed only the oldest archives leaves newer ones for the
     * next run. Returned samples go to the oldest of those, which the next run
     * claims first, so they are never written after a newer sample. */
    $archives = boost_get_arch_table_names();
    if (!is_array($archives)) {
        return false;
    }
    $target = 'poller_output_boost';
    foreach ($archives as $archive) {
        if (strcmp($archive, end($owned)) > 0) {
            $target = $archive;
            break;
        }
    }

    foreach (array_chunk(array_map('intval', array_keys($failed_ids)), 500) as $chunk) {
        $placeholders = implode(', ', array_fill(0, count($chunk), '?'));
        foreach ($owned as $table) {
            if (db_execute_prepared("INSERT IGNORE INTO `$target`
				(local_data_id, rrd_name, time, output)
				SELECT local_data_id, rrd_name, time, output
				FROM `$table`
				WHERE local_data_id IN ($placeholders)", $chunk) === false) {
                return false;
            }
        }
    }

    foreach ($failed_ids as $failed_id => $failure) {
        if (is_string($failure['reason']) && $failure['reason'] !== '' && !rrdtool_rejection_is_permanent($failure['reason'])) {
            poller_dead_letter_rejected($failed_id, $failure['path'], $failure['reason'], array($target));
        }
    }

    return true;
}

/** Write one buffered data source to RRDtool and require an acknowledgement. */
function boost_process_output($local_data_id, $outarray, $rrd_path, $rrd_tmplp, $rrdtool_pipe)
{
    $outbuf = '';
    if (cacti_sizeof($outarray)) {
        foreach ($outarray as $tsdata) {
            $outbuf .= ($outbuf != '' ? ' ' : '') . implode(':', $tsdata);
        }
    }

    $rrd_tmpl = implode(':', array_keys($rrd_tmplp));

    if (trim(read_config_option('path_boost_log')) != '') {
        print "DEBUG: Updating Local Data Id:'$local_data_id', Template:" . $rrd_tmpl . ', Output:' . $outbuf . PHP_EOL;
    }


    boost_timer('rrdupdate', BOOST_TIMER_START);
    $return_value = boost_rrdtool_function_update($local_data_id, $rrd_path, $rrd_tmpl, $outbuf, $rrdtool_pipe);
    boost_timer('rrdupdate', BOOST_TIMER_END);

    /* check return status for delete operation */
    if (trim((string) $return_value) !== 'OK') {
        cacti_log("WARNING: RRD Update Warning '" . $return_value . "' for Local Data ID '$local_data_id'", true, 'BOOST');
    }

    return trim((string) $return_value) === 'OK';
}

/** Persist aggregate timing and row statistics for a successful master run. */
function boost_log_statistics($rrd_updates)
{
    global $start, $boost_stats_log, $verbose;

    /* take time and log performance data */
    $end = microtime(true);

    $cacti_stats = sprintf(
        'Time:%01.2f ' .
        'RRDUpdates:%s',
        round($end - $start, 2),
        $rrd_updates
    );

    /* log to the database */
    set_config_option('stats_boost', $cacti_stats);

    /* log to the logfile */
    cacti_log('BOOST STATS: ' . $cacti_stats, true, 'SYSTEM');

    $output = array();
    $order  = array(
        'RRDUpdates',
        'TotalTime',
        'get_records',
        'rrd_metadata_batch',
        'results_cycle',
        'rrd_filename_and_template',
        'rrd_lastupdate',
        'rrdupdate',
        'delete'
    );

    $processes = read_config_option('boost_parallel');
    if (empty($processes)) {
        $processes = 1;
    }

    $stats = db_fetch_assoc('SELECT value
        FROM settings
        WHERE name LIKE "stats_detail_boost_%"');

    if (cacti_sizeof($stats)) {
        foreach ($stats as $stat) {
            $stat = json_decode($stat['value']);

            foreach ($stat as $key => $value) {
                if (isset($output[$key])) {
                    $output[$key] += $value;
                } else {
                    $output[$key]  = $value;
                }
            }
        }

        $outstr = '';

        foreach ($order as $key) {
            if ($key == 'TotalTime') {
                $outstr .= ($outstr != '' ? ', ' : '') . "$key:" . round($end - $start, 2);
            } elseif ($key == 'RRDUpdates') {
                $outstr .= ($outstr != '' ? ', ' : '') . "$key:" . round($output[$key], 0);
            } elseif (isset($output[$key])) {
                $outstr .= ($outstr != '' ? ', ' : '') . "$key:" . round($output[$key] / $processes, 0);
            } else {
                $outstr .= ($outstr != '' ? ', ' : '') . "$key:0";
            }
        }

        /* log to the database */
        set_config_option('stats_detail_boost', str_replace(',', '', $outstr));

        /* log to the logfile */
        if ($verbose) {
            cacti_log('BOOST DETAIL STATS: ' . $outstr, true, 'SYSTEM');
        }
    }

    /* prune old process statistics if the number has changed */
    $processes = read_config_option('boost_parallel');
    $stats     = db_fetch_assoc('SELECT * FROM settings WHERE name LIKE "stats_boost_%"');
    if (cacti_sizeof($stats)) {
        foreach ($stats as $stat) {
            $process = str_replace('stats_boost_', '', $stat['name']);
            if ($process > $processes) {
                db_execute_prepared('DELETE FROM settings WHERE name = ?', array('stats_boost_' . $process));
            }
        }
    }

    /* prune all detailed stats */
    db_execute('DELETE FROM settings WHERE name LIKE "stats_detail_boost_%"');
}

/** Persist timing and peak-memory statistics for one child partition. */
function boost_log_child_statistics($rrd_updates, $child)
{
    global $start, $boost_stats_log, $verbose;

    /* take time and log performance data */
    $end = microtime(true);

    $cacti_stats = sprintf(
        'Time:%01.2f ' .
        'ProcessNumber:%s ' .
        'RRDUpdates:%s',
        round($end - $start, 2),
        $child,
        $rrd_updates
    );

    /* log to the database */
    set_config_option('stats_boost_' . $child, $cacti_stats);

    /* log to the logfile */
    cacti_log('BOOST STATS: ' . $cacti_stats, true, 'SYSTEM');

    if (isset($boost_stats_log)) {
        $overhead     = boost_timer_get_overhead();
        $output       = array();
        $timer_cycles = 0;

        foreach ($boost_stats_log as $area => $entry) {
            if (isset($entry[BOOST_TIMER_TOTAL])) {
                $output[$area] = round($entry[BOOST_TIMER_TOTAL] - (($overhead * $entry[BOOST_TIMER_CYCLES]) / BOOST_TIMER_OVERHEAD_MULTIPLIER), 2);
            }

            $timer_cycles += $entry[BOOST_TIMER_CYCLES];
        }

        if (cacti_sizeof($output)) {
            $output['RRDUpdates'] = $rrd_updates;
            $output['Process']    = $child;
            $output['TotalTime']  = round($end - $start, 0);

            $timer_overhead = round((($overhead * $timer_cycles) / BOOST_TIMER_OVERHEAD_MULTIPLIER), 0);

            if ($timer_overhead > 0) {
                $output['timer_overhead'] = $timer_overhead;
            }

            $output = json_encode($output);

            /* log to the database */
            set_config_option('stats_detail_boost_' . $child, $output);

            /* log to the logfile */
            if ($verbose) {
                cacti_log('BOOST DETAIL STATS: ' . $output, true, 'SYSTEM');
            }
        }
    }
}

/** Remove stale graph-cache images while confining deletion to the cache root. */
function boost_purge_cached_png_files($forcerun)
{
    global $config;

    /* the Messenger schedule purges the image cache hourly when it owns Boost */
    if (getenv('KADUPUL_BOOST_SCHEDULER') === '1') {
        return;
    }

    /* remove stale png's from the cache.  I consider png's stale after 1 hour */
    if ((read_config_option('boost_png_cache_enable') == 'on') || $forcerun) {
        $cache_directory = read_config_option('boost_png_cache_directory');
        $remove_time = time() - 3600;

        $directory_contents = array();

        if (is_dir($cache_directory)) {
            $real_cache_directory = realpath($cache_directory);
            $real_base_path       = realpath($config['base_path']);
            $normalized_cache     = ($real_cache_directory === false ? false : str_replace('\\', '/', $real_cache_directory));
            $normalized_base      = ($real_base_path === false ? false : rtrim(str_replace('\\', '/', $real_base_path), '/'));

            if ($normalized_cache !== false) {
                $normalized_cache = rtrim($normalized_cache, '/');
            }

            if (strtoupper(substr(PHP_OS, 0, 3)) == 'WIN') {
                if ($normalized_cache !== false) {
                    $normalized_cache = strtolower($normalized_cache);
                }

                if ($normalized_base !== false) {
                    $normalized_base = strtolower($normalized_base);
                }
            }

            // Reject if cache dir IS the base path or is outside it (must be a strict subdirectory)
            if ($normalized_cache === false || $normalized_base === false
                || $normalized_cache === $normalized_base
                || strpos($normalized_cache, $normalized_base . '/') !== 0) {
                cacti_log("ERROR: Boost PNG Cache Directory '$cache_directory' is outside of Kadupul base path. Purge aborted.", true, 'BOOST');
                return;
            }

            if ($handle = opendir($cache_directory)) {				/* This is the correct way to loop over the directory. */
                while (false !== ($file = readdir($handle))) {
                    $directory_contents[] = $file;
                }

                closedir($handle);
            }

            /* remove age old files */
            if (cacti_sizeof($directory_contents)) {
                /* goto the cache directory */
                chdir($cache_directory);

                /* removing a name needs the directory, not the file, to be writable. The web
                 * server writes images 0644, so a poller running as another user could not
                 * write them but may still remove them, unless the sticky bit limits removal
                 * to their owner */
                $directory_writable = is_writable('.');
                $sticky             = (fileperms('.') & 01000) != 0;
                $uid                = function_exists('posix_geteuid') ? posix_geteuid() : false;

                /* check and fry as applicable */
                foreach ($directory_contents as $file) {
                    if (!is_file($file)) {
                        continue;
                    }

                    /* only remove jpeg's and png's, and temporary images a writer left behind */
                    if (!preg_match('/\.(?:png|jpg)$/iD', $file) && strpos($file, BOOST_PNG_TEMP_PREFIX) !== 0) {
                        continue;
                    }

                    if (filemtime($file) >= $remove_time) {
                        continue;
                    }

                    if (!$directory_writable) {
                        continue;
                    }

                    if ($sticky && $uid !== false && $uid !== 0 && fileowner($file) !== $uid && fileowner('.') !== $uid) {
                        continue;
                    }

                    if (!@unlink($file)) {
                        cacti_log("WARNING: Boost could not remove the cached image '$file'", false, 'BOOST');
                    }
                }
            }
        }
    }
}

/* do NOT run this script through a web browser */
/** Display the Boost CLI version. */
function display_version()
{
    $version = get_cacti_version();
    print "Kadupul Boost RRD Update Poller, Version $version " . COPYRIGHT_YEARS . "\n";
}

/** Display public Boost master options. */
function display_help()
{
    display_version();

    print "\nusage: poller_boost.php [--verbose] [--force] [--debug]\n\n";
    print "Kadupul's performance boosting poller.  This poller will purge the boost cache periodically.  You may\n";
    print "force the processing of the boost cache by using the --force option.\n\n";
    print "Optional:\n";
    print "    --verbose - Show details logs at the command line\n";
    print "    --force   - Force the execution of a update process\n";
    print "    --debug   - Display verbose output during execution\n\n";
}
