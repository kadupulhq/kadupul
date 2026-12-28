<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Monitoring\Infrastructure\Security;

use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Monitoring\Application\Port\PlanActivationAuthorizer;
use Kadupul\Monitoring\Application\Port\PlanTransitionPermission;
use Kadupul\Monitoring\Domain\CollectionPlan;
use Kadupul\Monitoring\Domain\PlanStatus;

/** The event records the authorization decision, before any plan or pack write. */
final readonly class IdentityPlanActivationAuthorizer implements PlanActivationAuthorizer
{
    public function __construct(
        private ConsoleAccess $access,
        private AuditTrail $audit,
        private ?PlanTransitionPermission $permission = null,
    ) {}

    #[\Override]
    public function isAuthorized(string $actorId, CollectionPlan $plan, PlanStatus $target): bool
    {
        $action = match ($target) {
            PlanStatus::Approved => 'monitoring.plan.approve.authorize',
            PlanStatus::Active => 'monitoring.plan.activate.authorize',
            default => null,
        };

        $trustedId = null;
        try {
            $actor = $this->access->consoleActor();
            if ($actor !== null && $actor->id > 0) {
                $trustedId = $actor->id;
            }
            $allowed = $actor !== null && $trustedId !== null && (string) $trustedId === $actorId
                && $action !== null && $plan->status->canMoveTo($target)
                && $this->permission !== null
                && $this->access->canManageDevices($actor)
                && $this->permission->canViewDevice($actor, $plan->deviceId)
                && $this->permission->mayTransition($actor, $plan, $target);
        } catch (\Throwable) {
            $allowed = false;
        }

        try {
            $this->audit->record(new AuditEvent(
                bin2hex(random_bytes(16)),
                $trustedId,
                $action ?? 'monitoring.plan.invalid.authorize',
                'collection_plan',
                $plan->deviceId . ':' . $plan->planId,
                $allowed ? AuditEvent::ALLOWED : AuditEvent::DENIED,
                $allowed ? AuditEvent::SUCCEEDED : AuditEvent::DENIED,
            ));
        } catch (\Throwable) {
            return false;
        }

        return $allowed;
    }
}
