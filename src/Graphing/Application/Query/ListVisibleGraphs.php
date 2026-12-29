<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Application\Query;

use Kadupul\Graphing\Application\Port\GraphViewAccess;
use Kadupul\Graphing\Application\Port\VisibleGraphs;
use Kadupul\Graphing\Application\ReadModel\GraphPage;

final readonly class ListVisibleGraphs
{
    public function __construct(private GraphViewAccess $access, private VisibleGraphs $graphs) {}

    /**
     * @param ?int $deviceId only graphs of this device
     * @throws GraphViewDenied
     */
    public function __invoke(string $search, ?int $deviceId, int $offset, int $limit): GraphPage
    {
        return $this->graphs->page($this->access->authorize()->id, $search, $deviceId, $offset, $limit);
    }
}
