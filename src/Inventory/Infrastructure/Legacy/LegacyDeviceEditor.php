<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Infrastructure\Legacy;

use Kadupul\Inventory\Application\Port\DeviceEditor;
use Kadupul\Inventory\Application\Query\InventoryAccessDenied;
use Kadupul\Inventory\Domain\Device;
use Kadupul\Inventory\Domain\DeviceEditConflict;
use Kadupul\Platform\Contract\DatabaseConnection;
use Symfony\Component\Process\Process;

/**
 * Reads devices from the legacy tables for editing and saves them through the edit worker process.
 */
final readonly class LegacyDeviceEditor implements DeviceEditor
{
    /**
     * Binds the adapter to the database, the visibility rules and the project directory that holds the worker script.
     */
    public function __construct(private DatabaseConnection $database, private LegacyDeviceVisibility $visibility, private string $projectDir) {}
    /**
     * Returns the device, or null when it does not exist, is deleted or is not visible to the user.
     */
    public function findVisible(int $userId, int $id): ?Device
    {
        $query = $this->database->get()->prepare("SELECT DISTINCT h.id, h.description, h.hostname, h.notes, h.disabled, h.location, h.external_id, h.site_id, h.device_threads, h.snmp_port, h.snmp_timeout, h.max_oids, h.bulk_walk_size, h.availability_method, h.ping_method, h.ping_port, h.ping_timeout, h.ping_retries, h.snmp_version, h.snmp_auth_protocol, h.snmp_priv_protocol, h.snmp_context, h.snmp_engine_id
            FROM host h LEFT JOIN graph_local gl ON gl.host_id = h.id
            WHERE h.id = ? AND h.deleted = '' AND (" . $this->visibility->predicate($userId) . ')');
        $query->execute([$id]);
        $row = $query->fetch(\PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        return new Device(
            is_scalar($row['id'] ?? null) ? (int) $row['id'] : 0,
            is_scalar($row['description'] ?? null) ? (string) $row['description'] : '',
            is_scalar($row['hostname'] ?? null) ? (string) $row['hostname'] : '',
            is_scalar($row['notes'] ?? null) ? (string) $row['notes'] : '',
            ($row['disabled'] ?? '') !== 'on',
            is_scalar($row['location'] ?? null) ? (string) $row['location'] : '',
            is_scalar($row['external_id'] ?? null) ? (string) $row['external_id'] : '',
            is_scalar($row['site_id'] ?? null) ? (int) $row['site_id'] : 0,
            array_intersect_key($row, \Kadupul\Inventory\Domain\DevicePolling::DEFAULTS),
            array_intersect_key($row, \Kadupul\Inventory\Domain\DeviceSnmpConfiguration::PUBLIC_DEFAULTS),
        );
    }
    /**
     * Saves the device in the edit worker, which rechecks the revision.
     *
     * @throws DeviceEditConflict When the device changed since $expectedRevision was issued.
     * @throws InventoryAccessDenied When the worker denies the user.
     * @throws \InvalidArgumentException When the SNMP settings are incompatible with the stored credentials.
     * @throws \RuntimeException When the outcome is unknown or the save could not be completed.
     */
    public function save(int $userId, Device $device, string $expectedRevision): void
    {
        // Fixed executable and script, argument array, stdin payload: no shell.
        $process = new Process([PHP_BINDIR . '/php', $this->projectDir . '/bin/legacy-device-edit.php'], $this->projectDir);
        $process->setTimeout(60);
        $process->setInput(json_encode(['correlation_id' => bin2hex(random_bytes(16)), 'actor' => $userId, 'id' => $device->id, 'revision' => $expectedRevision,
            'description' => $device->description(), 'hostname' => $device->hostname(), 'notes' => $device->notes(), 'enabled' => $device->enabled(),
            'location' => $device->location(), 'external_id' => $device->externalId(), 'site_id' => $device->siteId(), 'polling' => $device->polling(), 'snmp' => $device->snmpChange()->fields], JSON_THROW_ON_ERROR));
        $process->run();
        if (preg_match('/KADUPUL_EDIT_RESULT=(\{[^\r\n]+\})/', $process->getOutput(), $match) !== 1) {
            throw new \RuntimeException('Save outcome is unknown. Reload the device before retrying.');
        }
        $decoded = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
        $status = is_array($decoded) && is_string($decoded['status'] ?? null) ? $decoded['status'] : '';
        if ($status === 'snmp_invalid') {
            throw new \InvalidArgumentException('SNMP settings and stored credentials are incompatible. Replace credentials or review the selected settings.');
        }
        if ($status === 'conflict') {
            throw new DeviceEditConflict('This device changed. Reload it before saving.');
        }
        if ($status === 'denied') {
            throw new InventoryAccessDenied(false);
        }
        if (!$process->isSuccessful() || $status !== 'ok') {
            throw new \RuntimeException('Save could not be completed. Reload the device before retrying.');
        }
    }
}
