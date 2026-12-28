<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\Monitoring\ActivateCollectionPlan;

use Kadupul\Monitoring\Application\ActivateCollectionPlan;
use Kadupul\Monitoring\Application\MonitoringPlanner;
use Kadupul\Monitoring\Application\Port\CollectionPlanStore;
use Kadupul\Monitoring\Domain\ActivationPolicy;
use Kadupul\Monitoring\Domain\PackState;
use Kadupul\Monitoring\Domain\PlanActivationDenied;
use Kadupul\Monitoring\Domain\PlanStatus;
use Kadupul\Monitoring\Domain\PlanTransitionRejected;
use Kadupul\Monitoring\Infrastructure\Persistence\InMemoryCollectionPlanStore;
use Kadupul\Monitoring\Infrastructure\Persistence\InMemoryPackRepository;
use Kadupul\Tests\Monitoring\Fakes\FakePlanActivationAuthorizer;
use Kadupul\Tests\Monitoring\Fakes\RecordingExistingMonitoring;
use Kadupul\Tests\Monitoring\PlanningFixture;

beforeEach(function (): void {
    $this->plans = new InMemoryCollectionPlanStore();
    $this->packs = new InMemoryPackRepository();
    $this->packs->save(PlanningFixture::pack());
    $this->proposed = (new MonitoringPlanner(new RecordingExistingMonitoring()))->plan(PlanningFixture::request([PlanningFixture::openConfig()]))->plans[0];
});

test('the default policy denies even an authorized actor', function (): void {
    $authorizer = new FakePlanActivationAuthorizer(['admin']);
    $activation = new ActivateCollectionPlan($this->plans, $this->packs, new ActivationPolicy(), $authorizer);

    assertDenied(fn() => $activation->approve($this->proposed, 'admin'), 'activation policy');
    expect($authorizer->asked)->toBe([])
        ->and($this->plans->forDevice(42))->toBe([]);
});

test('without an authorizer nothing is approved', function (): void {
    $activation = new ActivateCollectionPlan($this->plans, $this->packs, ActivationPolicy::allowApproved());

    assertDenied(fn() => $activation->approve($this->proposed, 'admin'), 'No plan activation authorizer');
    expect($this->plans->forDevice(42))->toBe([]);
});

test('an unauthorized or anonymous actor is denied', function (): void {
    $activation = new ActivateCollectionPlan($this->plans, $this->packs, ActivationPolicy::allowApproved(), new FakePlanActivationAuthorizer(['admin']));

    assertDenied(fn() => $activation->approve($this->proposed, 'guest'), 'guest is not authorized');
    assertDenied(fn() => $activation->approve($this->proposed, ' '), 'actor');
    expect($this->plans->forDevice(42))->toBe([]);
});

test('activation rejects incomplete authorization before accessing the plan store', function (): void {
    $store = $this->createMock(CollectionPlanStore::class);
    $store->expects($this->never())->method('find');
    $store->expects($this->never())->method('forDevice');
    $store->expects($this->never())->method('save');
    $authorizer = new FakePlanActivationAuthorizer(['admin']);
    $disabled = new ActivateCollectionPlan($store, $this->packs, new ActivationPolicy(), $authorizer);
    $unconfigured = new ActivateCollectionPlan($store, $this->packs, ActivationPolicy::allowApproved());
    $enabled = new ActivateCollectionPlan($store, $this->packs, ActivationPolicy::allowApproved(), $authorizer);

    assertDenied(fn() => $disabled->activate($this->proposed->planId, 'admin'), 'activation policy');
    assertDenied(fn() => $unconfigured->activate($this->proposed->planId, 'admin'), 'No plan activation authorizer');
    assertDenied(fn() => $enabled->activate($this->proposed->planId, ' '), 'actor');
    expect($authorizer->asked)->toBe([]);
});

test('approval does not give another actor permission to activate the stored plan', function (): void {
    $authorizer = new FakePlanActivationAuthorizer(['admin']);
    $activation = new ActivateCollectionPlan($this->plans, $this->packs, ActivationPolicy::allowApproved(), $authorizer);
    $approved = $activation->approve($this->proposed, 'admin');

    assertDenied(fn() => $activation->activate($approved->planId, 'guest'), 'guest is not authorized');
    expect($authorizer->asked)->toBe(['admin approved ' . $approved->planId, 'guest active ' . $approved->planId])
        ->and($this->plans->find($approved->planId)?->status)->toBe(PlanStatus::Approved)
        ->and($this->packs->find('openconfig-interfaces')?->state)->toBe(PackState::Installed);
});

test('an authorized actor approves then activates and the pack becomes active', function (): void {
    $authorizer = new FakePlanActivationAuthorizer(['admin']);
    $activation = new ActivateCollectionPlan($this->plans, $this->packs, ActivationPolicy::allowApproved(), $authorizer);

    $approved = $activation->approve($this->proposed, 'admin');
    expect($approved->status)->toBe(PlanStatus::Approved)
        ->and($this->packs->find('openconfig-interfaces')?->state)->toBe(PackState::Installed);

    $active = $activation->activate($approved->planId, 'admin');

    expect($active->status)->toBe(PlanStatus::Active)
        ->and($this->plans->find($approved->planId)?->status)->toBe(PlanStatus::Active)
        ->and($this->packs->find('openconfig-interfaces')?->state)->toBe(PackState::Active)
        ->and($authorizer->asked)->toBe(['admin approved ' . $approved->planId, 'admin active ' . $approved->planId]);
});

test('activating a newer plan supersedes the active one', function (): void {
    $activation = new ActivateCollectionPlan($this->plans, $this->packs, ActivationPolicy::allowApproved(), new FakePlanActivationAuthorizer(['admin']));
    $first = $activation->activate($activation->approve($this->proposed, 'admin')->planId, 'admin');
    $replacement = (new MonitoringPlanner(new RecordingExistingMonitoring()))->plan(PlanningFixture::request([PlanningFixture::ifMib()]))->plans[0];

    $activation->activate($activation->approve($replacement, 'admin')->planId, 'admin');

    expect($this->plans->find($first->planId)?->status)->toBe(PlanStatus::Superseded)
        ->and($this->plans->find($replacement->planId)?->status)->toBe(PlanStatus::Active);
});

test('a plan can only move forward one step at a time', function (): void {
    $activation = new ActivateCollectionPlan($this->plans, $this->packs, ActivationPolicy::allowApproved(), new FakePlanActivationAuthorizer(['admin']));

    expect(fn() => $activation->activate($this->proposed->planId, 'admin'))->toThrow(function (PlanTransitionRejected $e): void {
        expect($e->getMessage())->toContain('approved');
    }, message: 'A plan that was never approved was activated.');
    $approved = $activation->approve($this->proposed, 'admin');
    $this->expectException(PlanTransitionRejected::class);
    $activation->approve($approved, 'admin');
});

test('replaying a proposal cannot overwrite the active revision', function (): void {
    $activation = new ActivateCollectionPlan($this->plans, $this->packs, ActivationPolicy::allowApproved(), new FakePlanActivationAuthorizer(['admin']));
    $active = $activation->activate($activation->approve($this->proposed, 'admin')->planId, 'admin');

    expect(fn() => $activation->approve($this->proposed, 'admin'))->toThrow(PlanTransitionRejected::class)
        ->and($this->plans->find($active->planId))->toBe($active);
});

test('the store cannot substitute another plan for the requested revision', function (): void {
    $store = $this->createMock(CollectionPlanStore::class);
    $store->expects($this->once())->method('find')->willReturn($this->proposed->withStatus(PlanStatus::Approved));
    $store->expects($this->never())->method('forDevice');
    $store->expects($this->never())->method('save');
    $authorizer = new FakePlanActivationAuthorizer(['admin']);
    $activation = new ActivateCollectionPlan($store, $this->packs, ActivationPolicy::allowApproved(), $authorizer);

    expect(fn() => $activation->activate('00000000-0000-4000-8000-000000000001', 'admin'))->toThrow(PlanTransitionRejected::class)
        ->and($authorizer->asked)->toBe([]);
});

test('supersession cannot reach a different device returned by the store', function (): void {
    $approved = $this->proposed->withStatus(PlanStatus::Approved);
    $other = (new MonitoringPlanner(new RecordingExistingMonitoring()))->plan(PlanningFixture::request([PlanningFixture::openConfig()], deviceId: 43))->plans[0]
        ->withStatus(PlanStatus::Approved)->withStatus(PlanStatus::Active);
    $store = $this->createMock(CollectionPlanStore::class);
    $store->expects($this->once())->method('find')->willReturn($approved);
    $store->expects($this->once())->method('forDevice')->with(42)->willReturn([$other]);
    $store->expects($this->once())->method('save')->with($approved->withStatus(PlanStatus::Active));
    $activation = new ActivateCollectionPlan($store, $this->packs, ActivationPolicy::allowApproved(), new FakePlanActivationAuthorizer(['admin']));

    expect($activation->activate($approved->planId, 'admin')->status)->toBe(PlanStatus::Active);
});

test('status transitions outside the lifecycle are rejected', function (): void {
    $this->expectException(PlanTransitionRejected::class);
    $this->expectExceptionMessage('proposed to active');

    $this->proposed->withStatus(PlanStatus::Active);
});

function assertDenied(\Closure $action, string $reason): void
{
    expect(fn() => $action())->toThrow(function (PlanActivationDenied $e) use (&$reason): void {
        expect($e->getMessage())->toContain($reason);
    }, message: 'The action was allowed.');
}
