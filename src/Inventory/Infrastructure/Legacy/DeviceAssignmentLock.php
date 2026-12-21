<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Infrastructure\Legacy;

use Kadupul\Inventory\Domain\DeviceEditConflict;
use Kadupul\Platform\Contract\DatabaseConnection;
use PDO;
use RuntimeException;

/** Site-before-device locking and visibility checks shared by assignment workers. */
final class DeviceAssignmentLock
{
    /**
     * Locks a device (and its site, first) and returns its assignment row if the actor may see it.
     * The site is locked before the device to match the lock order of site deletion and device saves.
     *
     * @param PDO $connection The transaction connection that holds the locks.
     * @return ?array<string, mixed> The device's id, description, template, collector, site and SNMP version; null when the device does not exist or is not visible.
     * @throws DeviceEditConflict When the device moved to another site while the locks were taken.
     * @throws RuntimeException When the site lock cannot be taken.
     */
    public static function findVisible(PDO $connection, int $actorId, int $deviceId): ?array
    {
        // Match the site-before-host lock order used by site deletion and device saves.
        $site = db_fetch_row_prepared("SELECT site_id FROM host WHERE id = ? AND deleted = ''", [$deviceId]);
        if (!is_array($site) || $site === []) {
            return null;
        }
        $siteId = is_scalar($site['site_id'] ?? null) ? (int) $site['site_id'] : 0;
        if ($siteId > 0) {
            $lock = $connection->prepare('SELECT id FROM sites WHERE id = ? FOR UPDATE');
            if ($lock === false || !$lock->execute([$siteId])) {
                throw new RuntimeException('Site lock unavailable');
            }
            $lock->fetchColumn();
        }
        $row = db_fetch_row_prepared("SELECT id, description, host_template_id, poller_id, site_id, snmp_version FROM host WHERE id = ? AND deleted = '' FOR UPDATE", [$deviceId]);
        $provider = new class ($connection) implements DatabaseConnection {
            /**
             * Wraps an existing connection.
             */
            public function __construct(private PDO $connection) {}
            /**
             * Returns the wrapped connection.
             */
            public function get(): PDO
            {
                return $this->connection;
            }
        };
        $visibility = new LegacyDeviceVisibility($provider);
        $allowed = db_fetch_cell_prepared('SELECT h.id FROM host h LEFT JOIN graph_local gl ON gl.host_id = h.id WHERE h.id = ? AND (' . $visibility->predicate($actorId, true) . ') LIMIT 1 LOCK IN SHARE MODE', [$deviceId]);
        if (!is_array($row) || $row === [] || !is_scalar($allowed) || $allowed === false || $allowed === '' || $allowed === 0 || $allowed === '0') {
            return null;
        }
        $rowSiteId = is_scalar($row['site_id'] ?? null) ? (int) $row['site_id'] : 0;
        if ($rowSiteId !== $siteId) {
            throw new DeviceEditConflict('Device site changed');
        }
        /** @var array<string, mixed> $row */
        return $row;
    }
}
