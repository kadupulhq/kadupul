<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Application\Port;

use Kadupul\Graphing\Domain\DataSourceDebug\DebugFilters;
use Kadupul\Graphing\Domain\DataSourceDebug\DebugPage;
use Kadupul\Graphing\Domain\DataSourceDebug\DebugReport;
use Kadupul\Graphing\Application\Query\DataSourceDebugAccessDenied;

/**
 * The Data Source Troubleshooter's checks in data_debug. Every read is
 * scoped to the data sources whose device the account may manage, and every
 * write rechecks the account, its realms and that scope inside its own
 * transaction before it changes a row.
 */
interface DataSourceDebugStore
{
    /** The largest selection one bulk action takes, the list's largest page. */
    public const int MAX_SELECTION = 5000;
    /** Realm 15, Settings/Utilities, which data_debug.php required. */
    public const int REALM = 15;

    public function defaultRows(): int;

    public function list(int $actorId, DebugFilters $filters): DebugPage;

    /** null when the data source does not exist or the account may not manage it. */
    public function report(int $actorId, int $dataSourceId): ?DebugReport;

    /**
     * Start a fresh check for each data source, replacing any earlier result.
     *
     * @param non-empty-list<int> $ids
     * @return int the checks started
     * @throws DataSourceDebugAccessDenied when the account or any selected data source is not permitted
     */
    public function start(int $actorId, array $ids): int;

    /**
     * Rechecks the account and the data source, runs $apply on the primary
     * collector inside the audited write, then starts a fresh check, so a
     * refused or remote request never reaches the RRDfile.
     *
     * @param \Closure(int): bool $apply the repair; true when every command succeeded
     * @return bool what $apply returned
     * @throws DataSourceDebugAccessDenied when the account or the data source is not permitted
     */
    public function repair(int $actorId, int $dataSourceId, \Closure $apply): bool;

    /**
     * Start a fresh check for every data source the filters select.
     *
     * @return int the checks started
     */
    public function startFiltered(int $actorId, DebugFilters $filters): int;

    /**
     * @param non-empty-list<int> $ids
     * @return int the checks deleted
     * @throws DataSourceDebugAccessDenied when the account or any selected data source is not permitted
     */
    public function delete(int $actorId, array $ids): int;

    /**
     * Delete every check the account may manage. An account that may manage
     * every device also deletes the checks whose data source is gone or has
     * no device, as the legacy Purge did.
     *
     * @return int the checks deleted
     */
    public function purge(int $actorId): int;
}
