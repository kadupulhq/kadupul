<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\GrantItemPermission;

use Kadupul\IdentityAccess\Application\Command\GrantItemPermission;
use Kadupul\IdentityAccess\Application\Command\GrantOutcome;
use Kadupul\IdentityAccess\Application\Command\UserCommandAccess;
use Kadupul\IdentityAccess\Application\Command\UserManagementDenied;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Contract\CollectorTopology;
use Kadupul\IdentityAccess\Contract\ConsoleOperator;
use Kadupul\IdentityAccess\Domain\ItemPermissionRequest;
use Kadupul\IdentityAccess\Domain\ItemType;
use Kadupul\Tests\Fixtures\InMemoryItemPermissions;

beforeEach(function (): void {
    $this->events = [];
});

function useCase(InMemoryItemPermissions $permissions, bool $manage = true, bool $collector = false): GrantItemPermission
{
    $operator = test()->createStub(ConsoleOperator::class);
    $operator->method('actor')->willReturn(new Actor(3, 'ops'));
    $operator->method('canManageUsers')->willReturn($manage);
    $topology = test()->createStub(CollectorTopology::class);
    $topology->method('isRemoteCollector')->willReturn($collector);
    $trail = test()->createStub(AuditTrail::class);
    $trail->method('record')->willReturnCallback(function (AuditEvent $event): void {
        test()->events = [...test()->events, $event];
    });

    return new GrantItemPermission(new UserCommandAccess($operator, $topology, $trail), $permissions);
}

function request(?string $user = '7', ?ItemType $type = ItemType::Host, ?string $item = '5'): ItemPermissionRequest
{
    return ItemPermissionRequest::parse($user, $type, $item);
}

test('it grants and audits the grant', function (): void {
    $permissions = new InMemoryItemPermissions();
    $report = (useCase($permissions))(request(), false, null, true);

    expect($report->outcome)->toBe(GrantOutcome::Granted)
        ->and($permissions->grants)->toBe(['Local:7:3:5'])
        ->and([$this->events[0]->action, $this->events[0]->targetType, $this->events[0]->targetId, $this->events[0]->outcome])->toBe(['permission.grant', 'user-permission', 'local:7:3:5', AuditEvent::SUCCEEDED]);
});

// Each request has one fault, or two where the original reported the first.
dataset('refusals', function (): iterable {
    yield 'an unknown user' => [ItemPermissionRequest::parse('8', ItemType::Host, '5'), GrantOutcome::UserInvalid];
    yield 'a user that is not a number' => [ItemPermissionRequest::parse('abc', ItemType::Host, '5'), GrantOutcome::UserInvalid];
    yield 'no item type' => [ItemPermissionRequest::parse('7', null, '5'), GrantOutcome::ItemTypeMissing];
    yield 'no item id' => [ItemPermissionRequest::parse('7', ItemType::Host, null), GrantOutcome::ItemIdMissing];
    yield 'an item that does not exist' => [ItemPermissionRequest::parse('7', ItemType::Host, '6'), GrantOutcome::ItemInvalid];
    yield 'an item of another type' => [ItemPermissionRequest::parse('7', ItemType::Tree, '5'), GrantOutcome::ItemInvalid];
    yield 'an item that is not a number' => [ItemPermissionRequest::parse('7', ItemType::Host, 'abc'), GrantOutcome::ItemInvalid];
    yield 'a bad user hides a missing type' => [ItemPermissionRequest::parse('8', null, null), GrantOutcome::UserInvalid];
    yield 'a missing type hides a missing id' => [ItemPermissionRequest::parse('7', null, null), GrantOutcome::ItemTypeMissing];
});

test('it reports the first fault and grants nothing', function (ItemPermissionRequest $request, GrantOutcome $expected): void {
    $permissions = new InMemoryItemPermissions();

    expect((useCase($permissions))($request, false, null, true)->outcome)->toBe($expected)
        ->and($permissions->grants)->toBe([])
        ->and($this->events)->toBe([]);
})->with('refusals');

test('without a user it validates the item and grants nothing', function (): void {
    $permissions = new InMemoryItemPermissions();
    $report = (useCase($permissions))(request(null), false, null, true);

    expect($report->outcome)->toBe(GrantOutcome::NoUser)
        ->and($report->succeeded())->toBeTrue()
        ->and($permissions->grants)->toBe([])
        ->and((useCase($permissions))(request(null, ItemType::Host, '6'), false, null, true)->outcome)->toBe(GrantOutcome::ItemInvalid);
});

test('a dry run checks everything and writes nothing', function (): void {
    $permissions = new InMemoryItemPermissions();
    $report = (useCase($permissions))(request(), false, null, false);

    expect([$report->outcome, $report->dryRun])->toBe([GrantOutcome::Planned, true])
        ->and($permissions->grants)->toBe([])
        ->and($this->events)->toBe([]);
});

test('a refused write is reported and audited as failed', function (): void {
    $report = (useCase(new InMemoryItemPermissions(result: false)))(request(), false, null, true);

    expect($report->outcome)->toBe(GrantOutcome::NotGranted)
        ->and($report->succeeded())->toBeFalse()
        ->and($this->events[0]->outcome)->toBe(AuditEvent::FAILED);
});

test('a collector grants on the main database unless local', function (): void {
    $permissions = new InMemoryItemPermissions();
    (useCase($permissions, collector: true))(request(), false, null, true);
    (useCase($permissions, collector: true))(request(), true, null, true);

    expect($permissions->grants)->toBe(['Main:7:3:5', 'Local:7:3:5']);
});

test('without realm1 nothing is read or granted', function (): void {
    $permissions = new InMemoryItemPermissions();
    expect(fn() => (useCase($permissions, manage: false))(request(), false, null, true))->toThrow(UserManagementDenied::class, message: 'The refusal was not raised.');

    expect($permissions->grants)->toBe([])
        ->and($this->events[0]->outcome)->toBe(AuditEvent::DENIED);
});
