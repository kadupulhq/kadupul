<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Extensions\Application\ReadModel;

/** One page of the plugin list. */
final readonly class PluginListPage
{
    /**
     * @param list<PluginListRow> $rows
     * @param array<string, string> $filters the effective filters, for links and the filter form
     */
    public function __construct(
        public array $rows,
        public int $total,
        public int $page,
        public int $perPage,
        public int $defaultRows,
        public array $filters,
        public bool $collector,
    ) {}

    /** The number of pages, at least one so an empty list reads as page 1 of 1. */
    public function pages(): int
    {
        return max(1, intdiv($this->total + $this->perPage - 1, max(1, $this->perPage)));
    }

    public function hasPrevious(): bool
    {
        return $this->page > 1;
    }

    public function hasNext(): bool
    {
        return $this->page * $this->perPage < $this->total;
    }
}
