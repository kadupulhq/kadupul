<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Domain\Listing;

/**
 * A utility list's filters: a text filter, paging, a sort and an age bucket,
 * validated from query strings or remembered preferences. Each list supplies
 * its sorts, ages, default sort, digit bound, row cap and error message.
 */
abstract readonly class AgedListFilters
{
    public const array KEYS = ['filter', 'rows', 'page', 'sort_column', 'sort_direction', 'age'];
    /** @var list<string> */
    public const array SORTS = [];
    /** @var list<int> */
    public const array AGES = [];
    protected const string DEFAULT_SORT = '';
    protected const string ERROR = 'Invalid filters.';
    /** Longest digit string any parameter may have; the ranges still apply. */
    protected const int DIGITS = 7;
    public const int MAX_ROWS = PHP_INT_MAX;

    final protected function __construct(
        public string $filter,
        public int $page,
        public int $rows,
        public string $rowsParam,
        public string $sortColumn,
        public string $sortDirection,
        public int $age,
    ) {}

    /** @param array<array-key, mixed> $query */
    public static function fromQuery(array $query, int $defaultRows): static
    {
        if (array_diff(array_keys($query), self::KEYS) !== []) {
            throw new \InvalidArgumentException(static::ERROR);
        }
        foreach ($query as $value) {
            if (!is_string($value)) {
                throw new \InvalidArgumentException(static::ERROR);
            }
        }
        /** @var array<string, string> $query */
        $filter = $query['filter'] ?? '';
        $rowsText = $query['rows'] ?? '-1';
        $rows = $rowsText === '-1' ? $defaultRows : self::integer($rowsText, 1, 5000);
        $page = self::integer($query['page'] ?? '1', 1, 1000000);
        $age = self::integer($query['age'] ?? '0', 0, max([0, ...static::AGES]));
        $sort = $query['sort_column'] ?? static::DEFAULT_SORT;
        $direction = strtoupper($query['sort_direction'] ?? 'ASC');
        if (strlen($filter) > 200 || preg_match('//u', $filter) !== 1 || str_contains($filter, "\0")
            || !in_array($sort, static::SORTS, true) || !in_array($direction, ['ASC', 'DESC'], true)
            || !in_array($age, static::AGES, true) || $rows < 1) {
            throw new \InvalidArgumentException(static::ERROR);
        }
        return new static($filter, $page, min($rows, static::MAX_ROWS), $rowsText, $sort, $direction, $age);
    }

    /** @return array<string, string> */
    public function query(): array
    {
        return [
            'filter' => $this->filter,
            'rows' => $this->rowsParam,
            'page' => (string) $this->page,
            'sort_column' => $this->sortColumn,
            'sort_direction' => $this->sortDirection,
            'age' => (string) $this->age,
        ];
    }

    private static function integer(string $value, int $minimum, int $maximum): int
    {
        if (preg_match('/\A[0-9]{1,' . static::DIGITS . '}\z/D', $value) !== 1) {
            throw new \InvalidArgumentException(static::ERROR);
        }
        $parsed = (int) $value;
        if ($parsed < $minimum || $parsed > $maximum) {
            throw new \InvalidArgumentException(static::ERROR);
        }
        return $parsed;
    }
}
