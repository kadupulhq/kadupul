<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Infrastructure\Symfony\Api;

/** One device, with the site it belongs to. */
final readonly class DeviceDetail
{
    /**
     * @param string $name the resource name, such as devices/7
     * @param bool $disabled whether polling is turned off; the state is then the last one recorded
     * @param ?string $site the resource name of its site, such as sites/3
     */
    public function __construct(
        public string $name,
        public string $displayName,
        public string $hostname,
        public DeviceState $state,
        public bool $disabled,
        public string $location,
        public string $externalId,
        public ?string $site,
        public ?string $siteDisplayName,
    ) {}
}
