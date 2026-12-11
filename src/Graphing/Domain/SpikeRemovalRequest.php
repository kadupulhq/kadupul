<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Domain;

/**
 * One spike removal request from the graph view, with spikekill.php's
 * parameters. An empty method uses the configured default.
 */
final readonly class SpikeRemovalRequest
{
    public const array METHODS = ['stddev', 'float', 'variance', 'fill'];
    // The legacy page passed the remaining values to the spikekill class
    // unchanged; they are bounded here so the worker handoff stays small.
    private const int MAX_VALUE_BYTES = 64;

    public function __construct(
        public int $localGraphId,
        public string $method,
        public bool $dryrun,
        public string $avgnan,
        public string $outlierStart,
        public string $outlierEnd,
    ) {
        if ($localGraphId < 1 || ($method !== '' && !in_array($method, self::METHODS, true))) {
            throw new \InvalidArgumentException('Invalid spike removal request.');
        }
        foreach ([$avgnan, $outlierStart, $outlierEnd] as $value) {
            if (strlen($value) > self::MAX_VALUE_BYTES || preg_match('//u', $value) !== 1 || str_contains($value, "\0")) {
                throw new \InvalidArgumentException('Invalid spike removal request.');
            }
        }
    }
}
