<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Infrastructure\Legacy;

use Kadupul\Inventory\Application\Port\DevicePlacements;
use Kadupul\Inventory\Domain\DevicePlacement;
use Kadupul\Inventory\Domain\DeviceSelection;
use Kadupul\Inventory\Domain\DeviceEditConflict;
use Kadupul\Inventory\Application\Query\InventoryAccessDenied;
use Kadupul\Platform\Contract\DatabaseConnection;
use Symfony\Component\Process\Process;

/**
 * Places devices in graph trees or reports by running the placement worker script in a separate PHP process.
 */
final readonly class LegacyDevicePlacements implements DevicePlacements
{
    /**
     * Binds the adapter to the database and the project directory that holds the worker script.
     */
    public function __construct(private DatabaseConnection $database, private string $projectDir) {}
    /**
     * Places the selected devices in the worker.
     *
     * @throws DeviceEditConflict When the selected devices changed since the confirmation page was shown.
     * @throws InventoryAccessDenied When the worker denies the actor.
     * @throws \RuntimeException When the outcome is unknown or could not be confirmed.
     */
    public function place(int $actorId, DeviceSelection $selection, DevicePlacement $placement): void
    {
        $setting = $this->database->get()->query("SELECT value FROM settings WHERE name = 'path_php_binary'");
        $configured = $setting === false ? false : $setting->fetchColumn();
        $binary = is_string($configured) && trim($configured) !== '' ? trim($configured) : PHP_BINDIR . (PHP_OS_FAMILY === 'Windows' ? '/php.exe' : '/php');
        $process = new Process([$binary, $this->projectDir . '/bin/legacy-device-placement.php'], $this->projectDir);
        $process->setTimeout(120);
        $process->setInput(json_encode(['actor' => $actorId, 'selection' => $selection->revisions, 'kind' => $placement->kind, 'destination' => $placement->destination, 'timespan' => $placement->timespan, 'alignment' => $placement->alignment], JSON_THROW_ON_ERROR));
        $process->run();
        if (preg_match('/KADUPUL_PLACEMENT_RESULT=(\{[^\r\n]+\})/', $process->getOutput(), $match) !== 1) {
            throw new \RuntimeException('Placement outcome is unknown');
        }
        try {
            $decoded = json_decode($match[1], true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw new \RuntimeException('Placement outcome is unknown', 0, $error);
        }
        $status = is_array($decoded) && is_string($decoded['status'] ?? null) ? $decoded['status'] : '';
        if ($status === 'conflict') {
            throw new DeviceEditConflict('Selected devices changed. Reload the confirmation before saving.');
        }
        if ($status === 'denied') {
            throw new InventoryAccessDenied(false);
        }
        if (!$process->isSuccessful() || $status !== 'ok') {
            throw new \RuntimeException('Placement could not be confirmed');
        }
    }
}
