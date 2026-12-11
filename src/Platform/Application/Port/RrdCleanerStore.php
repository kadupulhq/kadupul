<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Application\Port;

use Kadupul\Platform\Domain\RrdCleaner\RrdCleanerFile;
use Kadupul\Platform\Domain\RrdCleaner\RrdCleanerFilters;
use Kadupul\Platform\Domain\RrdCleaner\RrdCleanerPage;
use Kadupul\Platform\Domain\RrdCleaner\RrdCleanupAction;
use Kadupul\Platform\Domain\RrdCleaner\RrdFileRecord;

/**
 * The RRD Cleaner's scan table (data_source_purge_temp) and the queue that
 * poller_maintenance.php works through (data_source_purge_action). Nothing
 * here touches an RRD file: the poller deletes or archives queued files.
 */
interface RrdCleanerStore
{
    /** The largest selection one confirmation accepts. */
    public const int MAX_SELECTION = RrdCleanerFilters::MAX_ROWS;

    public function defaultRows(): int;

    /** False on Windows with local storage, where automatic cleanup cannot lock files. */
    public function cleanupSupported(): bool;

    public function list(RrdCleanerFilters $filters): RrdCleanerPage;

    /** How many unused files the last scan recorded. */
    public function countUnused(): int;

    /**
     * The selected unused files that still exist, keyed by ID.
     *
     * @param list<int> $ids
     * @return array<int, RrdCleanerFile>
     */
    public function findUnused(array $ids): array;

    /**
     * Queue the selected unused files and drop them from the scan table.
     *
     * @param list<int> $ids
     * @return int how many files were queued
     */
    public function queue(int $actorId, RrdCleanupAction $action, array $ids): int;

    /** Queue every unused file the last scan recorded and drop them from the scan table. */
    public function queueAll(int $actorId, RrdCleanupAction $action): int;

    /**
     * Replace the scan table with the data sources' files and the scanned
     * ones. The pending queue is cleared too, as a rescan always did.
     *
     * @param iterable<RrdFileRecord> $files
     * @return int how many scanned files were recorded
     */
    public function replaceScan(int $actorId, iterable $files): int;
}
