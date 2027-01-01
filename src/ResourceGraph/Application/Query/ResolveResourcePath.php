<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Application\Query;

use Kadupul\IdentityAccess\Contract\GraphAccess;
use Kadupul\ResourceGraph\Application\Port\GraphReader;
use Kadupul\ResourceGraph\Domain\ReadSelection;
use Kadupul\ResourceGraph\Domain\ResourceResult;

/** The resource a scoped path names at the selected time. */
final readonly class ResolveResourcePath
{
    public function __construct(private GraphAccess $access, private GraphReader $graph) {}

    public function __invoke(string $path, ReadSelection $selection): ResourceResult
    {
        $access = $this->access->forCurrentCaller() ?? throw new GraphReadDenied();

        return $this->graph->resolvePath($access, $path, $selection);
    }
}
