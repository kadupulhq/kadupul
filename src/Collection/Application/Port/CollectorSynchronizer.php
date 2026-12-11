<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Collection\Application\Port;

/**
 * The Full Sync action: replicate_out() to each selected remote collector,
 * stamping last_sync for each one that succeeded, as pollers.php did.
 */
interface CollectorSynchronizer
{
    /**
     * @param non-empty-list<int> $ids
     * @return array{synchronized: list<int>, failed: list<int>, skipped: list<int>}
     *     skipped holds the primary collector and collectors whose database host is localhost
     * @throws \RuntimeException when the outcome is unknown, for example when the worker could not start
     */
    public function synchronize(int $actorId, array $ids): array;
}
