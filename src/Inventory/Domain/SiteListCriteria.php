<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Domain;

/**
 * Validated search, paging and ordering for the site list.
 */
final readonly class SiteListCriteria
{
    public string $search;

    /**
     * Validates and trims the criteria.
     * Page size must be 25, 50 or 100.
     *
     * @param string $sort One of "name", "id", "devices", "city", "state" or "country".
     * @param string $direction Either "asc" or "desc".
     * @param ?int $rowOffset Set only by window().
     * @throws \InvalidArgumentException When any value is outside its allowed set or range.
     */
    public function __construct(string $search = '', public int $page = 1, public int $pageSize = 25, public string $direction = 'asc', public string $sort = 'name', private ?int $rowOffset = null)
    {
        $this->search = trim($search);
        if (strlen($this->search) > 200 || !mb_check_encoding($this->search, 'UTF-8') || str_contains($this->search, "\0")
            || !ListWindow::accepts($page, $pageSize, $rowOffset)
            || !in_array($sort, ['name', 'id', 'devices', 'city', 'state', 'country'], true)
            || !in_array($direction, ['asc', 'desc'], true)) {
            throw new \InvalidArgumentException('Invalid site list filters.');
        }
    }

    /**
     * Criteria for the API, which pages by row offset and takes 1 to 100 rows instead of the web's page sizes.
     *
     * @throws \InvalidArgumentException When any value is outside its allowed range.
     */
    public static function window(int $offset, int $limit, string $search = ''): self
    {
        return new self($search, 1, $limit, rowOffset: $offset);
    }

    /**
     * Returns the zero-based row offset of the first requested row.
     */
    public function offset(): int
    {
        return $this->rowOffset ?? ($this->page - 1) * $this->pageSize;
    }
}
