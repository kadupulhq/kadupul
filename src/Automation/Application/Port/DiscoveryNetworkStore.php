<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Automation\Application\Port;

use Kadupul\Automation\Domain\DiscoveryNetwork;
use Kadupul\Automation\Domain\DiscoveryNetworkChange;

interface DiscoveryNetworkStore
{
    /** A bulk selection travels in the confirmation URL, so it stays well under common URL limits. */
    public const int MAX_SELECTION = 100;

    /**
     * The legacy defaults for a new network, from the global settings.
     *
     * @return array<string, bool|int|string|list<int>>
     */
    public function defaults(): array;

    /**
     * The collectors, sites and SNMP Option Sets a network can use, by ID.
     *
     * @return array{pollers: array<int, string>, sites: array<int, string>, snmp: array<int, string>}
     */
    public function choices(): array;

    public function find(int $id): ?DiscoveryNetwork;

    /**
     * Creates the network when $id is null; otherwise replaces the General
     * settings when the stored row still matches $revision.
     *
     * @throws \Kadupul\Automation\Domain\DiscoveryNetworkRejected when a referenced collector, site or SNMP Option Set no longer exists
     * @throws \InvalidArgumentException when the network is missing or changed since $revision
     */
    public function save(int $actorId, ?int $id, DiscoveryNetworkChange $change, ?string $revision): int;

    /**
     * @param list<int> $ids
     * @return array<int, DiscoveryNetwork> keyed by ID in ID order, only for IDs that exist
     */
    public function findNetworks(array $ids): array;

    /**
     * Delete the networks and their discovered devices, as automation_networks.php
     * did. Address and process rows a running discovery owns are left to it.
     *
     * @param list<int> $ids ascending and distinct
     * @param array<int, string> $revisions the revision shown for each selected network
     */
    public function deleteNetworks(int $actorId, array $ids, array $revisions): void;

    /**
     * @param list<int> $ids ascending and distinct
     * @param array<int, string> $revisions the revision shown for each selected network
     */
    public function setEnabled(int $actorId, array $ids, array $revisions, bool $enabled): void;

    /**
     * Ask each running discovery's master process to stop. A network with no
     * running discovery is left as it is.
     *
     * @param list<int> $ids ascending and distinct
     * @param array<int, string> $revisions the revision shown for each selected network
     */
    public function cancelDiscovery(int $actorId, array $ids, array $revisions): void;
}
