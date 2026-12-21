<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Infrastructure\Legacy;

use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Inventory\Application\Command\SiteNotFound;
use Kadupul\Inventory\Application\Port\SiteLifecycle;
use Kadupul\Inventory\Application\Query\InventoryAccessDenied;
use Kadupul\Inventory\Domain\NewSite;
use Kadupul\Inventory\Domain\Site;
use Kadupul\Inventory\Domain\SiteSelection;
use Kadupul\Inventory\Domain\SiteEditConflict;
use Kadupul\Platform\Contract\DatabaseConnection;

/**
 * Looks up sites and deletes or duplicates them in batches, with an audit record.
 */
final readonly class LegacySiteLifecycle implements SiteLifecycle
{
    /**
     * Binds the adapter to the database, console access and the site write audit.
     */
    public function __construct(private DatabaseConnection $database, private ConsoleAccess $access, private SiteWriteAudit $audit) {}

    /**
     * Returns the selected sites in id order.
     *
     * @param array<int|string, mixed> $ids
     * @return list<Site>
     * @throws SiteNotFound When a selected site does not exist.
     * @throws \InvalidArgumentException When the ids are not 1 to 100 valid, unique ids.
     */
    public function find(array $ids): array
    {
        return $this->load(SiteSelection::validateIds($ids), false);
    }

    /**
     * Reads sites by id in id order, locking them when $lock is set.
     *
     * @param list<int> $ids
     * @return list<Site>
     * @throws SiteNotFound When a site does not exist.
     */
    private function load(array $ids, bool $lock): array
    {
        $query = $this->database->get()->prepare('SELECT ' . SiteRecord::COLUMNS . ' FROM sites WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY id' . ($lock ? ' FOR UPDATE' : ''));
        $query->execute($ids);
        $rows = $query->fetchAll(\PDO::FETCH_ASSOC);
        if (count($rows) !== count($ids)) {
            throw new SiteNotFound();
        }
        $sites = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new SiteNotFound();
            }
            $sites[] = SiteRecord::hydrate($row);
        }
        return $sites;
    }

    /**
     * Deletes every site in the selection.
     * Active devices at those sites are left without a site.
     *
     * @throws InventoryAccessDenied When nobody is signed in, the user is not $userId, or the user may not manage devices.
     * @throws SiteNotFound When a selected site does not exist.
     * @throws SiteEditConflict When a site changed since the confirmation page was shown.
     */
    public function delete(int $userId, SiteSelection $selection): void
    {
        $this->change($userId, $selection, null);
    }

    /**
     * Creates a copy of every site in the selection and returns the new ids.
     * Every copy is validated before any is inserted.
     *
     * @param string $pattern Name for each copy, where "<site>" stands for the original name.
     * @return list<int>
     * @throws InventoryAccessDenied When nobody is signed in, the user is not $userId, or the user may not manage devices.
     * @throws SiteNotFound When a selected site does not exist.
     * @throws SiteEditConflict When a site changed since the confirmation page was shown.
     * @throws \InvalidArgumentException When a copy would be invalid.
     */
    public function duplicate(int $userId, SiteSelection $selection, string $pattern): array
    {
        return $this->change($userId, $selection, $pattern);
    }

    /**
     * Deletes the selected sites, or duplicates them when $pattern is given, in one transaction with an audit record.
     * The actor is rechecked inside the transaction, and each site's revision must match the one the user saw.
     *
     * @return list<int> Ids of the new sites; empty for a delete.
     */
    private function change(int $userId, SiteSelection $selection, ?string $pattern): array
    {
        $db = $this->database->get();
        $ids = array_keys($selection->revisions);
        $decision = AuditEvent::DENIED;
        $outcome = AuditEvent::DENIED;
        try {
            $db->beginTransaction();
            $actor = $this->access->consoleActor();
            if ($actor === null || $actor->id !== $userId || !$this->access->canManageDevices($actor)) {
                throw new InventoryAccessDenied($actor === null);
            }
            $decision = AuditEvent::ALLOWED;
            $outcome = AuditEvent::FAILED;
            $sites = $this->load($ids, true);
            foreach ($sites as $site) {
                if (!hash_equals($site->revision(), $selection->revisions[$site->id])) {
                    throw new SiteEditConflict('This site changed. Reload it before saving.');
                }
            }
            $created = [];
            $markers = ['time_last_change_site', 'time_last_change_site_device'];
            if ($pattern !== null) {
                // Validate every copy before inserting any of them.
                $copies = array_map(static fn(Site $site): NewSite => $site->duplicate($pattern), $sites);
                $insert = $db->prepare('INSERT INTO sites (' . implode(', ', array_keys(NewSite::DEFAULTS)) . ') VALUES (' . implode(', ', array_fill(0, count(NewSite::DEFAULTS), '?')) . ')');
                foreach ($copies as $copy) {
                    $insert->execute(array_values($copy->fields));
                    $id = (int) $db->lastInsertId();
                    if ($id < 1) {
                        throw new \RuntimeException('Site duplication could not be confirmed.');
                    }
                    $created[] = $id;
                }
            } else {
                $deleteTreeSettings = $db->prepare('DELETE FROM settings_tree WHERE graph_tree_item_id IN (SELECT id FROM graph_tree_items WHERE site_id = ?)');
                $deleteTreeItems = $db->prepare('DELETE FROM graph_tree_items WHERE site_id = ?');
                $clearReportSites = $db->prepare('UPDATE reports_items SET site_id = 0 WHERE site_id = ?');
                foreach ($ids as $siteId) {
                    $deleteTreeSettings->execute([$siteId]);
                    $deleteTreeItems->execute([$siteId]);
                    $clearReportSites->execute([$siteId]);
                }
                $placeholders = implode(',', array_fill(0, count($ids), '?'));
                // Preserve legacy semantics: only active devices are unassigned.
                $db->prepare("UPDATE host SET site_id = 0 WHERE deleted = '' AND site_id IN ($placeholders)")->execute($ids);
                $db->prepare("DELETE FROM sites WHERE id IN ($placeholders)")->execute($ids);
                $markers = ['time_last_change_site', 'time_last_change_branch', 'time_last_change_site_device'];
            }
            $mark = $db->prepare('INSERT INTO settings (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = ?');
            $now = (string) time();
            foreach ($markers as $name) {
                $mark->execute([$name, $now, $now]);
            }
            if (!$db->commit()) {
                throw new \RuntimeException('Site operation commit could not be confirmed.');
            }
            $outcome = AuditEvent::SUCCEEDED;
            return $created;
        } catch (\Throwable $error) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $error;
        } finally {
            // Duplication is recorded against each source site, deletion against each removed site.
            $this->audit->record($userId, $pattern === null ? 'inventory.site.delete' : 'inventory.site.duplicate', $ids, $decision, $outcome);
        }
    }
}
