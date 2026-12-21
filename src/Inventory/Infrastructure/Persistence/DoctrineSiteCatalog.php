<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Kadupul\Inventory\Application\Port\SiteCatalog;
use Kadupul\Inventory\Application\ReadModel\SitePage;
use Kadupul\Inventory\Application\ReadModel\SiteSummary;
use Kadupul\Inventory\Domain\SiteListCriteria;

/**
 * Reads the site list with a count of the devices visible to the user.
 */
final readonly class DoctrineSiteCatalog implements SiteCatalog
{
    /**
     * Binds the catalog to the main connection and the visibility rules.
     */
    public function __construct(private Connection $database, private DoctrineDeviceVisibility $visibility) {}

    /**
     * Returns one page of sites matching the search, with hasNext set when more rows follow.
     * The search matches the name, city, state and country. Every site is listed; only the device count depends on what the user may see.
     */
    public function listFor(int $userId, SiteListCriteria $criteria): SitePage
    {
        $predicate = $this->visibility->predicate($userId);
        $where = 's.id > 0';
        $parameters = [];
        if ($criteria->search !== '') {
            $pattern = '%' . strtr($criteria->search, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $where .= " AND (s.name LIKE ? ESCAPE '!' OR s.city LIKE ? ESCAPE '!' OR s.state LIKE ? ESCAPE '!' OR s.country LIKE ? ESCAPE '!')";
            $parameters = [$pattern, $pattern, $pattern, $pattern];
        }
        $direction = $criteria->direction === 'desc' ? 'DESC' : 'ASC';
        $order = ['name' => 's.name', 'id' => 's.id', 'devices' => 'devices', 'city' => 's.city', 'state' => 's.state', 'country' => 's.country'][$criteria->sort];
        $rows = $this->database->fetchAllAssociative("SELECT s.id, s.name, s.city, s.state, s.country, COALESCE(d.devices, 0) AS devices
            FROM sites s LEFT JOIN (
                SELECT h.site_id, COUNT(DISTINCT h.id) AS devices
                FROM host h LEFT JOIN graph_local gl ON gl.host_id = h.id
                WHERE h.id > 0 AND h.deleted = '' AND ($predicate)
                GROUP BY h.site_id
            ) d ON d.site_id = s.id
            WHERE $where ORDER BY $order $direction, s.id $direction LIMIT " . $criteria->offset() . ',' . ($criteria->pageSize + 1), $parameters);
        $sites = [];
        foreach (array_slice($rows, 0, $criteria->pageSize) as $row) {
            $sites[] = new SiteSummary(
                is_scalar($row['id'] ?? null) ? (int) $row['id'] : 0,
                is_scalar($row['name'] ?? null) ? (string) $row['name'] : '',
                is_scalar($row['city'] ?? null) ? (string) $row['city'] : '',
                is_scalar($row['state'] ?? null) ? (string) $row['state'] : '',
                is_scalar($row['country'] ?? null) ? (string) $row['country'] : '',
                is_scalar($row['devices'] ?? null) ? (int) $row['devices'] : 0,
            );
        }

        return new SitePage($sites, count($rows) > $criteria->pageSize);
    }
}
