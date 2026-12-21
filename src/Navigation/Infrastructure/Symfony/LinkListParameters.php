<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Infrastructure\Symfony;

/** Validates the link list query string against the legacy row-size choices. */
final class LinkListParameters
{
    // Complete legacy item_rows choices plus the remembered-default sentinel.
    public const ROW_CHOICES = [-1, 10, 15, 16, 17, 18, 19, 20, 21, 22, 23, 24, 25, 26, 27, 30, 40, 44, 45, 50, 100, 250, 500, 750, 1000, 2000, 3000, 4000, 5000];

    /**
     * Validates the filter, rows, page and sort parameters and fills in defaults.
     * The result adds a limit, the number of rows to fetch; $defaultRows applies when rows is -1.
     *
     * @param array<mixed> $query
     * @param int $defaultRows page size used when rows is -1
     * @return array{filter: string, rows: string, page: string, sort_column: string, sort_direction: string, limit: int}
     * @throws \InvalidArgumentException when any parameter is malformed or not allowed
     */
    public static function parse(array $query, int $defaultRows = 25): array
    {
        $q = $query['filter'] ?? '';
        if (!is_string($q) || mb_strlen($q, 'UTF-8') > 200 || preg_match('//u', $q) !== 1 || str_contains($q, "\0")) {
            throw new \InvalidArgumentException('Invalid link list filters.');
        }
        $rows = $query['rows'] ?? '-1';
        $page = $query['page'] ?? '1';
        if (!is_string($rows) || preg_match('/^(?:-1|[1-9][0-9]{0,6})$/D', $rows) !== 1
            || !is_string($page) || preg_match('/^(?:-1|[1-9][0-9]{0,6})$/D', $page) !== 1) {
            throw new \InvalidArgumentException('Invalid link list filters.');
        }
        if (!in_array((int) $rows, self::ROW_CHOICES, true) || (int) $page < 1) {
            throw new \InvalidArgumentException('Invalid link list filters.');
        }
        $sort = $query['sort_column'] ?? 'sortorder';
        $direction = $query['sort_direction'] ?? 'ASC';
        if (!is_string($sort) || !in_array($sort, ['sortorder', 'contentfile', 'title', 'style', 'enabled'], true) || !is_string($direction) || !in_array(strtoupper($direction), ['ASC', 'DESC'], true)) {
            throw new \InvalidArgumentException('Invalid link list filters.');
        }
        return ['filter' => $q, 'rows' => $rows, 'page' => $page, 'sort_column' => $sort, 'sort_direction' => $sort === 'sortorder' ? 'ASC' : strtoupper($direction), 'limit' => $rows === '-1' ? $defaultRows : (int) $rows];
    }
    /**
     * Validates a list of selected link ids.
     *
     * @return list<int>
     * @throws \InvalidArgumentException when empty, more than 100, malformed, above 16767215 or repeated
     */
    public static function ids(mixed $values): array
    {
        if (!is_array($values) || $values === [] || count($values) > 100) {
            throw new \InvalidArgumentException('Invalid link selection.');
        }
        $ids = [];
        foreach ($values as $value) {
            if (!is_string($value) || preg_match('/^[1-9][0-9]{0,7}$/D', $value) !== 1 || (int) $value > 16767215) {
                throw new \InvalidArgumentException('Invalid link selection.');
            }
            $ids[] = (int) $value;
        }
        if (count(array_unique($ids)) !== count($ids)) {
            throw new \InvalidArgumentException('Invalid link selection.');
        }
        sort($ids, SORT_NUMERIC);
        return $ids;
    }
}
