<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

// automation_devices.php's Add Device action: suggests the Device Template the
// Device Rules match, and adds discovery results through automation_add_device()
// with the same per-device settings, reporting each result's outcome.
// worker-io.php refuses a non-CLI request before anything else runs.
require_once __DIR__ . '/worker-io.php';

define('KADUPUL_REDACT_DATABASE_LOGS', true);
ob_start();
require __DIR__ . '/../include/cli_check.php';
require_once __DIR__ . '/../lib/api_automation.php';
require_once __DIR__ . '/../lib/api_automation_tools.php';
require_once __DIR__ . '/../lib/api_data_source.php';
require_once __DIR__ . '/../lib/api_device.php';
require_once __DIR__ . '/../lib/api_graph.php';
require_once __DIR__ . '/../lib/api_tree.php';
require_once __DIR__ . '/../lib/data_query.php';
require_once __DIR__ . '/../lib/poller.php';
require_once __DIR__ . '/../lib/snmp.php';
require_once __DIR__ . '/../lib/template.php';
require_once __DIR__ . '/../lib/utility.php';

$result = (new \Kadupul\Automation\Infrastructure\Legacy\LegacyDiscoveredDeviceAdd(
    static fn(): mixed => \Kadupul\LegacyWorker\read_json_command(STDIN, 8192, 4),
    static fn(): bool => define('KADUPUL_THROW_DATABASE_ERRORS', true),
    static fn(array $ids): mixed => db_fetch_assoc_prepared('SELECT sysName, sysDescr FROM automation_devices WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY id', $ids),
    static fn(string $sysDescr, string $sysName): mixed => automation_find_os($sysDescr, '', $sysName),
    static function (int $actor): void {
        $_SESSION = ['sess_user_id' => $actor];
    },
    static fn(int $id): mixed => db_fetch_row_prepared('SELECT * FROM automation_devices WHERE id = ?', [$id]),
    static fn(mixed $network): mixed => db_fetch_row_prepared('SELECT ping_method, ping_port, ping_timeout, ping_retries FROM automation_networks WHERE id = ?', [$network]),
    static fn(array $device): mixed => automation_add_device($device, true),
    __('Added manually through device automation interface.'),
))->run();

ob_end_clean();
print \Kadupul\Automation\Infrastructure\Legacy\LegacyDiscoveredDeviceAdder::MARKER . '=' . json_encode($result, JSON_INVALID_UTF8_SUBSTITUTE) . PHP_EOL;
exit($result['status'] === 'ok' ? 0 : 1);
