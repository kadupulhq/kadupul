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
        [$status, $successful] = DeviceSelectionWorker::run(
            $this->database->get(),
            $this->projectDir,
            'legacy-device-placement.php',
            ['actor' => $actorId, 'selection' => $selection->revisions, 'kind' => $placement->kind, 'destination' => $placement->destination, 'timespan' => $placement->timespan, 'alignment' => $placement->alignment],
            'KADUPUL_PLACEMENT_RESULT',
            8,
            'Placement outcome is unknown',
        );
        if ($status === 'conflict') {
            throw new DeviceEditConflict('Selected devices changed. Reload the confirmation before saving.');
        }
        if ($status === 'denied') {
            throw new InventoryAccessDenied(false);
        }
        if (!$successful || $status !== 'ok') {
            throw new \RuntimeException('Placement could not be confirmed');
        }
    }
}
