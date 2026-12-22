<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Infrastructure\Legacy;

use Kadupul\Inventory\Application\Port\DeviceRemovals;
use Kadupul\Inventory\Application\Query\InventoryAccessDenied;
use Kadupul\Inventory\Domain\DeviceRemovalPolicy;
use Kadupul\Inventory\Domain\DeviceSelection;
use Kadupul\Inventory\Application\Command\DevicesNotFound;
use Kadupul\Inventory\Domain\DeviceEditConflict;
use Kadupul\Platform\Contract\DatabaseConnection;
use Symfony\Component\Process\Process;

/**
 * Looks up devices for removal and removes them by running the removal worker script in a separate PHP process.
 */
final readonly class LegacyDeviceRemovals implements DeviceRemovals
{
    /**
     * Binds the adapter to the database, the device state reader and the project directory that holds the worker script.
     */
    public function __construct(private DatabaseConnection $database, private LegacyDeviceStates $states, private string $projectDir) {}
    /**
     * Returns the visible devices with the graphs and data sources that removal would affect.
     *
     * @param array<int|string, mixed> $ids
     * @return list<\Kadupul\Inventory\Domain\DeviceRemoval>
     * @throws DevicesNotFound When a selected device does not exist or is not visible.
     */
    public function findVisible(int $actorId, array $ids): array
    {
        $removals = [];
        foreach ($this->states->findVisible($actorId, $ids) as $device) {
            $removals[] = DeviceRemovalSnapshot::read($this->database->get(), $device);
        }
        return $removals;
    }
    /**
     * Removes the selected devices in the worker.
     *
     * @throws DeviceEditConflict When the devices or their graphs and data sources changed, or shared data sources or aggregate graphs block removing them.
     * @throws InventoryAccessDenied When the worker denies the actor.
     * @throws DevicesNotFound When a selected device is missing.
     * @throws \RuntimeException When the outcome is unknown or could not be confirmed.
     */
    public function remove(int $actorId, DeviceSelection $selection, DeviceRemovalPolicy $policy): void
    {
        $setting = $this->database->get()->query("SELECT value FROM settings WHERE name = 'path_php_binary'");
        $configured = $setting === false ? false : $setting->fetchColumn();
        $binary = is_string($configured) && trim($configured) !== '' ? trim($configured) : PHP_BINDIR . (PHP_OS_FAMILY === 'Windows' ? '/php.exe' : '/php');
        $process = new Process([$binary, $this->projectDir . '/bin/legacy-device-remove.php'], $this->projectDir);
        $process->setTimeout(120);
        $process->setInput(json_encode(['actor' => $actorId, 'selection' => $selection->revisions, 'policy' => $policy->value], JSON_THROW_ON_ERROR));
        $process->run();
        if (preg_match('/KADUPUL_REMOVE_RESULT=(\{[^\r\n]+\})/', $process->getOutput(), $match) !== 1) {
            throw new \RuntimeException('Device removal outcome is unknown.');
        }
        try {
            $decoded = json_decode($match[1], true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new \RuntimeException('Device removal outcome is unknown.');
        }
        $status = is_array($decoded) && is_string($decoded['status'] ?? null) ? $decoded['status'] : '';
        if ($status === 'conflict') {
            throw new DeviceEditConflict('Selected devices or their graphs and data sources changed. Reload the confirmation before removing devices.');
        }
        if ($status === 'shared') {
            throw new DeviceEditConflict('Shared data sources or aggregate graphs must be detached before removing graphs and data sources.');
        }
        if ($status === 'denied') {
            throw new InventoryAccessDenied(false);
        }
        if ($status === 'missing') {
            throw new DevicesNotFound();
        }
        if (!$process->isSuccessful() || $status !== 'ok') {
            throw new \RuntimeException('Device removal could not be confirmed.');
        }
    }
}
