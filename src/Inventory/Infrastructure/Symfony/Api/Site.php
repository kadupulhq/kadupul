<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Infrastructure\Symfony\Api;

/** A site. */
final readonly class Site
{
    /**
     * @param string $name the resource name, such as sites/3
     * @param int $visibleDeviceCount how many of its devices the account may see
     */
    public function __construct(
        public string $name,
        public string $displayName,
        public string $city,
        public string $region,
        public string $country,
        public int $visibleDeviceCount,
    ) {}
}
