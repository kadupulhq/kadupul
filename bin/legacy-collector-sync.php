<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

// Started by LegacyCollectorSynchronizer for the Full Sync action. The loop is
// pollers.php's form_actions() drp_action 4, step for step: replicate_out()
// to each selected remote collector, then stamp its last_sync.
//
// Reads {"actor": int, "ids": [int, ...]} as JSON on stdin and prints one result line.

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('KADUPUL_REDACT_DATABASE_LOGS', true);
require_once __DIR__ . '/worker-io.php';
$finishOutput = \Kadupul\LegacyWorker\pass_through_output();
require __DIR__ . '/../include/cli_check.php';
require_once $config['base_path'] . '/lib/poller.php';

$status = 'failed';
$synchronized = [];
$failed = [];
$skipped = [];
try {
    $command = \Kadupul\LegacyWorker\read_json_command(STDIN, 4096, 4);
    if (!is_array($command) || array_keys($command) !== ['actor', 'ids'] || !is_int($command['actor']) || $command['actor'] < 1
        || !is_array($command['ids']) || $command['ids'] === [] || count($command['ids']) > 100 || !array_is_list($command['ids'])
        || array_any($command['ids'], static fn(mixed $id): bool => !is_int($id) || $id < 1 || $id > 65535)) {
        throw new RuntimeException('Invalid command');
    }
    // Only the main collector pushes its tables out.
    if ((int) ($config['poller_id'] ?? 1) !== 1) {
        $status = 'not_primary';
        throw new RuntimeException('Not the primary collector');
    }
    foreach ($command['ids'] as $id) {
        if ($id === 1) {
            $skipped[] = $id;
            continue;
        }
        $dbhost = db_fetch_cell_prepared('SELECT dbhost FROM poller WHERE id = ?', [$id]);
        if ($dbhost === 'localhost') {
            $skipped[] = $id;
            continue;
        }
        if ($dbhost !== false && $dbhost !== null && replicate_out($id)) {
            if (db_execute_prepared('UPDATE poller SET last_sync = NOW() WHERE id = ?', [$id]) === false) {
                $failed[] = $id;
            } else {
                $synchronized[] = $id;
            }
        } else {
            $failed[] = $id;
        }
    }
    $attempted = array_values(array_diff($command['ids'], [1]));
    $user = get_username($command['actor']);
    if ($failed !== []) {
        cacti_log('WARNING: Some selected Remote Data Collectors in [' . implode(', ', $attempted) . '] failed synchronization by user ' . $user . ', Successful/Failed[' . count($synchronized) . '/' . count($failed) . '].  See log for details.', false, 'WEBUI');
    } else {
        cacti_log('NOTE: All selected Remote Data Collectors in [' . implode(', ', $attempted) . '] synchronized correctly by user ' . $user, false, 'WEBUI');
    }
    $status = 'ok';
} catch (Throwable $error) {
    if ($status !== 'not_primary') {
        $status = 'failed';
    }
    cacti_log('ERROR: Collector synchronization worker failed: ' . get_class($error), false, 'WEBLOG');
}
$finishOutput('KADUPUL_COLLECTOR_SYNC_RESULT', ['status' => $status, 'synchronized' => $synchronized, 'failed' => $failed, 'skipped' => $skipped], JSON_THROW_ON_ERROR);
exit($status === 'ok' ? 0 : 1);
