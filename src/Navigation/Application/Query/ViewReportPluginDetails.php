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
        $open = DetailsPage::open($view->columns(), $query, $id, $view->maximumId(), 'Invalid report/plugin identity.', $this->pageSize);

        return $open->model($view, $this->details->read($view, $open->filters, $open->parent, $actor->id));
    }
}
