<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Kadupul\Inventory\Application\Port\DeviceDetailsReader;
use Kadupul\Inventory\Application\ReadModel\DeviceDetails;
use Kadupul\Inventory\Infrastructure\Legacy\LegacyDeviceProjection;

/**
 * Reads one device's details, limited to devices the user may see.
 */
final readonly class DoctrineDeviceDetailsReader implements DeviceDetailsReader
{
    /**
     * Binds the reader to the main connection and the visibility rules.
     */
    public function __construct(private Connection $database, private DoctrineDeviceVisibility $visibility) {}

    /**
     * Returns the device's details, or null when it is missing, deleted or not visible to the user.
     */
    public function findVisible(int $userId, int $id): ?DeviceDetails
    {
        $row = $this->database->fetchAssociative("SELECT DISTINCT h.id, h.description, h.hostname,
            h.disabled, h.status, h.location, h.external_id, h.notes, h.site_id, s.name AS site_name
            FROM host h LEFT JOIN sites s ON s.id = h.site_id
            LEFT JOIN graph_local gl ON gl.host_id = h.id
            WHERE h.id = ? AND h.id > 0 AND h.deleted = '' AND (" . $this->visibility->predicate($userId) . ')', [$id]);

        return $row !== false
            ? new DeviceDetails(
                LegacyDeviceProjection::summary($row),
                is_scalar($row['notes'] ?? null) ? (string) $row['notes'] : '',
                is_scalar($row['site_id'] ?? null) ? (int) $row['site_id'] : 0,
                is_string($row['site_name'] ?? null) ? $row['site_name'] : null,
            )
            : null;
    }
}
