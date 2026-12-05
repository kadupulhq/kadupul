<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Application\Query;

use Kadupul\Navigation\Contract\TemplateDependencies;
use Kadupul\Navigation\Contract\TemplateDependencyView;
use Kadupul\Navigation\Application\Port\TemplateDependencyAccess;
use Kadupul\Navigation\Application\Port\ListPageSize;
use Kadupul\Navigation\Contract\Administration\ListFilters;

final readonly class ViewTemplateDependencies
{
    public function __construct(private TemplateDependencies $details, private TemplateDependencyAccess $access, private ListPageSize $pageSize) {}

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public function __invoke(TemplateDependencyView $view, array $query, string $id): array
    {
        $this->access->authorize($view);
        if (preg_match('/\A[1-9][0-9]{0,9}\z/D', $id) !== 1 || (int) $id > $view->maximumId()) {
            throw new \InvalidArgumentException('Invalid template dependency identity.');
        }
        $defaultRows = $this->pageSize->defaultRows();
        $filters = ListFilters::fromColumns($view->columns(), $query, defaultRows: $defaultRows);
        $page = $this->details->read($view, $filters, (int) $id);
        return ['screen' => $view, 'parentId' => (int) $id, 'parentName' => $page->parentName,
            'filters' => $filters->query(), 'defaultRows' => $defaultRows, 'records' => array_slice($page->records, 0, $filters->rows),
            'hasNext' => count($page->records) > $filters->rows && $filters->page < 99999];
    }
}
