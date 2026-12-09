<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Contract;

use Kadupul\Navigation\Contract\GraphPresentationView;
use Kadupul\Navigation\Contract\Administration\ListFilters;
use Kadupul\Navigation\Contract\Management\CatalogPage;

interface GraphPresentation
{
    public function read(GraphPresentationView $view, ListFilters $filters, int $parentId): CatalogPage;
}
