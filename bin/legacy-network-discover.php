<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

// Starts the discoveries automation_networks.php's Discover Now action
// started, with the same checks, and reports each network's outcome.
// worker-io.php refuses a non-CLI request before anything else runs.
require_once __DIR__ . '/worker-io.php';

define('KADUPUL_REDACT_DATABASE_LOGS', true);
ob_start();
require __DIR__ . '/../include/cli_check.php';
require_once __DIR__ . '/../lib/poller.php';

$result = (new \Kadupul\Automation\Infrastructure\Legacy\LegacyDiscoveryStart(
    (int) $config['poller_id'],
    (string) $config['url_path'],
    static fn(): mixed => \Kadupul\LegacyWorker\read_json_command(STDIN, 4096, 4),
    static function (int $actor): void {
        $_SESSION = ['sess_user_id' => $actor];
        // A failed read must not read as a missing or idle network.
        define('KADUPUL_THROW_DATABASE_ERRORS', true);
    },
    static fn(int $id): mixed => db_fetch_row_prepared('SELECT enabled, poller_id FROM automation_networks WHERE id = ?', [$id]),
    static fn(int $id): mixed => db_fetch_cell_prepared('SELECT COUNT(*) FROM automation_processes WHERE network_id = ?', [$id]),
    static fn(string $name): mixed => read_config_option($name),
    static fn(string $binary, array $argv): mixed => exec_background($binary, $argv),
    static fn(int $poller, string $url): mixed => call_remote_data_collector($poller, $url, 'AUTOM8'),
    static fn(): mixed => sleep(2),
))->run();

ob_end_clean();
print \Kadupul\Automation\Infrastructure\Legacy\LegacyDiscoveryLauncher::MARKER . '=' . json_encode($result, JSON_FORCE_OBJECT) . PHP_EOL;
exit($result['status'] === 'ok' ? 0 : 1);
