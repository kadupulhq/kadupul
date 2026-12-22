<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Telemetry\Application;

use Kadupul\Telemetry\Contract\CounterWidth;

/**
 * Thresholds and per-metric counter widths that govern how counter readings are normalized.
 */
final readonly class CounterNormalizationPolicy
{
    /** @var array<string, CounterWidth> */
    private array $widthsByMetric;

    /**
     * @param int $maxGapSeconds longest spacing that still counts as consecutive readings
     * @param int $staleAfterSeconds age of the newest reading beyond which results are stale
     * @param array<string, mixed> $widthsByMetric counter width per metric id, for sources that do not report it per sample
     */
    public function __construct(
        public int $maxGapSeconds,
        public int $staleAfterSeconds,
        array $widthsByMetric = [],
    ) {
        if ($maxGapSeconds < 1 || $staleAfterSeconds < 1) {
            throw new \InvalidArgumentException('The maximum gap and the staleness threshold must be at least one second.');
        }
        $validated = [];
        foreach ($widthsByMetric as $metric => $width) {
            if (!$width instanceof CounterWidth) {
                throw new \InvalidArgumentException('Metric widths must be CounterWidth values.');
            }
            $validated[$metric] = $width;
        }
        $this->widthsByMetric = $validated;
    }

    /**
     * Returns the configured counter width for the metric, or null when none is configured.
     */
    public function widthFor(string $metric): ?CounterWidth
    {
        return $this->widthsByMetric[$metric] ?? null;
    }
}
