<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Application\Query;

use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Inventory\Application\Port\DeviceSites;

/**
 * Query that lists the sites that have a device visible to the user.
 */
final readonly class ListDeviceSites
{
    /**
     * Binds the query to console access and the device sites port.
     */
    public function __construct(private ConsoleAccess $access, private DeviceSites $sites) {}

    /**
     * Returns the sites.
     *
     * @return list<\Kadupul\Inventory\Application\ReadModel\DeviceSite>
     * @throws InventoryAccessDenied When nobody is signed in or the user may not manage devices.
     */
    public function __invoke(): array
    {
        $actor = $this->access->consoleActor();
        if ($actor === null || !$this->access->canManageDevices($actor)) {
            throw new InventoryAccessDenied($actor === null);
        }
        return $this->sites->visibleTo($actor->id);
    }
}
