<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Domain\RrdCleaner;

/** The RRD Cleaner list's filters, validated from query strings or remembered preferences. */
final readonly class RrdCleanerFilters
{
    public const array KEYS = ['filter', 'rows', 'page', 'sort_column', 'sort_direction', 'age'];
    public const array SORTS = ['name', 'name_cache', 'local_data_id', 'data_template_id', 'data_template_name', 'last_mod', 'size'];
    // Seconds. Zero lists files modified in the last week; any other value
    // lists files last modified at least that long ago, as rrdcleaner.php did.
    public const array AGES = [0, 604800, 1209600, 1814400, 2628000, 5256000, 10512000, 15768000, 31536000];
    // A page never shows more files than one confirmation accepts, so every
    // listed file can be selected at once. Larger rows values, from older
    // links, saved filters or the default page size, still parse and are
    // shown as this many.
    public const int MAX_ROWS = 100;

    private function __construct(
        public string $filter,
        public int $page,
        public int $rows,
        public string $rowsParam,
        public string $sortColumn,
        public string $sortDirection,
        public int $age,
    ) {}

    /** @param array<array-key, mixed> $query */
    public static function fromQuery(array $query, int $defaultRows): self
    {
        if (array_diff(array_keys($query), self::KEYS) !== []) {
            throw new \InvalidArgumentException('Invalid RRD Cleaner filters.');
        }
        foreach ($query as $value) {
            if (!is_string($value)) {
                throw new \InvalidArgumentException('Invalid RRD Cleaner filters.');
            }
        }
        $filter = $query['filter'] ?? '';
        $rowsText = $query['rows'] ?? '-1';
        $rows = $rowsText === '-1' ? $defaultRows : self::integer($rowsText, 1, 5000);
        $page = self::integer($query['page'] ?? '1', 1, 1000000);
        $age = self::integer($query['age'] ?? '0', 0, 31536000);
        $sort = $query['sort_column'] ?? 'name';
        $direction = strtoupper($query['sort_direction'] ?? 'ASC');
        if (strlen($filter) > 200 || preg_match('//u', $filter) !== 1 || str_contains($filter, "\0")
            || !in_array($sort, self::SORTS, true) || !in_array($direction, ['ASC', 'DESC'], true)
            || !in_array($age, self::AGES, true) || $rows < 1) {
            throw new \InvalidArgumentException('Invalid RRD Cleaner filters.');
        }
        return new self($filter, $page, min($rows, self::MAX_ROWS), $rowsText, $sort, $direction, $age);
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
        if (preg_match('/\A[0-9]{1,8}\z/D', $value) !== 1) {
            throw new \InvalidArgumentException('Invalid RRD Cleaner filters.');
        }
        $parsed = (int) $value;
        if ($parsed < $minimum || $parsed > $maximum) {
            throw new \InvalidArgumentException('Invalid RRD Cleaner filters.');
        }
        return $parsed;
    }
}
