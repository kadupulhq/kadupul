<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Application\Query;

use Kadupul\Navigation\Application\Port\ListPageSize;
use Kadupul\Navigation\Contract\Administration\ListFilters;
use Kadupul\Navigation\Contract\Management\CatalogPage;

/**
 * What every management details screen shares between the request and the rendered model: the parent
 * identity and list filters it validates, and the page model it hands to the template.
 */
final readonly class DetailsPage
{
    private function __construct(public ListFilters $filters, public int $defaultRows, public int $parent) {}

    /**
     * @param array<string, string> $columns the screen's sortable columns
     * @param array<string, mixed> $query
     * @throws \InvalidArgumentException for an identity outside 1..$maximumId or filters the screen does not offer
     */
    public static function open(array $columns, array $query, string $id, int $maximumId, string $invalid, ListPageSize $pageSize): self
    {
        if (preg_match('/\A[1-9][0-9]{0,9}\z/D', $id) !== 1 || (int) $id > $maximumId) {
            throw new \InvalidArgumentException($invalid);
        }
        $defaultRows = $pageSize->defaultRows();

        return new self(ListFilters::fromColumns($columns, $query, defaultRows: $defaultRows), $defaultRows, (int) $id);
    }

    /** @return array<string, mixed> */
    public function model(object $screen, CatalogPage $page): array
    {
        return ['screen' => $screen, 'parentId' => $this->parent, 'parentName' => $page->parentName,
            'filters' => $this->filters->query(), 'defaultRows' => $this->defaultRows, 'records' => array_slice($page->records, 0, $this->filters->rows),
            'hasNext' => count($page->records) > $this->filters->rows && $this->filters->page < 99999];
    }
}
