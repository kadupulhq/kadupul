<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

namespace Kadupul\Navigation\Application\Query;

use Kadupul\Navigation\Contract\AdministrationCatalog;
use Kadupul\Navigation\Contract\AdministrationFilterChoices;
use Kadupul\Navigation\Application\Port\AdministrationListAccess;
use Kadupul\Navigation\Application\Port\ListPageSize;
use Kadupul\Navigation\Contract\Administration\ListFilters;
use Kadupul\Navigation\Contract\Administration\ListScreen;

/** Reads one page of an administration list after checking access. */
final readonly class ViewAdministrationList
{
    /** @param iterable<AdministrationCatalog> $catalogs */
    public function __construct(private iterable $catalogs, private AdministrationListAccess $access, private ListPageSize $pageSize) {}

    /**
     * @param array<string, mixed> $query
     * @return array{filters: ListFilters, defaultRows: int, choices: array<string, array<string, string>>, records: list<array<string, int|float|string|null>>, hasNext: bool}
     */
    public function __invoke(ListScreen $screen, array $query): array
    {
        $this->access->authorize($screen);
        $defaultRows = $this->pageSize->defaultRows();
        // The usage default is only read for a screen that has the filter, so the other lists keep their query count.
        $filters = ListFilters::fromQuery($screen, $query, $defaultRows, $screen->extraFilters() !== [] && $this->pageSize->defaultHasItems());
        foreach ($this->catalogs as $catalog) {
            if ($catalog->supports($screen)) {
                $records = $catalog->read($screen, $filters);
                return ['filters' => $filters, 'defaultRows' => $defaultRows, 'choices' => $catalog instanceof AdministrationFilterChoices ? $catalog->choices($screen, $filters) : [], 'records' => array_slice($records, 0, $filters->rows),
                    'hasNext' => count($records) > $filters->rows && $filters->page < 99999];
            }
        }
        throw new \LogicException('Administration list catalog is unavailable.');
    }
}
