<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Infrastructure\Legacy;

use Kadupul\Inventory\Application\Port\DeviceMaintenance;
use Kadupul\Inventory\Application\ReadModel\DeviceMaintenanceResult;
use Kadupul\Inventory\Application\Query\InventoryAccessDenied;
use Kadupul\Inventory\Domain\DeviceMaintenanceState;
use Kadupul\Inventory\Domain\DeviceMaintenanceRequest;
use Kadupul\Inventory\Domain\DeviceEditConflict;
use Kadupul\Platform\Contract\DatabaseConnection;
use Symfony\Component\Process\Process;

/**
 * Reads device maintenance state from the legacy tables and runs actions through the maintenance worker process.
 */
final readonly class LegacyDeviceMaintenance implements DeviceMaintenance
{
    /**
     * Binds the adapter to the database, the visibility rules, the state reader and the project directory that holds the worker script.
     */
    public function __construct(private DatabaseConnection $database, private LegacyDeviceVisibility $visibility, private DeviceMaintenanceRecords $records, private string $projectDir) {}
    /**
     * Returns the device's maintenance state, or null when it does not exist, is deleted or is not visible to the actor.
     */
    public function findVisible(int $actorId, int $id): ?DeviceMaintenanceState
    {
        $query = $this->database->get()->prepare("SELECT DISTINCT h.id, h.description, h.hostname, h.disabled, h.site_id, h.poller_id, h.host_template_id, h.location, h.device_threads, h.snmp_port, h.snmp_timeout, h.max_oids, h.bulk_walk_size, h.availability_method, h.ping_method, h.ping_port, h.ping_timeout, h.ping_retries, h.snmp_version, h.snmp_auth_protocol, h.snmp_priv_protocol, h.snmp_context, h.snmp_engine_id FROM host h LEFT JOIN graph_local gl ON gl.host_id = h.id WHERE h.id = ? AND h.deleted = '' AND (" . $this->visibility->predicate($actorId) . ')');
        $query->execute([$id]);
        $row = $query->fetch(\PDO::FETCH_ASSOC);
        return is_array($row) ? $this->records->snapshot($this->database->get(), $row) : null;
    }
    /**
     * Runs the action in the maintenance worker after rechecking it against $state.
     *
     * @throws \InvalidArgumentException When $state belongs to another device, the action does not fit it, or the worker rejects the action.
     * @throws DeviceEditConflict When the device changed since $revision was issued.
     * @throws InventoryAccessDenied When the worker denies the actor.
     * @throws \RuntimeException When the outcome is unknown or could not be confirmed.
     */
    public function execute(int $actorId, int $id, DeviceMaintenanceRequest $request, string $revision, DeviceMaintenanceState $state): DeviceMaintenanceResult
    {
        if ($state->device->id !== $id) {
            throw new \InvalidArgumentException('Maintenance state does not match the device.');
        }
        $state->assertRequest($request, $revision);
        $setting = $this->database->get()->query("SELECT value FROM settings WHERE name = 'path_php_binary'");
        $configured = $setting === false ? false : $setting->fetchColumn();
        $binary = is_string($configured) && trim($configured) !== '' ? trim($configured) : PHP_BINDIR . (PHP_OS_FAMILY === 'Windows' ? '/php.exe' : '/php');
        $process = new Process([$binary, $this->projectDir . '/bin/legacy-device-maintenance.php'], $this->projectDir);
        $process->setTimeout(DeviceWorkerTimeout::maintenance($state, $request));
        $process->setInput(json_encode(['actor' => $actorId, 'id' => $id, 'operation' => $request->operation, 'query' => $request->queryId, 'revision' => $revision], JSON_THROW_ON_ERROR));
        $process->run();
        if (preg_match('/KADUPUL_MAINTENANCE_RESULT=(\{[^\r\n]+\})/', $process->getOutput(), $match) !== 1) {
            throw new \RuntimeException('Device maintenance outcome is unknown.');
        }
        try {
            $result = json_decode($match[1], true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new \RuntimeException('Device maintenance outcome is unknown.');
        }
        if (!is_array($result)) {
            throw new \RuntimeException('Device maintenance outcome is unknown.');
        }
        $status = $result['status'] ?? '';
        if ($status === 'denied') {
            throw new InventoryAccessDenied(false);
        }
        if ($status === 'conflict') {
            throw new DeviceEditConflict('This device changed. Reload it before saving.');
        }
        if ($status === 'invalid') {
            throw new \InvalidArgumentException('Select a valid device maintenance action and query.');
        }
        if (!$process->isSuccessful() || $status !== 'ok' || !is_bool($result['completed'] ?? null) || !is_string($result['message'] ?? null) || !is_string($result['output'] ?? null) || strlen($result['output']) > 65536) {
            throw new \RuntimeException('Device maintenance could not be confirmed.');
        }
        return new DeviceMaintenanceResult($result['completed'], $result['message'], $result['output']);
    }
}
