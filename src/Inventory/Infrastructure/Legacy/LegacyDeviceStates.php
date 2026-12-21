<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Infrastructure\Legacy;

use Kadupul\Inventory\Application\Port\DeviceStates;
use Kadupul\Inventory\Application\Query\InventoryAccessDenied;
use Kadupul\Inventory\Domain\DeviceState;
use Kadupul\Inventory\Domain\DeviceSelection;
use Kadupul\Inventory\Application\Command\DevicesNotFound;
use Kadupul\Inventory\Domain\DeviceEditConflict;
use Kadupul\Platform\Contract\DatabaseConnection;
use Symfony\Component\Process\Process;

/**
 * Reads device state from the legacy tables and applies bulk device operations by running the state worker script in a separate PHP process.
 * The bulk operations are enabling or disabling, clearing statistics, template synchronization, option and SNMP changes, assignment and automation rules.
 */
final readonly class LegacyDeviceStates implements DeviceStates, \Kadupul\Inventory\Application\Port\DeviceAutomation, \Kadupul\Inventory\Application\Port\DeviceSnmpSettings, \Kadupul\Inventory\Application\Port\DeviceBulkAssignments, \Kadupul\Inventory\Application\Port\DeviceOptions, \Kadupul\Inventory\Application\Port\DeviceStatistics, \Kadupul\Inventory\Application\Port\DeviceTemplateSynchronization
{
    /**
     * Binds the adapter to the database, the visibility rules and the project directory that holds the worker script.
     */
    public function __construct(private DatabaseConnection $database, private LegacyDeviceVisibility $visibility, private string $projectDir) {}
    /**
     * Builds a device state snapshot from a device row.
     *
     * @param array<string, mixed> $row Map from string to mixed.
     */
    public static function state(array $row): DeviceState
    {
        return new DeviceState(
            is_scalar($row['id'] ?? null) ? (int) $row['id'] : 0,
            is_scalar($row['description'] ?? null) ? (string) $row['description'] : '',
            is_scalar($row['hostname'] ?? null) ? (string) $row['hostname'] : '',
            ($row['disabled'] ?? '') !== 'on',
            is_scalar($row['site_id'] ?? null) ? (int) $row['site_id'] : 0,
            is_scalar($row['poller_id'] ?? null) ? (int) $row['poller_id'] : 0,
            is_scalar($row['host_template_id'] ?? null) ? (int) $row['host_template_id'] : 0,
            array_map(static fn(mixed $value): string => is_scalar($value) ? (string) $value : '', array_intersect_key($row, \Kadupul\Inventory\Domain\DeviceOptionsChange::DEFAULTS)),
            array_map(static fn(mixed $value): string => is_scalar($value) ? (string) $value : '', array_intersect_key($row, \Kadupul\Inventory\Domain\DeviceSnmpConfiguration::PUBLIC_DEFAULTS)),
        );
    }
    /**
     * Returns the state of every selected device.
     *
     * @param array<int|string, mixed> $ids
     * @return list<DeviceState>
     * @throws DevicesNotFound When a selected device does not exist, is deleted or is not visible to the actor.
     * @throws \InvalidArgumentException When the ids are not 1 to 100 valid, unique ids.
     */
    public function findVisible(int $actorId, array $ids): array
    {
        $ids = DeviceSelection::validateIds($ids);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $query = $this->database->get()->prepare("SELECT DISTINCT h.id, h.description, h.hostname, h.disabled, h.site_id, h.poller_id, h.host_template_id, h.location, h.device_threads, h.snmp_port, h.snmp_timeout, h.max_oids, h.bulk_walk_size, h.availability_method, h.ping_method, h.ping_port, h.ping_timeout, h.ping_retries, h.snmp_version, h.snmp_auth_protocol, h.snmp_priv_protocol, h.snmp_context, h.snmp_engine_id FROM host h LEFT JOIN graph_local gl ON gl.host_id = h.id WHERE h.id IN ($placeholders) AND h.deleted = '' AND (" . $this->visibility->predicate($actorId) . ') ORDER BY h.id');
        $query->execute($ids);
        $rows = $query->fetchAll(\PDO::FETCH_ASSOC);
        if (count($rows) !== count($ids)) {
            throw new DevicesNotFound();
        }
        $states = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new DevicesNotFound();
            }
            /** @var array<string, mixed> $row */
            $states[] = self::state($row);
        }
        return $states;
    }
    /**
     * Enables or disables every device in the selection.
     */
    public function setEnabled(int $actorId, DeviceSelection $selection, bool $enabled): void
    {
        $this->run($actorId, $selection, ['enabled' => $enabled]);
    }
    /**
     * Clears the statistics of every device in the selection.
     */
    public function clearStatistics(int $actorId, DeviceSelection $selection): void
    {
        $this->run($actorId, $selection, ['operation' => 'clear-statistics']);
    }
    /**
     * Synchronizes every device in the selection with its template.
     */
    public function synchronizeTemplates(int $actorId, DeviceSelection $selection): void
    {
        $this->run($actorId, $selection, ['operation' => 'sync-template']);
    }
    /**
     * Applies the option change to every device in the selection.
     */
    public function changeOptions(int $actorId, DeviceSelection $selection, \Kadupul\Inventory\Domain\DeviceOptionsChange $change): void
    {
        $this->run($actorId, $selection, ['operation' => 'options', 'changes' => $change->fields]);
    }
    /**
     * Applies the site, template or collector assignment to every device in the selection.
     */
    public function assign(int $actorId, DeviceSelection $selection, \Kadupul\Inventory\Domain\DeviceBulkAssignment $assignment): void
    {
        $this->run($actorId, $selection, ['operation' => 'assign', 'kind' => $assignment->kind, 'target' => $assignment->targetId]);
    }
    /**
     * Applies the SNMP change to every device in the selection.
     */
    public function changeSnmp(int $actorId, DeviceSelection $selection, \Kadupul\Inventory\Domain\DeviceBulkSnmpChange $change): void
    {
        $this->run($actorId, $selection, ['operation' => 'snmp', 'changes' => $change->fields]);
    }
    /**
     * Applies the automation rules to every device in the selection.
     */
    public function applyRules(int $actorId, DeviceSelection $selection): void
    {
        $this->run($actorId, $selection, ['operation' => 'automation']);
    }
    /**
     * Sends the operation to the state worker and checks its reported outcome.
     *
     * @param array<string, mixed> $operation The operation name and its parameters, added to the actor and selection.
     * @throws \InvalidArgumentException When the SNMP settings are incompatible with the stored credentials.
     * @throws DeviceEditConflict When the selected devices changed since the confirmation page was shown.
     * @throws InventoryAccessDenied When the worker denies the actor.
     * @throws DevicesNotFound When a selected device is missing.
     * @throws \RuntimeException When the outcome is unknown or could not be confirmed.
     */
    private function run(int $actorId, DeviceSelection $selection, array $operation): void
    {
        $setting = $this->database->get()->query("SELECT value FROM settings WHERE name = 'path_php_binary'");
        $configured = $setting === false ? false : $setting->fetchColumn();
        $binary = is_string($configured) && trim($configured) !== '' ? trim($configured) : PHP_BINDIR . (PHP_OS_FAMILY === 'Windows' ? '/php.exe' : '/php');
        $process = new Process([$binary, $this->projectDir . '/bin/legacy-device-state.php'], $this->projectDir);
        $process->setTimeout(120);
        $process->setInput(json_encode(['actor' => $actorId, 'selection' => $selection->revisions] + $operation, JSON_THROW_ON_ERROR));
        $process->run();
        if (preg_match('/KADUPUL_STATE_RESULT=(\{[^\r\n]+\})/', $process->getOutput(), $match) !== 1) {
            throw new \RuntimeException('Device state change outcome is unknown.');
        }
        try {
            $decoded = json_decode($match[1], true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw new \RuntimeException('Device state change outcome is unknown.', 0, $error);
        }
        $status = is_array($decoded) && is_string($decoded['status'] ?? null) ? $decoded['status'] : '';
        if ($status === 'snmp_invalid') {
            throw new \InvalidArgumentException('SNMP settings and stored credentials are incompatible. Replace credentials or review the selected settings.');
        }
        if ($status === 'conflict') {
            throw new DeviceEditConflict('Selected devices changed. Reload the confirmation before saving.');
        }
        if ($status === 'denied') {
            throw new InventoryAccessDenied(false);
        }
        if ($status === 'missing') {
            throw new DevicesNotFound();
        }
        if (!$process->isSuccessful() || $status !== 'ok') {
            throw new \RuntimeException('Device state change could not be confirmed.');
        }
    }
}
