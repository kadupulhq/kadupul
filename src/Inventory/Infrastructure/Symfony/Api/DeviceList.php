<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Infrastructure\Symfony\Api;

/** One page of devices. */
final readonly class DeviceList
{
    /**
     * @param list<Device> $devices
     * @param ?string $nextPageToken null on the last page
     */
    public function __construct(public array $devices, public ?string $nextPageToken) {}
}
