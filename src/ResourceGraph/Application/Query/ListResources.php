<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Application\Query;

use Kadupul\IdentityAccess\Contract\GraphAccess;
use Kadupul\ResourceGraph\Application\Port\GraphReader;
use Kadupul\ResourceGraph\Domain\PageCursor;
use Kadupul\ResourceGraph\Domain\ReadSelection;
use Kadupul\ResourceGraph\Domain\ResourceFilter;
use Kadupul\ResourceGraph\Domain\ResourcePage;

/** The resources the caller may see, by id. */
final readonly class ListResources
{
    public function __construct(private GraphAccess $access, private GraphReader $graph) {}

    public function __invoke(ResourceFilter $filter, PageCursor $page, ReadSelection $selection): ResourcePage
    {
        $access = $this->access->forCurrentCaller() ?? throw new GraphReadDenied();

        return $this->graph->listResources($access, $filter, $page, $selection);
    }
}
