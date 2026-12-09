<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Application\Command;

use Kadupul\Graphing\Application\Port\DataSourceDebugStore;
use Kadupul\Graphing\Domain\DataSourceDebug\DebugFilters;
use Kadupul\IdentityAccess\Contract\Actor;

/** Starts, or restarts, Troubleshooter checks for a selection or for every data source a filter selects. */
final readonly class StartDataSourceDebug
{
    public function __construct(private DataSourceDebugStore $store) {}

    /** @param non-empty-list<int>|DebugFilters $selection */
    public function __invoke(Actor $actor, array|DebugFilters $selection): int
    {
        return $selection instanceof DebugFilters
            ? $this->store->startFiltered($actor->id, $selection)
            : $this->store->start($actor->id, $selection);
    }
}
