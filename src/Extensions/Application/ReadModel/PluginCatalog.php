<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Extensions\Application\ReadModel;

use Kadupul\Extensions\Domain\Management\PluginRecord;

/** Every listed plugin and the filters the session now holds. */
final readonly class PluginCatalog
{
    /**
     * @param list<PluginRecord> $records
     * @param list<string> $integrated plugins built into Kadupul ($plugins_integrated)
     * @param array<string, string> $filters the stored list filters, keyed as PluginListFilters::KEYS
     */
    public function __construct(
        public array $records,
        public bool $collector,
        public array $integrated,
        public int $defaultRows,
        public array $filters,
    ) {}
}
