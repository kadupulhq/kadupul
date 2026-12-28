<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Monitoring\Application\Port;

use Kadupul\Monitoring\Domain\CollectionPlan;
use Kadupul\Monitoring\Domain\PlanStatus;

/** Authorizes one actor and transition on the supplied plan revision. */
interface PlanActivationAuthorizer
{
    /** True when the actor may move the plan to the target status. */
    public function isAuthorized(string $actorId, CollectionPlan $plan, PlanStatus $target): bool;
}
