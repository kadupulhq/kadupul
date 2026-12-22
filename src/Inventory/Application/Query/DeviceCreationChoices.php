<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Application\Query;

/**
 * The reference data and defaults offered on the device creation form.
 */
final readonly class DeviceCreationChoices
{
    /**
     * Reference choices map positive IDs to display names. Defaults contain no credentials.
     *
     * @param array<string, bool|int|string> $defaults
     * @param array<int, string> $templates
     * @param array<int, string> $sites
     * @param array<int, string> $pollers
     */
    public function __construct(public array $defaults, public array $templates, public array $sites, public array $pollers) {}
}
