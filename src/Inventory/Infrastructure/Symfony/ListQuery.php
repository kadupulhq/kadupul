<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Infrastructure\Symfony;

/** The string and paging checks the device and site list query strings share. */
final class ListQuery
{
    /**
     * @param array<int|string, mixed> $query
     * @param list<string> $keys
     * @return array<string, string> the listed parameters that are present
     * @throws \InvalidArgumentException With $error when one of them is not a string.
     */
    public static function strings(array $query, array $keys, string $error): array
    {
        $strings = [];
        foreach ($keys as $key) {
            if (isset($query[$key])) {
                if (!is_string($query[$key])) {
                    throw new \InvalidArgumentException($error);
                }
                $strings[$key] = $query[$key];
            }
        }
        return $strings;
    }

    /**
     * @param array<string, string> $strings
     * @return array{int, int} page and page size; the criteria check their ranges
     * @throws \InvalidArgumentException With $error when either is not a short run of digits.
     */
    public static function paging(array $strings, string $error): array
    {
        $page = $strings['page'] ?? '1';
        $size = $strings['size'] ?? '25';
        if (!ctype_digit($page) || !ctype_digit($size) || strlen($page) > 6 || strlen($size) > 3) {
            throw new \InvalidArgumentException($error);
        }
        return [(int) $page, (int) $size];
    }
}
