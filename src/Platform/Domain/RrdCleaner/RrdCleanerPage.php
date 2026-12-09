<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Domain\RrdCleaner;

final readonly class RrdCleanerPage
{
    /** @param list<RrdCleanerFile> $files */
    public function __construct(
        public array $files,
        public int $total,
        public int $totalBytes,
        public ?string $lastScan,
        public RrdCleanerFilters $filters,
    ) {}

    public function hasPrevious(): bool
    {
        return $this->filters->page > 1;
    }

    public function hasNext(): bool
    {
        return $this->filters->page * $this->filters->rows < $this->total;
    }

    /** Mebibytes rounded to two places, the legacy "Total Size [MB]" legend. */
    public function totalMebibytes(): float
    {
        return round($this->totalBytes / 1024 / 1024, 2);
    }
}
