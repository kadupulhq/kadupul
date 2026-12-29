<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Infrastructure\Symfony\Api;

/** A device in the API's device list. */
final readonly class Device
{
    /**
     * @param string $name the resource name, such as devices/7
     * @param bool $disabled whether polling is turned off; the state is then the last one recorded
     */
    public function __construct(
        public string $name,
        public string $displayName,
        public string $hostname,
        public DeviceState $state,
        public bool $disabled,
        public string $location,
        public string $externalId,
    ) {}
}
