<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Contract\Administration;

/** Narrows a database row to the values a list screen may render. */
final class ListRow
{
    /**
     * @param array<string, mixed> $row
     * @return array<string, float|int|string|null>
     */
    public static function scalars(array $row): array
    {
        $out = [];
        foreach ($row as $key => $value) {
            $out[$key] = is_int($value) || is_float($value) || is_string($value) || $value === null
                ? $value
                : (is_bool($value) ? (int) $value : '');
        }
        return $out;
    }
}
