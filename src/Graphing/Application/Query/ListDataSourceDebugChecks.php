<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Application\Query;

use Kadupul\Graphing\Application\Port\DataSourceDebugStore;
use Kadupul\Graphing\Domain\DataSourceDebug\DebugFilters;
use Kadupul\Graphing\Domain\DataSourceDebug\DebugPage;
use Kadupul\IdentityAccess\Contract\Actor;

/** One page of the Troubleshooter list for the account. */
final readonly class ListDataSourceDebugChecks
{
    public function __construct(private DataSourceDebugStore $store) {}

    /**
     * @param array<array-key, mixed> $query the legacy filter parameters
     * @throws \InvalidArgumentException for malformed filters
     */
    public function __invoke(Actor $actor, array $query): DebugPage
    {
        return $this->store->list($actor->id, DebugFilters::fromQuery($query, $this->store->defaultRows()));
    }
}
