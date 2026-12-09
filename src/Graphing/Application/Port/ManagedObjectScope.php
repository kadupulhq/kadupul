<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Application\Port;

use Kadupul\Graphing\Domain\ManagedObjects;

/** Which selected console objects an account may manage under its graph and device policies. */
interface ManagedObjectScope
{
    /**
     * @return list<int> the selected ids that exist and are permitted, sorted
     * @throws \RuntimeException when the account's policy cannot be read
     */
    public function permitted(int $actorId, ManagedObjects $objects): array;
}
