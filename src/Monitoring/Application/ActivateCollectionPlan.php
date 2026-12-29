<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Monitoring\Application;

use Kadupul\Monitoring\Application\Port\CollectionPlanStore;
use Kadupul\Monitoring\Application\Port\PackRepository;
use Kadupul\Monitoring\Application\Port\PlanActivationAuthorizer;
use Kadupul\Monitoring\Domain\ActivationPolicy;
use Kadupul\Monitoring\Domain\CollectionPlan;
use Kadupul\Monitoring\Domain\PackState;
use Kadupul\Monitoring\Domain\PlanActivationDenied;
use Kadupul\Monitoring\Domain\PlanStatus;
use Kadupul\Monitoring\Domain\PlanTransitionRejected;

/**
 * The only way a plan becomes approved or active: proposed to approved, then
 * approved to active, each by an authorized actor and only when the policy
 * permits activation. Check the prerequisites before loading a stored plan,
 * then authorize the actor for that plan before any state change.
 */
final class ActivateCollectionPlan
{
    /** Wires the plan store, pack repository and activation policy; without an authorizer every step is denied. */
    public function __construct(
        private readonly CollectionPlanStore $plans,
        private readonly PackRepository $packs,
        private readonly ActivationPolicy $policy,
        private readonly ?PlanActivationAuthorizer $authorizer = null,
    ) {}

    /**
     * Stores a proposed plan as approved.
     *
     * @throws PlanActivationDenied when the policy or the authorizer refuses the actor
     * @throws PlanTransitionRejected when the plan is not proposed or its id is already stored
     */
    public function approve(CollectionPlan $proposed, string $actorId): CollectionPlan
    {
        $approved = $this->authorize($proposed, $actorId, PlanStatus::Approved)
            ->withStatus(PlanStatus::Approved);
        // A proposal must never replace a stored revision, even on another device.
        if ($this->plans->find($approved->planId) !== null) {
            throw new PlanTransitionRejected('This plan id is already stored.');
        }
        $this->plans->save($approved);

        return $approved;
    }

    /**
     * Makes a stored, approved plan active and supersedes the device's other active plan for the same pack.
     * The pack moves from installed to active on its first activated plan.
     *
     * @throws PlanActivationDenied when the policy or the authorizer refuses the actor
     * @throws PlanTransitionRejected when the plan is not stored or is not approved
     */
    public function activate(string $planId, string $actorId): CollectionPlan
    {
        $plan = $this->authorize($planId, $actorId, PlanStatus::Active);
        $active = $plan->withStatus(PlanStatus::Active);
        foreach ($this->plans->forDevice($plan->deviceId) as $other) {
            if ($other->deviceId === $plan->deviceId && $other->planId !== $plan->planId && $other->packName === $plan->packName && $other->status === PlanStatus::Active) {
                $this->plans->save($other->withStatus(PlanStatus::Superseded));
            }
        }
        $this->plans->save($active);
        $pack = $this->packs->find($plan->packName);
        if ($pack !== null && $pack->state === PackState::Installed) {
            $this->packs->save($pack->withState(PackState::Active));
        }

        return $active;
    }

    /**
     * Approval takes a proposal. Activation must use the stored plan for both
     * the authorization decision and the transition.
     *
     * @throws PlanActivationDenied when the policy or actor check fails
     * @throws PlanTransitionRejected when the requested plan is missing
     */
    private function authorize(CollectionPlan|string $plan, string $actorId, PlanStatus $target): CollectionPlan
    {
        $this->policy->assertPermits($target);
        if ($this->authorizer === null) {
            throw new PlanActivationDenied('No plan activation authorizer is configured.');
        }
        if (trim($actorId) === '') {
            throw new PlanActivationDenied('An actor id is required to approve or activate a plan.');
        }
        if (is_string($plan)) {
            $stored = $this->plans->find($plan)
                ?? throw new PlanTransitionRejected(sprintf('Plan %s is not stored; only approved plans can be activated.', $plan));
            if ($stored->planId !== $plan) {
                throw new PlanTransitionRejected('The stored plan does not match the requested id.');
            }
            $plan = $stored;
        }
        if (!$this->authorizer->isAuthorized($actorId, $plan, $target)) {
            throw new PlanActivationDenied(sprintf('%s is not authorized to move plan %s to %s.', $actorId, $plan->planId, $target->value));
        }

        return $plan;
    }
}
