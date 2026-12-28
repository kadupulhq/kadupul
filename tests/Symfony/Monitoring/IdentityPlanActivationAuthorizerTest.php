<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Monitoring\IdentityPlanActivationAuthorizer;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\BindingApprovalPermission;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Monitoring\Application\ActivateCollectionPlan;
use Kadupul\Monitoring\Application\MonitoringPlanner;
use Kadupul\Monitoring\Application\Port\CollectionPlanStore;
use Kadupul\Monitoring\Application\Port\PlanTransitionPermission;
use Kadupul\Monitoring\Domain\ActivationPolicy;
use Kadupul\Monitoring\Domain\CollectionPlan;
use Kadupul\Monitoring\Domain\PackState;
use Kadupul\Monitoring\Domain\PlanActivationDenied;
use Kadupul\Monitoring\Domain\PlanStatus;
use Kadupul\Monitoring\Infrastructure\Persistence\InMemoryCollectionPlanStore;
use Kadupul\Monitoring\Infrastructure\Persistence\InMemoryPackRepository;
use Kadupul\Monitoring\Infrastructure\Security\IdentityPlanActivationAuthorizer;
use Kadupul\Tests\Monitoring\Fakes\RecordingAuditTrail;
use Kadupul\Tests\Monitoring\Fakes\RecordingExistingMonitoring;
use Kadupul\Tests\Monitoring\PlanningFixture;

beforeEach(function (): void {
    $this->plans = new InMemoryCollectionPlanStore();
    $this->packs = new InMemoryPackRepository();
    $this->packs->save(PlanningFixture::pack());
    $this->proposal = (new MonitoringPlanner(new RecordingExistingMonitoring()))->plan(PlanningFixture::request([PlanningFixture::openConfig()]))->plans[0];
    $this->audit = new RecordingAuditTrail();
    $this->actor = new Actor(7, 'operator');
    $this->access = $this->createStubForIntersectionOfInterfaces([ConsoleAccess::class, BindingApprovalPermission::class]);
    $this->permission = $this->createStub(PlanTransitionPermission::class);
});

function transitions(?PlanTransitionPermission $permission, ?CollectionPlanStore $plans = null): ActivateCollectionPlan
{
    $authorizer = new IdentityPlanActivationAuthorizer(test()->access, test()->audit, $permission);

    return new ActivateCollectionPlan($plans ?? test()->plans, test()->packs, ActivationPolicy::allowApproved(), $authorizer);
}

test('approval and activation each require the signed-in actor, visible device and exact plan transition', function (): void {
    $this->access->method('consoleActor')->willReturn($this->actor);
    $this->access->method('canManageDevices')->willReturn(true);
    $permission = $this->createMock(PlanTransitionPermission::class);
    $permission->expects($this->exactly(2))->method('canViewDevice')->with($this->actor, 42)->willReturn(true);
    $checked = [];
    $permission->expects($this->exactly(2))->method('mayTransition')->willReturnCallback(
        static function (Actor $actor, CollectionPlan $plan, PlanStatus $target) use (&$checked): bool {
            $checked[] = [$actor, $plan, $target];

            return true;
        },
    );
    $activation = transitions($permission);
    $approved = $activation->approve($this->proposal, '7');
    $active = $activation->activate($approved->planId, '7');

    expect($active->status)->toBe(PlanStatus::Active)
        ->and($checked)->toBe([[$this->actor, $this->proposal, PlanStatus::Approved], [$this->actor, $approved, PlanStatus::Active]])
        ->and($this->audit->events)->toHaveCount(2);
    [$approval, $activation] = $this->audit->events;
    expect($approval->action)->toBe('monitoring.plan.approve.authorize')
        ->and($activation->action)->toBe('monitoring.plan.activate.authorize')
        ->and($approval->correlationId)->not->toBe($activation->correlationId);
    foreach ($this->audit->events as $event) {
        expect($event->actorId)->toBe(7)
            ->and($event->targetType)->toBe('collection_plan')
            ->and($event->targetId)->toBe('42:' . $approved->planId)
            ->and($event->decision)->toBe(AuditEvent::ALLOWED)
            ->and($event->outcome)->toBe(AuditEvent::SUCCEEDED)
            ->and($event->json())->not->toContain('operator', 'gnmi');
    }
});

test('a failed approval check records only the trusted actor and leaves the store empty', function (
    ?int $signedIn,
    string $claimed,
    bool $manage,
    bool $visible,
    ?bool $permitted,
): void {
    $this->access->method('consoleActor')->willReturn($signedIn === null ? null : new Actor($signedIn, 'operator'));
    $this->access->method('canManageDevices')->willReturn($manage);
    $this->access->method('mayApproveBindings')->willReturn(true);
    $this->permission->method('canViewDevice')->willReturn($visible);
    $this->permission->method('mayTransition')->willReturn($permitted ?? true);
    $activation = transitions($permitted === null ? null : $this->permission);

    expect(fn() => $activation->approve($this->proposal, $claimed))->toThrow(PlanActivationDenied::class)
        ->and($this->plans->forDevice(42))->toBe([])
        ->and($this->audit->events)->toHaveCount(1);
    $event = $this->audit->events[0];
    expect($event->actorId)->toBe($signedIn > 0 ? $signedIn : null)
        ->and($event->decision)->toBe(AuditEvent::DENIED)
        ->and($event->outcome)->toBe(AuditEvent::DENIED);
})->with([
    'no session' => [null, '7', true, true, true],
    'invalid session actor' => [0, '0', true, true, true],
    'different actor' => [7, '8', true, true, true],
    'noncanonical actor' => [7, '07', true, true, true],
    'device management denied' => [7, '7', false, true, true],
    'device hidden' => [7, '7', true, false, true],
    'no plan permission provider' => [7, '7', true, true, null],
    'binding permission alone' => [7, '7', true, true, false],
]);

test('lookup failures are audited without exception text', function (string $failure): void {
    foreach (['consoleActor' => $this->actor, 'canManageDevices' => true, 'canViewDevice' => true, 'mayTransition' => true] as $method => $value) {
        $service = method_exists($this->access, $method) ? $this->access : $this->permission;
        if ($failure === $method) {
            $service->method($method)->willThrowException(new \RuntimeException('private diagnostic'));
        } else {
            $service->method($method)->willReturn($value);
        }
    }
    expect(fn() => transitions($this->permission)->approve($this->proposal, '7'))->toThrow(PlanActivationDenied::class)
        ->and($this->plans->forDevice(42))->toBe([])
        ->and($this->audit->events)->toHaveCount(1);
    $event = $this->audit->events[0];
    expect($event->decision)->toBe(AuditEvent::DENIED)
        ->and($event->actorId)->toBe($failure === 'consoleActor' ? null : 7)
        ->and($event->json())->not->toContain('private diagnostic');
})->with(['consoleActor', 'canManageDevices', 'canViewDevice', 'mayTransition']);

test('activation rechecks each gate before enumerating or changing plans', function (string $failure): void {
    $this->access->method('consoleActor')->willReturn($this->actor, $failure === 'actor' ? new Actor(8, 'other') : $this->actor);
    $this->access->method('canManageDevices')->willReturn(true);
    $this->permission->method('canViewDevice')->willReturn(true, $failure !== 'visibility');
    $this->permission->method('mayTransition')->willReturn(true, $failure !== 'permission');
    $approved = transitions($this->permission)->approve($this->proposal, '7');
    $plans = $this->createMock(CollectionPlanStore::class);
    $plans->expects($this->once())->method('find')->with($approved->planId)->willReturn($approved);
    $plans->expects($this->never())->method('forDevice');
    $plans->expects($this->never())->method('save');
    $this->audit->failing = $failure === 'audit';

    expect(fn() => transitions($this->permission, $plans)->activate($approved->planId, '7'))->toThrow(PlanActivationDenied::class)
        ->and($this->packs->find($approved->packName)?->state)->toBe(PackState::Installed)
        ->and($this->audit->events)->toHaveCount($this->audit->failing ? 1 : 2);
    if (!$this->audit->failing) {
        expect($this->audit->events[1]->decision)->toBe(AuditEvent::DENIED)
            ->and($this->audit->events[1]->action)->toBe('monitoring.plan.activate.authorize');
    }
})->with(['actor', 'visibility', 'permission', 'audit']);

test('an audit outage prevents storing an otherwise authorized approval', function (): void {
    $this->access->method('consoleActor')->willReturn($this->actor);
    $this->access->method('canManageDevices')->willReturn(true);
    $this->permission->method('canViewDevice')->willReturn(true);
    $this->permission->method('mayTransition')->willReturn(true);
    $this->audit->failing = true;

    expect(fn() => transitions($this->permission)->approve($this->proposal, '7'))->toThrow(PlanActivationDenied::class)
        ->and($this->plans->forDevice(42))->toBe([]);
});

test('an actor cannot authorize a skipped or unsupported transition', function (PlanStatus $target): void {
    $this->access->method('consoleActor')->willReturn($this->actor);
    $this->access->method('canManageDevices')->willReturn(true);
    $this->permission->method('canViewDevice')->willReturn(true);
    $this->permission->method('mayTransition')->willReturn(true);
    $authorizer = new IdentityPlanActivationAuthorizer($this->access, $this->audit, $this->permission);
    $plan = $target === PlanStatus::Superseded ? $this->proposal->withStatus(PlanStatus::Approved) : $this->proposal;

    expect($authorizer->isAuthorized('7', $plan, $target))->toBeFalse()
        ->and($this->audit->events[0]->decision)->toBe(AuditEvent::DENIED);
})->with([PlanStatus::Active, PlanStatus::Proposed, PlanStatus::Superseded]);
