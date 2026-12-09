<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Automation\Application\Port;

/** Adds discovery results as devices through the legacy automation_add_device(). */
interface DiscoveredDeviceAdder
{
    public const string ADDED = 'added';
    public const string FAILED = 'failed';
    public const string MISSING = 'missing';

    /**
     * The Device Template and Availability Method the Device Rules match for
     * every selected result, or 0 and 0 when they do not all match the same one.
     *
     * @param non-empty-list<int> $ids
     * @return array{host_template: int, availability_method: int}
     */
    public function suggest(array $ids): array;

    /**
     * @param non-empty-list<int> $ids
     * @return array<int, array{outcome: self::ADDED|self::FAILED|self::MISSING, description: string}> one per ID
     * @throws \RuntimeException when the outcome cannot be confirmed
     */
    public function add(int $actorId, array $ids, int $pollerId, int $hostTemplate, int $availabilityMethod): array;
}
