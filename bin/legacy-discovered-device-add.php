<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

// automation_devices.php's Add Device action: suggests the Device Template the
// Device Rules match, and adds discovery results through automation_add_device()
// with the same per-device settings, reporting each result's outcome.

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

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

$result = ['status' => 'failed'];
require_once __DIR__ . '/worker-io.php';
try {
    $command = \Kadupul\LegacyWorker\read_json_command(STDIN, 8192, 4);
    $ids = is_array($command) ? ($command['devices'] ?? null) : null;
    if (!is_array($command) || !in_array($command['command'] ?? null, ['suggest', 'add'], true)
        || !is_array($ids) || $ids === [] || count($ids) > 100 || !array_is_list($ids)
        || array_filter($ids, static fn(mixed $id): bool => !is_int($id) || $id < 1) !== []) {
        throw new InvalidArgumentException('Invalid command');
    }
    // A failed read must not read as a missing result or an unmatched rule.
    define('KADUPUL_THROW_DATABASE_ERRORS', true);
    if ($command['command'] === 'suggest') {
        if (array_diff(array_keys($command), ['command', 'devices']) !== []) {
            throw new InvalidArgumentException('Invalid command');
        }
        // As the legacy confirmation did: one template only when every device matches the same one.
        $hostTemplate = 0;
        $availability = 0;
        foreach (db_fetch_assoc_prepared('SELECT sysName, sysDescr FROM automation_devices WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY id', $ids) as $device) {
            $os = automation_find_os($device['sysDescr'], '', $device['sysName']);
            if (!isset($os['host_template']) || $os['host_template'] <= 0 || ($hostTemplate !== 0 && $hostTemplate !== (int) $os['host_template'])) {
                $hostTemplate = 0;
                $availability = 0;
                break;
            }
            $hostTemplate = (int) $os['host_template'];
            $availability = (int) $os['availability_method'];
        }
        $result = ['status' => 'ok', 'host_template' => $hostTemplate, 'availability_method' => $availability];
    } else {
        foreach (['actor', 'poller_id', 'host_template', 'availability_method'] as $field) {
            if (!is_int($command[$field] ?? null) || $command[$field] < 0) {
                throw new InvalidArgumentException('Invalid command');
            }
        }
        if (array_diff(array_keys($command), ['command', 'actor', 'devices', 'poller_id', 'host_template', 'availability_method']) !== [] || $command['actor'] < 1) {
            throw new InvalidArgumentException('Invalid command');
        }
        $_SESSION = ['sess_user_id' => $command['actor']];
        $outcomes = [];
        foreach ($ids as $id) {
            $d = db_fetch_row_prepared('SELECT * FROM automation_devices WHERE id = ?', [$id]);
            if (!cacti_sizeof($d)) {
                $outcomes[$id] = ['outcome' => 'missing', 'description' => ''];
                continue;
            }
            $d['poller_id']           = $command['poller_id'];
            $d['host_template']       = $command['host_template'];
            $d['availability_method'] = $command['availability_method'];
            $d['notes']               = __('Added manually through device automation interface.');
            $d['snmp_sysName']        = $d['sysName'];
            // Ping options come from the network that found the device.
            $n = db_fetch_row_prepared('SELECT ping_method, ping_port, ping_timeout, ping_retries FROM automation_networks WHERE id = ?', [$d['network_id']]);
            if (cacti_sizeof($n)) {
                $d['ping_method']  = $n['ping_method'];
                $d['ping_port']    = $n['ping_port'];
                $d['ping_timeout'] = $n['ping_timeout'];
                $d['ping_retries'] = $n['ping_retries'];
            }
            $hostId = automation_add_device($d, true);
            $outcomes[$id] = ['outcome' => $hostId ? 'added' : 'failed', 'description' => trim((string) $d['hostname']) !== '' ? (string) $d['hostname'] : (string) $d['ip']];
            // api_device_save() reports refusals through the session messages; one result's refusal must not mark the next.
            $_SESSION = ['sess_user_id' => $command['actor']];
        }
        $result = ['status' => 'ok', 'devices' => $outcomes];
    }
} catch (Throwable) {
    $result = ['status' => 'failed'];
}

ob_end_clean();
print \Kadupul\Automation\Infrastructure\Legacy\LegacyDiscoveredDeviceAdder::MARKER . '=' . json_encode($result, JSON_INVALID_UTF8_SUBSTITUTE) . PHP_EOL;
exit($result['status'] === 'ok' ? 0 : 1);
