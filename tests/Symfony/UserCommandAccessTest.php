<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\UserCommandAccess;

use Kadupul\IdentityAccess\Application\Command\UserCommandAccess;
use Kadupul\IdentityAccess\Application\Command\UserManagementDenied;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Contract\CollectorTopology;
use Kadupul\IdentityAccess\Contract\ConsoleOperator;
use Kadupul\IdentityAccess\Contract\OperatorDatabase;

beforeEach(function (): void {
    $this->events = [];
});

function access(bool $collector = false, bool $manage = true, ?Actor $actor = new Actor(7, 'admin'), ?ConsoleOperator &$operator = null): UserCommandAccess
{
    $operator = test()->createMock(ConsoleOperator::class);
    $operator->method('actor')->willReturn($actor);
    $operator->method('canManageUsers')->willReturn($manage);
    $topology = test()->createStub(CollectorTopology::class);
    $topology->method('isRemoteCollector')->willReturn($collector);
    $trail = test()->createStub(AuditTrail::class);
    $trail->method('record')->willReturnCallback(function (AuditEvent $event): void {
        test()->events = [...test()->events, $event];
    });

    return new UserCommandAccess($operator, $topology, $trail);
}

dataset('targets', function (): iterable {
    yield 'primary' => [false, false, OperatorDatabase::Local];
    yield 'primary with --local' => [false, true, OperatorDatabase::Local];
    yield 'collector' => [true, false, OperatorDatabase::Main];
    yield 'collector with --local' => [true, true, OperatorDatabase::Local];
});

test('it works on the database the original scripts used', function (bool $collector, bool $local, OperatorDatabase $expected): void {
    $scope = access($collector, operator: $operator)->select('user.copy', $local, null, true);

    expect($scope->database)->toBe($expected)
        ->and($scope->actor->id)->toBe(7)
        ->and($this->events)->toBe([]);
})->with('targets');

test('it selects the operator on the target database', function (): void {
    $access = access(true, operator: $operator);
    $operator->expects($this->once())->method('select')->with('ops', OperatorDatabase::Main);

    $access->select('user.copy', false, 'ops', true);
});

test('an operator without user management is refused and audited', function (): void {
    $access = access(manage: false);

    expect(fn() => $access->select('user.copy', false, null, true))->toThrow(function (UserManagementDenied $denied): void {
        expect($denied->actorId)->toBe(7);
    }, message: 'The refusal was not raised.');
    expect($this->events)->toHaveCount(1)
        ->and(fields($this->events[0]))->toBe(['user.copy', 'database', 'local', 'denied', 'denied', 7]);
});

test('a dry run refusal carries the dry run suffix', function (): void {
    try {
        access(manage: false)->select('user.copy', false, null, false);
    } catch (UserManagementDenied) {
    }

    expect($this->events[0]->action)->toBe('user.copy.dry-run');
});

test('an unknown operator is refused without an actor', function (): void {
    expect(fn() => access(true, actor: null)->select('user.copy', false, 'nobody', true))->toThrow(function (UserManagementDenied $denied): void {
        expect($denied->actorId)->toBeNull();
    }, message: 'The refusal was not raised.');
    expect($this->events[0]->actorId)->toBeNull()
        ->and($this->events[0]->targetId)->toBe('main');
});

test('an empty operator name is refused instead of falling back to the admin setting', function (): void {
    $access = access(operator: $operator);
    $operator->expects($this->never())->method('select');

    $this->expectException(UserManagementDenied::class);
    $access->select('user.copy', false, '', true);
});

test('a change is audited against the target database', function (): void {
    $access = access(true);
    $scope = $access->select('user.copy', false, null, true);

    $access->change($access->correlation(), $scope, 'user.copy', 'user', 'abc123', false);

    expect($this->events[0]->targetId)->toBe('main:abc123')
        ->and($this->events[0]->outcome)->toBe(AuditEvent::FAILED);
});

/** @return list<int|string|null> */
function fields(AuditEvent $event): array
{
    return [$event->action, $event->targetType, $event->targetId, $event->decision, $event->outcome, $event->actorId];
}
