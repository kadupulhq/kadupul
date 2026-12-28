<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Monitoring\Application\Port;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\Monitoring\Domain\CollectionPlan;
use Kadupul\Monitoring\Domain\PlanStatus;

/** Both checks must use current policy. Binding approval grants neither. */
interface PlanTransitionPermission
{
    public function canViewDevice(Actor $actor, int $deviceId): bool;

    /** Explicit permission for this plan revision and transition. */
    public function mayTransition(Actor $actor, CollectionPlan $plan, PlanStatus $target): bool;
}
