<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Infrastructure\Symfony\Api;

/** One page of sites. */
final readonly class SiteList
{
    /**
     * @param list<Site> $sites
     * @param ?string $nextPageToken null on the last page
     */
    public function __construct(public array $sites, public ?string $nextPageToken) {}
}
