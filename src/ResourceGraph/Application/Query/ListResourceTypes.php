<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Application\Query;

use Kadupul\IdentityAccess\Contract\GraphAccess;
use Kadupul\ResourceGraph\Application\Port\GraphReader;
use Kadupul\ResourceGraph\Domain\ResourceType;

/** The registered resource types, for an account that may read graph resources. */
final readonly class ListResourceTypes
{
    public function __construct(private GraphAccess $access, private GraphReader $graph) {}

    /** @return list<ResourceType> */
    public function __invoke(): array
    {
        if ($this->access->forCurrentCaller() === null) {
            throw new GraphReadDenied();
        }

        return $this->graph->listResourceTypes();
    }
}
