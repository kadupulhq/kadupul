<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

namespace Kadupul\Navigation\Contract\Management;

/** A validated management list request: filter text, page size, page number and sort order. Anything outside the allowed parameters is refused. */
final readonly class CatalogFilters
{
    /** Holds already validated values; use fromQuery(). */
    private function __construct(public string $filter, public int $rows, public int $page, public string $sortColumn, public string $sortDirection) {}

    /** @param array<string, mixed> $query */
    public static function fromQuery(CatalogScreen $screen, array $query): self
    {
        if (array_diff(array_keys($query), ['filter', 'rows', 'page', 'sort_column', 'sort_direction']) !== []) {
            throw new \InvalidArgumentException('Invalid list filters.');
        }
        foreach ($query as $value) {
            if (!is_string($value)) {
                throw new \InvalidArgumentException('Invalid list filters.');
            }
        }
        $filter = $query['filter'] ?? '';
        $rows = $query['rows'] ?? '25';
        $page = $query['page'] ?? '1';
        $column = $query['sort_column'] ?? $screen->defaultSort();
        $direction = $query['sort_direction'] ?? 'ASC';
        if (!mb_check_encoding($filter, 'UTF-8') || mb_strlen($filter) > 255 || preg_match('/[\x00-\x1f\x7f]/', $filter) === 1
            || !in_array($rows, ['10', '25', '50', '100'], true)
            || preg_match('/\A[1-9][0-9]{0,4}\z/D', $page) !== 1
            || !array_key_exists($column, $screen->columns()) || !in_array($direction, ['ASC', 'DESC'], true)) {
            throw new \InvalidArgumentException('Invalid list filters.');
        }
        return new self($filter, (int) $rows, (int) $page, $column, $direction);
    }

    /** The number of records to fetch: one more than a page, so the caller can tell whether a next page exists. */
    public function fetchLimit(): int
    {
        return $this->rows + 1;
    }

    /** The number of records to skip before this page. */
    public function offset(): int
    {
        return ($this->page - 1) * $this->rows;
    }

    /** @return array<string, string> */
    public function query(): array
    {
        return ['filter' => $this->filter, 'rows' => (string) $this->rows, 'page' => (string) $this->page, 'sort_column' => $this->sortColumn, 'sort_direction' => $this->sortDirection];
    }
}
