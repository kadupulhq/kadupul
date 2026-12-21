<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Infrastructure\Legacy;

use Kadupul\Inventory\Domain\DeviceAssociations;
use Kadupul\Inventory\Domain\DeviceAssociationChange;
use PDO;

/**
 * Applies one association change to the primary database and, when the device is on a remote collector, to that collector's database, and then confirms the result.
 */
final class DeviceAssociationWriter
{
    /** Publish authoritative primary state before attempting collector commit. */
    public function commit(PDO $primary, ?PDO $remote): void
    {
        if (!$primary->inTransaction() || ($remote !== null && !$remote->inTransaction())) {
            throw new \RuntimeException('Association transaction unavailable');
        }
        if (!$primary->commit()) {
            throw new \RuntimeException('Primary commit failed');
        }
        if ($remote !== null && !$remote->commit()) {
            // Primary state is committed. The worker reports failure and keeps
            // the collector transaction available for rollback/resynchronizing.
            throw new \RuntimeException('Remote commit failed');
        }
    }

    /**
     * Writes the change.
     * Data query changes go through the legacy API; graph template changes are written directly and then trigger automation and plugin hooks.
     *
     * @param ?PDO $remote The collector's connection, or null when the device is on the primary.
     * @throws \RuntimeException When a write or a referenced target check fails.
     */
    public function apply(PDO $primary, ?PDO $remote, DeviceAssociations $device, DeviceAssociationChange $change): void
    {
        if ($change->kind === 'query') {
            if ($change->operation !== 'remove') {
                foreach (array_filter([$primary, $remote]) as $database) {
                    $this->requireQuery($database, $change->targetId);
                }
            }
            match ($change->operation) {
                'add' => api_device_dq_add($device->id, $change->targetId, $change->reindexMethod),
                'change' => api_device_dq_change($device->id, $change->targetId, $change->reindexMethod),
                'remove' => api_device_dq_remove($device->id, $change->targetId),
                default => throw new \InvalidArgumentException('Select a valid association change.'),
            };
            return;
        }
        if ($change->operation === 'remove') {
            foreach (array_filter([$primary, $remote]) as $database) {
                $query = $database->prepare('DELETE FROM host_graph WHERE host_id = ? AND graph_template_id = ?');
                if (!$query->execute([$device->id, $change->targetId])) {
                    throw new \RuntimeException('Graph association removal failed');
                }
            }
        } else {
            foreach (array_filter([$primary, $remote]) as $database) {
                $query = $database->prepare('SELECT COUNT(*) FROM graph_templates WHERE id = ?');
                if (!$query->execute([$change->targetId]) || (int) $query->fetchColumn() !== 1) {
                    throw new \RuntimeException('Graph template unavailable');
                }
                $query = $database->prepare('REPLACE INTO host_graph (host_id, graph_template_id) VALUES (?, ?)');
                if (!$query->execute([$device->id, $change->targetId])) {
                    throw new \RuntimeException('Graph association failed');
                }
            }
            automation_hook_graph_template($device->id, $change->targetId);
            api_plugin_hook_function('add_graph_template_to_host', ['host_id' => $device->id, 'graph_template_id' => $change->targetId]);
        }
    }
    /**
     * Re-reads the device and its associations on each database and checks that the change took effect and the device identity is unchanged.
     *
     * @param ?PDO $remote The collector's connection, or null when the device is on the primary.
     * @throws \RuntimeException When the change or the device identity cannot be confirmed.
     */
    public function verify(PDO $primary, ?PDO $remote, DeviceAssociations $device, DeviceAssociationChange $change): void
    {
        foreach (array_filter([$primary, $remote]) as $database) {
            $query = $database->prepare("SELECT site_id, poller_id, host_template_id FROM host WHERE id = ? AND deleted = ''");
            if (!$query->execute([$device->id])) {
                throw new \RuntimeException('Device identity could not be confirmed');
            }
            $row = $query->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row) || !is_scalar($row['site_id'] ?? null) || !is_scalar($row['poller_id'] ?? null) || !is_scalar($row['host_template_id'] ?? null)
                || (int) $row['site_id'] !== $device->siteId || (int) $row['poller_id'] !== $device->pollerId || (int) $row['host_template_id'] !== $device->templateId) {
                throw new \RuntimeException('Device identity changed');
            }
            if ($change->kind === 'query') {
                if ($change->operation !== 'remove') {
                    $this->requireQuery($database, $change->targetId);
                }
                $query = $database->prepare('SELECT reindex_method FROM host_snmp_query WHERE host_id = ? AND snmp_query_id = ?');
                if (!$query->execute([$device->id, $change->targetId])) {
                    throw new \RuntimeException('Data-query association could not be confirmed');
                }
                $method = $query->fetchColumn();
                if ($change->operation === 'remove' ? $method !== false : ($method === false || (int) $method !== $change->reindexMethod)) {
                    throw new \RuntimeException('Data-query association could not be confirmed');
                }
                if ($change->operation === 'remove') {
                    foreach (['host_snmp_cache' => 'snmp_query_id', 'poller_reindex' => 'data_query_id'] as $table => $column) {
                        $query = $database->prepare("SELECT COUNT(*) FROM $table WHERE host_id = ? AND $column = ?");
                        if (!$query->execute([$device->id, $change->targetId]) || ($count = $query->fetchColumn()) === false || (int) $count !== 0) {
                            throw new \RuntimeException('Data-query cache cleanup could not be confirmed');
                        }
                    }
                }
                continue;
            }
            // Addition requires both catalog and mapping in one observation.
            // Removal must also reject orphan mappings without a catalog row.
            $sql = $change->operation === 'add'
                ? 'SELECT COUNT(*) FROM host_graph hg JOIN graph_templates gt ON gt.id = hg.graph_template_id WHERE hg.host_id = ? AND hg.graph_template_id = ?'
                : 'SELECT COUNT(*) FROM host_graph WHERE host_id = ? AND graph_template_id = ?';
            $query = $database->prepare($sql);
            if (!$query->execute([$device->id, $change->targetId]) || (int) $query->fetchColumn() !== ($change->operation === 'add' ? 1 : 0)) {
                throw new \RuntimeException('Association could not be confirmed');
            }
        }
    }
    /**
     * Checks that the data query exists.
     *
     * @throws \RuntimeException When it does not.
     */
    private function requireQuery(PDO $database, int $targetId): void
    {
        $query = $database->prepare('SELECT COUNT(*) FROM snmp_query WHERE id = ?');
        if (!$query->execute([$targetId]) || (int) $query->fetchColumn() !== 1) {
            throw new \RuntimeException('Data query unavailable');
        }
    }
}
