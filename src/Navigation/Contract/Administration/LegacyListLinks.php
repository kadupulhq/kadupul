<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Contract\Administration;

/**
 * What a compatibility shim carries from an old administration page link to the
 * Symfony list and editor routes, for the pages that forward their links.
 */
final class LegacyListLinks
{
    /**
     * The query of the Symfony list for an old list link. Only the parameters the Symfony list
     * offers are carried over, and only those the old link names: a filter it leaves out stays
     * absent, so the remembered value or the configured default still decides it. The old page's
     * clear flag becomes the list's own; its header flag is dropped.
     *
     * @param array<mixed> $query the old link's query
     * @param list<string> $keys the old parameters that are filters of the list
     * @param array<string, string> $aliases the old sort column names, by the column they sort now
     * @return array<string, mixed>
     * @throws \InvalidArgumentException when a filter is not one the list accepts
     */
    public static function listQuery(ListScreen $screen, array $query, array $keys, array $aliases = []): array
    {
        if (in_array($query['clear'] ?? null, ['true', '1'], true)) {
            return ['clear' => '1'];
        }
        $filters = [];
        foreach ($keys as $key) {
            if (array_key_exists($key, $query)) {
                $filters[$key] = $query[$key];
            }
        }
        if (is_string($filters['sort_column'] ?? null)) {
            $filters['sort_column'] = $aliases[$filters['sort_column']] ?? $filters['sort_column'];
        }
        // The old page accepted any sort column; the native list refuses one it does not show.
        $parsed = ListFilters::fromColumns($screen->columns(), $filters, $screen->defaultSortColumn(), $screen->defaultSortDirection(), extras: $screen->extraFilters());

        return array_intersect_key($parsed->query(), $filters);
    }

    /**
     * An old link's id: empty or zero is "none", anything else is a decimal id without leading zeros
     * that its column can hold.
     *
     * @throws \InvalidArgumentException
     */
    public static function id(mixed $value, int $max): int
    {
        if ($value === '' || $value === '0') {
            return 0;
        }
        if (!is_string($value) || preg_match('/\A[1-9][0-9]{0,9}\z/D', $value) !== 1 || (int) $value > $max) {
            throw new \InvalidArgumentException('Invalid id.');
        }

        return (int) $value;
    }
}
