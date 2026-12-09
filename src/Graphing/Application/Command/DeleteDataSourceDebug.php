<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Application\Command;

use Kadupul\Graphing\Application\Port\DataSourceDebugStore;
use Kadupul\IdentityAccess\Contract\Actor;

/** Deletes the checks of a selection, or purges every check the account may manage when the selection is null. */
final readonly class DeleteDataSourceDebug
{
    public function __construct(private DataSourceDebugStore $store) {}

    /** @param non-empty-list<int>|null $selection */
    public function __invoke(Actor $actor, ?array $selection): int
    {
        return $selection === null ? $this->store->purge($actor->id) : $this->store->delete($actor->id, $selection);
    }
}
