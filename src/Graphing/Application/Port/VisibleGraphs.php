<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Application\Port;

use Kadupul\Graphing\Application\ReadModel\GraphPage;
use Kadupul\Graphing\Application\ReadModel\GraphSummary;

/** The graphs an account may view: the ones the web interface shows it, disabled devices included. */
interface VisibleGraphs
{
    /** @param ?int $deviceId only graphs of this device */
    public function page(int $actorId, string $search, ?int $deviceId, int $offset, int $limit): GraphPage;

    /** Null when the graph does not exist or the account may not view it. */
    public function find(int $actorId, int $graphId): ?GraphSummary;
}
