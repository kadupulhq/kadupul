<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Application\Query;

use Kadupul\Graphing\Application\Port\DataSourceDebugStore;
use Kadupul\Graphing\Domain\DataSourceDebug\DebugReport;
use Kadupul\IdentityAccess\Contract\Actor;

/** A data source's check detail, or null when it is missing or not the account's to see. */
final readonly class FindDataSourceDebugReport
{
    public function __construct(private DataSourceDebugStore $store) {}

    public function __invoke(Actor $actor, int $dataSourceId): ?DebugReport
    {
        return $this->store->report($actor->id, $dataSourceId);
    }
}
