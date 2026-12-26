<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Monitoring\BindingApprovalGuard;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\BindingApprovalPermission;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Monitoring\Infrastructure\Workflow\BindingApprovalGuard;
use Kadupul\Monitoring\Infrastructure\Workflow\CapabilitySubject;
use Kadupul\Monitoring\Infrastructure\Workflow\StatusMarkingStore;
use Kadupul\Monitoring\Infrastructure\Workflow\WorkflowBindingApprovalAuthorizer;
use Kadupul\Tests\Monitoring\BindingFixture;
use Kadupul\Tests\Monitoring\Fakes\RecordingAuditTrail;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Workflow\Definition;
use Symfony\Component\Workflow\Event\GuardEvent;
use Symfony\Component\Workflow\Marking;
use Symfony\Component\Workflow\StateMachine;
use Symfony\Component\Workflow\Transition;

// Drives the real guard through a real state machine; only the IdentityAccess
// ports and the audit sink are fakes.

beforeEach(function (): void {
    $this->audit = new RecordingAuditTrail();
});

test('a signed in actor with the permission is allowed and audited', function (): void {
    $authorizer = authorizer(new Actor(7, 'operator'), true);

    expect($authorizer->isAuthorized('7', BindingFixture::key()))->toBeTrue();
    assertOneDecision(AuditEvent::ALLOWED, AuditEvent::SUCCEEDED, 7);
});

test('an actor without the permission is denied and audited', function (): void {
    $authorizer = authorizer(new Actor(7, 'operator'), false);

    expect($authorizer->isAuthorized('7', BindingFixture::key()))->toBeFalse();
    assertOneDecision(AuditEvent::DENIED, AuditEvent::DENIED, 7);
});

test('no signed in actor is denied even when the caller names one', function (): void {
    $authorizer = authorizer(null, true);

    expect($authorizer->isAuthorized('7', BindingFixture::key()))->toBeFalse();
    assertOneDecision(AuditEvent::DENIED, AuditEvent::DENIED, null);
});

test('a claimed actor that is not the signed in actor is denied', function (): void {
    $authorizer = authorizer(new Actor(7, 'operator'), true);

    expect($authorizer->isAuthorized('8', BindingFixture::key()))->toBeFalse();
    assertOneDecision(AuditEvent::DENIED, AuditEvent::DENIED, 7);
});

test('a failed actor lookup is denied', function (): void {
    $access = new class implements ConsoleAccess {
        public function consoleActor(): ?Actor
        {
            throw new \RuntimeException('database gone');
        }

        public function canManageDevices(Actor $actor): bool
        {
            return true;
        }
    };

    expect(build($access, permission(true))->isAuthorized('7', BindingFixture::key()))->toBeFalse();
    assertOneDecision(AuditEvent::DENIED, AuditEvent::DENIED, null);
});

test('a failed permission lookup is denied', function (): void {
    $permission = new class implements BindingApprovalPermission {
        public function mayApproveBindings(Actor $actor): bool
        {
            throw new \RuntimeException('database gone');
        }
    };

    expect(build(access(new Actor(7, 'operator')), $permission)->isAuthorized('7', BindingFixture::key()))->toBeFalse();
    assertOneDecision(AuditEvent::DENIED, AuditEvent::DENIED, 7);
});

test('an allowed decision that cannot be audited is denied', function (): void {
    $this->audit->failing = true;

    expect(authorizer(new Actor(7, 'operator'), true)->isAuthorized('7', BindingFixture::key()))->toBeFalse()
        ->and($this->audit->events)->toBe([]);
});

test('a denied decision stays denied when the audit sink fails', function (): void {
    $this->audit->failing = true;

    expect(authorizer(new Actor(7, 'operator'), false)->isAuthorized('7', BindingFixture::key()))->toBeFalse();
});

test('every decision names the binding and a unique correlation id', function (): void {
    $authorizer = authorizer(new Actor(7, 'operator'), true);
    $key = BindingFixture::key();
    $authorizer->isAuthorized('7', $key);
    $authorizer->isAuthorized('8', $key);

    expect($this->audit->events)->toHaveCount(2)
        ->and($this->audit->events[0]->targetId)->toBe($key->bindingId())
        ->and($this->audit->events[0]->targetType)->toBe('metric_binding')
        ->and($this->audit->events[0]->action)->toBe(BindingApprovalGuard::ACTION)
        ->and($this->audit->events[1]->correlationId)->not->toBe($this->audit->events[0]->correlationId);
});

test('a subject that is not a binding is blocked without an audit record', function (): void {
    $subject = new CapabilitySubject();
    $event = new GuardEvent(
        $subject,
        new Marking(['advertised' => 1]),
        new Transition('approve', 'proposed', 'approved'),
        workflow(guard(new Actor(7, 'operator'), true)),
    );

    guard(new Actor(7, 'operator'), true)($event);

    expect($event->isBlocked())->toBeTrue()
        ->and($this->audit->events)->toBe([]);
});

function assertOneDecision(string $decision, string $outcome, ?int $actorId): void
{
    expect(test()->audit->events)->toHaveCount(1);
    $event = test()->audit->events[0];
    expect($event->decision)->toBe($decision)
        ->and($event->outcome)->toBe($outcome)
        ->and($event->actorId)->toBe($actorId);
}

function authorizer(?Actor $actor, bool $permitted): WorkflowBindingApprovalAuthorizer
{
    return build(access($actor), permission($permitted));
}

function build(ConsoleAccess $access, BindingApprovalPermission $permission): WorkflowBindingApprovalAuthorizer
{
    return new WorkflowBindingApprovalAuthorizer(workflow(new BindingApprovalGuard($access, $permission, test()->audit)));
}

function guard(?Actor $actor, bool $permitted): BindingApprovalGuard
{
    return new BindingApprovalGuard(access($actor), permission($permitted), test()->audit);
}

function workflow(BindingApprovalGuard $guard): StateMachine
{
    $dispatcher = new EventDispatcher();
    $dispatcher->addListener('workflow.metric_binding.guard.approve', $guard);
    $definition = new Definition(
        ['proposed', 'approved'],
        [new Transition('approve', 'proposed', 'approved')],
        'proposed',
    );

    return new StateMachine($definition, new StatusMarkingStore(), $dispatcher, 'metric_binding');
}

function access(?Actor $actor): ConsoleAccess
{
    return new class ($actor) implements ConsoleAccess {
        public function __construct(private ?Actor $actor) {}

        public function consoleActor(): ?Actor
        {
            return $this->actor;
        }

        public function canManageDevices(Actor $actor): bool
        {
            return true;
        }
    };
}

function permission(bool $permitted): BindingApprovalPermission
{
    return new class ($permitted) implements BindingApprovalPermission {
        public function __construct(private bool $permitted) {}

        public function mayApproveBindings(Actor $actor): bool
        {
            return $this->permitted;
        }
    };
}
