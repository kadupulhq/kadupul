<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Application\Query;

use Kadupul\Navigation\Contract\ReportPluginDetails;
use Kadupul\Navigation\Contract\ReportPluginView;
use Kadupul\Navigation\Application\Port\ReportPluginDetailsAccess;
use Kadupul\Navigation\Application\Port\ListPageSize;
use Kadupul\Navigation\Contract\Administration\ListFilters;

final readonly class ViewReportPluginDetails
{
    public function __construct(private ReportPluginDetails $details, private ReportPluginDetailsAccess $access, private ListPageSize $pageSize) {}

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public function __invoke(ReportPluginView $view, array $query, string $id): array
    {
        $actor = $this->access->authorize($view);
        if (preg_match('/\A[1-9][0-9]{0,9}\z/D', $id) !== 1 || (int) $id > $view->maximumId()) {
            throw new \InvalidArgumentException('Invalid report/plugin identity.');
        }
        $defaultRows = $this->pageSize->defaultRows();
        $filters = ListFilters::fromColumns($view->columns(), $query, defaultRows: $defaultRows);
        $page = $this->details->read($view, $filters, (int) $id, $actor->id);
        return ['screen' => $view, 'parentId' => (int) $id, 'parentName' => $page->parentName,
            'filters' => $filters->query(), 'defaultRows' => $defaultRows, 'records' => array_slice($page->records, 0, $filters->rows),
            'hasNext' => count($page->records) > $filters->rows && $filters->page < 99999];
    }
}
