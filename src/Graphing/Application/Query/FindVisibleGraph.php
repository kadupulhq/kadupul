<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Application\Query;

use Kadupul\Graphing\Application\Port\GraphViewAccess;
use Kadupul\Graphing\Application\Port\VisibleGraphs;
use Kadupul\Graphing\Application\ReadModel\GraphSummary;

final readonly class FindVisibleGraph
{
    public function __construct(private GraphViewAccess $access, private VisibleGraphs $graphs) {}

    /**
     * Null when the graph does not exist or the account may not view it.
     *
     * @throws GraphViewDenied
     */
    public function __invoke(int $graphId): ?GraphSummary
    {
        return $this->graphs->find($this->access->authorize()->id, $graphId);
    }
}
