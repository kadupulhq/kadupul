<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

namespace Kadupul\Graphing\Domain;

use function is_numeric;
use function min;

final class GraphZoom
{
    /**
     * @param list<array{id: int|string}> $archives
     * @param callable(int|string): mixed $fetch
     * @param callable(): void $missing
     * @return array<array-key, mixed>
     */
    public static function resolve(array $archives, int|string|null $requested, callable $fetch, callable $missing): array
    {
        if ($archives !== []) {
            $id = (int) $requested > 0 ? (int) $requested : $archives[0]['id'];
            $row = $fetch($id);
            if (is_array($row) && is_numeric($row['steps'] ?? null) && is_numeric($row['step'] ?? null) && is_numeric($row['rows'] ?? null)) {
                $row['timespan'] = $row['steps'] * $row['step'] * $row['rows'];

                return $row;
            }
        }
        $missing();

        return [];
    }

    /** @return array{int, int} */
    public static function window(int $now, int $interval, int $span, int $maximum, ?int $start, ?int $end): array
    {
        $latest = $now - $interval;
        $end = min($end ?? $latest, $latest);
        if ($start === null) {
            $start = $now - $span;
        } elseif ($end - $start > $maximum) {
            $start = $now - $maximum;
        }

        return [$start === $end ? $start - 1 : $start, $end];
    }
}
