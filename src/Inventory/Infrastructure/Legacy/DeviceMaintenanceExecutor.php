<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Infrastructure\Legacy;

use Kadupul\Inventory\Domain\DeviceMaintenanceRequest;
use Kadupul\Inventory\Domain\DeviceMaintenanceState;
use Kadupul\Inventory\Application\ReadModel\DeviceMaintenanceResult;
use Kadupul\Platform\Contract\CollectorAddress;
use PDO;

/**
 * Runs maintenance actions for a device against the primary database and, for a remote device, its collector.
 * Diagnostic output is cleaned of SNMP credentials before it is returned.
 */
final class DeviceMaintenanceExecutor
{
    /**
     * Sets the web path of the installation, used to address remote collectors.
     *
     * @param string $basePath Absolute URL path without a scheme or host.
     */
    public function __construct(private readonly string $basePath = '/') {}

    /**
     * Performs the requested action and reports the outcome.
     * Supports toggling selective device debug, connectivity checks, refreshing the poller cache (verified against the collector), and reloading or diagnosing data queries.
     *
     * @param ?PDO $remote The collector's connection, or null when the device is on the primary.
     * @param array<string, mixed> $host The device's row, including SNMP credentials to redact from output.
     * @throws \RuntimeException When a remote step or a confirmation fails.
     */
    public function execute(PDO $primary, ?PDO $remote, DeviceMaintenanceState $state, DeviceMaintenanceRequest $request, #[\SensitiveParameter] array $host): DeviceMaintenanceResult
    {
        $id = $state->device->id;
        /** @var array<string, mixed> $remoteHost */
        $remoteHost = [];
        if ($remote !== null && in_array($request->operation, ['query-diagnostics', 'connectivity'], true)) {
            $query = $remote->prepare("SELECT snmp_community, snmp_username, snmp_password, snmp_priv_passphrase FROM host WHERE id = ? AND poller_id = ? AND deleted = ''");
            $query->execute([$id, $state->device->pollerId]);
            $fetched = $query->fetch(PDO::FETCH_ASSOC);
            if (!is_array($fetched) || $fetched === []) {
                throw new \RuntimeException('Remote diagnostics credentials unavailable');
            }
            $remoteHost = $fetched;
        }
        $clean = static fn(string $text): string => DeviceDiagnosticText::clean($text, $host, $remoteHost);
        if (in_array($request->operation, ['enable-debug', 'disable-debug'], true)) {
            $enabled = $request->operation === 'enable-debug';
            foreach (array_filter([$primary, $remote]) as $database) {
                $this->setDebug($database, $id, $enabled);
            }
            return new DeviceMaintenanceResult(true, $enabled ? 'Device debug enabled.' : 'Device debug disabled.');
        }
        if ($request->operation === 'connectivity') {
            ob_start();
            try {
                if ($remote === null) {
                    api_device_ping_device($id);
                } else {
                    echo $this->remoteProbe($primary, $state->device->pollerId, $id);
                }
                $output = (string) ob_get_contents();
            } finally {
                ob_end_clean();
            }
            return new DeviceMaintenanceResult(true, 'Connectivity check finished.', $clean($output));
        }
        if ($request->operation === 'refresh-cache') {
            push_out_host($id);
            if ($remote !== null) {
                $read = static function (PDO $db) use ($id): array {
                    $query = $db->prepare('SELECT local_data_id, poller_id, action, hostname, snmp_version, snmp_community, snmp_port, snmp_timeout, snmp_username, snmp_password, snmp_auth_protocol, snmp_priv_passphrase, snmp_priv_protocol, snmp_context, snmp_engine_id, rrd_name FROM poller_item WHERE host_id = ? ORDER BY local_data_id, rrd_name');
                    $query->execute([$id]);
                    $rows = [];
                    foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
                        if (!is_array($row)) {
                            throw new \RuntimeException('Collector polling cache could not be confirmed');
                        }
                        $normalized = [];
                        foreach ($row as $column => $value) {
                            $normalized[(string) $column] = $value === null ? null : (is_scalar($value) ? (string) $value : throw new \RuntimeException('Collector polling cache could not be confirmed'));
                        }
                        $rows[] = $normalized;
                    }
                    return $rows;
                };
                if ($read($primary) !== $read($remote)) {
                    throw new \RuntimeException('Collector polling cache could not be confirmed');
                }
            }
            return new DeviceMaintenanceResult(true, 'Poller cache refreshed.');
        }
        $queries = $request->queryId > 0 ? [$request->queryId] : array_keys($state->queries);
        $completed = true;
        $output = '';
        try {
            unset($_SESSION['inventory_diagnostics_sanitized']);
            foreach ($queries as $queryId) {
                $completed = run_data_query($id, $queryId) !== false && $completed;
            }
            if ($request->operation === 'query-diagnostics') {
                if ($remote !== null && ($_SESSION['inventory_diagnostics_sanitized'] ?? false) !== true) {
                    throw new \RuntimeException('Remote diagnostic protocol unavailable');
                }
                $debugLog = debug_log_return('data_query');
                $output = $clean(is_scalar($debugLog) ? (string) $debugLog : '');
            }
        } finally {
            unset($_SESSION['debug_log'], $_SESSION['inventory_diagnostics_sanitized']);
        }
        return new DeviceMaintenanceResult($completed, 'Data queries reindexed.', $output);
    }

    /**
     * Asks a remote collector to ping the device and returns its sanitized output.
     * The collector address and path are validated, and the collector must report that its output was sanitized.
     *
     * @throws \RuntimeException When the address is refused, the probe fails or the reply is not in the expected form.
     */
    private function remoteProbe(PDO $primary, int $pollerId, int $deviceId): string
    {
        $query = $primary->prepare('SELECT hostname FROM poller WHERE id = ?');
        $query->execute([$pollerId]);
        $hostname = $query->fetchColumn();
        if (!is_string($hostname) || $hostname === '' || preg_match('/[\\\\\/\s@?#]/', $hostname) === 1
            || !str_starts_with($this->basePath, '/') || str_starts_with($this->basePath, '//')
            || str_contains($this->basePath, '..') || preg_match('/[\\\\\s?#]/', $this->basePath) === 1) {
            throw new \RuntimeException('Invalid remote collector address');
        }
        $host = CollectorAddress::host($hostname);
        $address = $host === null ? null : CollectorAddress::connectAddress($host, static fn(string $name): string => gethostbyname($name));
        if ($address === null) {
            throw new \RuntimeException('Remote collector address refused');
        }
        $urlHost = CollectorAddress::urlHost($host);
        $url = get_url_type() . '://' . $urlHost . rtrim($this->basePath, '/') . '/remote_agent.php?action=ping&safe_diagnostics=1&host_id=' . $deviceId;
        $configuredTimeout = read_config_option('remote_agent_timeout');
        $timeout = max(1, min(300, is_scalar($configuredTimeout) ? (int) $configuredTimeout : 0));
        $status = 0;
        $output = cacti_http($url, $timeout, [$urlHost], $status, $address);
        if ($output === false) {
            throw new \RuntimeException('Remote collector probe failed');
        }
        $payload = json_decode($output, true, 8, JSON_THROW_ON_ERROR);
        if (!is_array($payload) || ($payload['diagnostics_sanitized'] ?? false) !== true || !is_string($payload['output'] ?? null)) {
            throw new \RuntimeException('Remote diagnostic protocol unavailable');
        }
        return $payload['output'];
    }

    /**
     * Adds or removes the device in the selective debug list, confirming the stored value.
     * Runs in its own transaction unless the connection already has one.
     *
     * @throws \RuntimeException When the update cannot be saved or confirmed.
     */
    private function setDebug(PDO $db, int $id, bool $enabled): void
    {
        $ownsTransaction = !$db->inTransaction();
        try {
            if ($ownsTransaction && !$db->beginTransaction()) {
                throw new \RuntimeException('Debug transaction unavailable');
            }
            $db->exec("INSERT IGNORE INTO settings (name,value) VALUES ('selective_device_debug','')");
            $select = $db->query("SELECT value FROM settings WHERE name='selective_device_debug' FOR UPDATE");
            if ($select === false) {
                throw new \RuntimeException('Debug settings could not be confirmed');
            }
            $ids = array_filter(explode(',', (string) $select->fetchColumn()), static fn(string $value): bool => $value !== '' && $value !== (string) $id);
            if ($enabled) {
                $ids[] = (string) $id;
            }
            $ids = array_unique($ids);
            sort($ids, SORT_NUMERIC);
            $value = implode(',', $ids);
            $query = $db->prepare("UPDATE settings SET value = ? WHERE name='selective_device_debug'");
            $confirm = $query->execute([$value]) ? $db->query("SELECT value FROM settings WHERE name='selective_device_debug'") : false;
            if ($confirm === false || (string) $confirm->fetchColumn() !== $value) {
                throw new \RuntimeException('Debug settings could not be confirmed');
            }
            if ($ownsTransaction && !$db->commit()) {
                throw new \RuntimeException('Debug commit failed');
            }
        } catch (\Throwable $failure) {
            if ($ownsTransaction) {
                $this->rollbackIfActive($db);
            }
            throw $failure;
        }
    }

    private function rollbackIfActive(PDO $db): void
    {
        try {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
        } catch (\Throwable) {
            // Preserve the original unconfirmed write or commit failure.
        }
    }
}
