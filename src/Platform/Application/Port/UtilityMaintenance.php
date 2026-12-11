<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Application\Port;

use Kadupul\Platform\Application\Query\RrdCheckAccessDenied;
use Kadupul\Platform\Domain\Utilities\UtilityOperation;

interface UtilityMaintenance
{
    /**
     * Runs one maintenance operation after rechecking the account and realm.
     * The caller has authorized the actor and checked the form's CSRF token.
     *
     * @throws RrdCheckAccessDenied when the recheck refuses; nothing ran
     * @throws \RuntimeException when the outcome cannot be confirmed
     */
    public function run(int $actorId, UtilityOperation $operation): void;
}
