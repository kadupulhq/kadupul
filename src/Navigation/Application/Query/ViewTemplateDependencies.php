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
        $open = DetailsPage::open($view->columns(), $query, $id, $view->maximumId(), 'Invalid template dependency identity.', $this->pageSize);

        return $open->model($view, $this->details->read($view, $open->filters, $open->parent));
    }
}
