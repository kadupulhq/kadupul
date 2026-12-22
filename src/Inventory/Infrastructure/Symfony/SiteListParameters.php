<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Infrastructure\Symfony;

use Kadupul\Inventory\Domain\SiteListCriteria;

/**
 * Converts the site list's query string to validated criteria and back.
 */
final class SiteListParameters
{
    /**
     * Builds the list criteria from query parameters, applying defaults for absent ones.
     *
     * @param array<int|string, mixed> $query Query parameters; every filter value must be a string.
     * @throws \InvalidArgumentException When a value is malformed or out of range.
     */
    public static function parse(array $query): SiteListCriteria
    {
        $strings = ListQuery::strings($query, ['q', 'page', 'size', 'direction', 'sort'], 'Invalid site list filters.');
        [$page, $size] = ListQuery::paging($strings, 'Invalid site list filters.');
        return new SiteListCriteria($strings['q'] ?? '', $page, $size, $strings['direction'] ?? 'asc', $strings['sort'] ?? 'name');
    }

    /**
     * Reads the list filters carried in a form request's "list" parameter and returns them in normalized form.
     *
     * @param array<int|string, mixed> $query
     * @return array<string, int|string>
     * @throws \InvalidArgumentException When "list" is not an array or its filters are invalid.
     */
    public static function context(array $query): array
    {
        $list = $query['list'] ?? [];
        if (!is_array($list)) {
            throw new \InvalidArgumentException('Invalid site list filters.');
        }
        return self::encode(self::parse($list));
    }

    /**
     * Returns the criteria as query parameters, leaving out the sort when it is the default.
     *
     * @return array<string, int|string>
     */
    public static function encode(SiteListCriteria $criteria): array
    {
        return ['q' => $criteria->search, 'page' => $criteria->page, 'size' => $criteria->pageSize, 'direction' => $criteria->direction] + ($criteria->sort === 'name' ? [] : ['sort' => $criteria->sort]);
    }
}
