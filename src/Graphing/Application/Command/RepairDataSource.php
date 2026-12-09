<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Application\Command;

use Kadupul\Graphing\Application\Port\DataSourceDebugStore;
use Kadupul\Graphing\Application\Port\DataSourceRepairer;
use Kadupul\Graphing\Application\Query\DataSourceDebugAccessDenied;
use Kadupul\IdentityAccess\Contract\Actor;

/**
 * Applies a check's recommended repairs, then restarts the check so the
 * poller confirms the result, as data_debug.php's run_repair did. The store
 * rechecks the account, the collector and the data source before the repair
 * runs, and audits it.
 */
final readonly class RepairDataSource
{
    public function __construct(private DataSourceDebugStore $store, private DataSourceRepairer $repairer) {}

    /**
     * @return bool true when every repair command succeeded
     * @throws DataSourceDebugAccessDenied
     */
    public function __invoke(Actor $actor, int $dataSourceId): bool
    {
        return $this->store->repair($actor->id, $dataSourceId, $this->repairer->repair(...));
    }
}
