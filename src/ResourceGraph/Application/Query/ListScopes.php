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
use Kadupul\ResourceGraph\Domain\ScopePage;

/** The scopes the caller may see under one parent. */
final readonly class ListScopes
{
    public function __construct(private GraphAccess $access, private GraphReader $graph) {}

    public function __invoke(string $parentId, PageCursor $page, ReadSelection $selection): ScopePage
    {
        $access = $this->access->forCurrentCaller() ?? throw new GraphReadDenied();

        return $this->graph->listScopes($access, $parentId, $page, $selection);
    }
}
