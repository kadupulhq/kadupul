<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

// Starts the discoveries automation_networks.php's Discover Now action
// started, with the same checks, and reports each network's outcome.

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('KADUPUL_REDACT_DATABASE_LOGS', true);
ob_start();
require __DIR__ . '/../include/cli_check.php';
require_once __DIR__ . '/../lib/poller.php';

$result = ['status' => 'failed'];
require_once __DIR__ . '/worker-io.php';
try {
    $command = \Kadupul\LegacyWorker\read_json_command(STDIN, 4096, 4);
    $ids = is_array($command) ? ($command['networks'] ?? null) : null;
    if (!is_array($command) || array_diff(array_keys($command), ['actor', 'networks', 'debug']) !== []
        || !is_int($command['actor'] ?? null) || $command['actor'] < 1 || !is_bool($command['debug'] ?? null)
        || !is_array($ids) || $ids === [] || count($ids) > 100 || !array_is_list($ids)
        || array_filter($ids, static fn(mixed $id): bool => !is_int($id) || $id < 1 || $id > 4294967295) !== []) {
        throw new InvalidArgumentException('Invalid command');
    }
    $_SESSION = ['sess_user_id' => $command['actor']];
    // A failed read must not read as a missing or idle network.
    define('KADUPUL_THROW_DATABASE_ERRORS', true);
    $outcomes = [];
    $started = false;
    foreach ($ids as $id) {
        $network = db_fetch_row_prepared('SELECT enabled, poller_id FROM automation_networks WHERE id = ?', [$id]);
        if (!cacti_sizeof($network)) {
            $outcomes[$id] = 'missing';
        } elseif ($network['enabled'] != 'on') {
            $outcomes[$id] = 'disabled';
        } elseif (db_fetch_cell_prepared('SELECT COUNT(*) FROM automation_processes WHERE network_id = ?', [$id])) {
            $outcomes[$id] = 'running';
        } else {
            if ($config['poller_id'] == $network['poller_id']) {
                $argv = ['-q', read_config_option('path_webroot') . '/poller_automation.php', '--network=' . $id, '--force'];
                if ($command['debug']) {
                    $argv[] = '--debug';
                }
                exec_background(read_config_option('path_php_binary'), $argv);
            } else {
                // remote_agent.php answers a started discovery with an empty body, so only a failed
                // request (false) shows the collector did not answer; legacy ignored it.
                if (call_remote_data_collector($network['poller_id'], $config['url_path'] . 'remote_agent.php?action=discover&network=' . $id . ($command['debug'] ? '&debug=true' : ''), 'AUTOM8') === false) {
                    $outcomes[$id] = 'unreachable';
                    continue;
                }
            }
            $outcomes[$id] = 'started';
            $started = true;
        }
    }
    // As on the legacy page, give the started processes time to register before the list is shown.
    if ($started) {
        sleep(2);
    }
    $result = ['status' => 'ok', 'networks' => $outcomes];
} catch (Throwable) {
    $result = ['status' => 'failed'];
}

ob_end_clean();
print \Kadupul\Automation\Infrastructure\Legacy\LegacyDiscoveryLauncher::MARKER . '=' . json_encode($result, JSON_FORCE_OBJECT) . PHP_EOL;
exit($result['status'] === 'ok' ? 0 : 1);
