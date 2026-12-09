<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Domain\DataSourceDebug;

/** One page of Troubleshooter rows and the filter choices the page offers. */
final readonly class DebugPage
{
    /**
     * @param list<DebugCheck> $checks
     * @param array<int, string> $sites
     * @param array<int, string> $devices permitted devices, at most DEVICE_CHOICES of them
     * @param array<int, string> $templates
     * @param array<int, string> $profiles
     */
    public function __construct(
        public array $checks,
        public int $total,
        public DebugFilters $filters,
        public array $sites,
        public array $devices,
        public array $templates,
        public array $profiles,
        public ?string $deviceName,
    ) {}

    public function hasPrevious(): bool
    {
        return $this->filters->page > 1;
    }

    public function hasNext(): bool
    {
        return $this->filters->page * $this->filters->rows < $this->total;
    }
}
