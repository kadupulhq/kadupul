<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Automation\Application\Port;

use Kadupul\Automation\Domain\DiscoveredDevice;

/** The discovery results in automation_devices. */
interface DiscoveredDeviceStore
{
    /** A bulk selection travels in the confirmation URL, so it stays well under common URL limits. */
    public const int MAX_SELECTION = 100;

    /**
     * @param list<int> $ids
     * @return array<int, DiscoveredDevice> keyed by ID in ID order, only for IDs that exist
     */
    public function findDevices(array $ids): array;

    /**
     * @param list<int> $ids ascending and distinct
     * @param array<int, string> $revisions the revision shown for each selected device
     * @throws \InvalidArgumentException when a device is missing or changed since its revision
     */
    public function deleteDevices(int $actorId, array $ids, array $revisions): void;

    /**
     * The networks that have discovery results, by ID, as the legacy Network filter listed them.
     *
     * @return array<int, string>
     */
    public function networks(): array;

    /** Deletes the results of one network, or all results when $networkId is null. */
    public function purge(int $actorId, ?int $networkId): void;

    /**
     * The results whose host name, IP or SNMP system fields contain $filter, in IP order. OS '-1' includes every system.
     *
     * @return iterable<array{hostname: string, ip: string, sysName: string, sysLocation: string, sysContact: string, sysDescr: string, os: string, sysUptime: int, snmp: bool, up: bool}>
     */
    public function export(string $filter, string $os = '-1'): iterable;
}
