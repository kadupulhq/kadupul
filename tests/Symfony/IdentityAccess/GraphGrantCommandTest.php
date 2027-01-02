<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\IdentityAccess\GraphGrantCommand;

use Kadupul\IdentityAccess\Application\Command\GraphGrantRefused;
use Kadupul\IdentityAccess\Application\Command\ManageGraphGrants;
use Kadupul\IdentityAccess\Application\Port\Clock;
use Kadupul\IdentityAccess\Application\Port\GraphGrantStore;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Contract\ConsoleOperator;
use Kadupul\IdentityAccess\Domain\GraphGrant;
use Kadupul\IdentityAccess\Domain\GraphPrincipalType;
use PHPUnit\Framework\TestCase;

const SCOPE = 'ks_06bq2v9d5xj0r8t1m4c7a9w3ke';

// docs/graph/api.md: grant commands need user management and name one account
// or group and one scope.

abstract class GraphGrantCommandFixture extends TestCase
{
    /**
     * @param list<int> $ids what the name picks out
     * @param \ArrayObject<int, mixed> $stored
     * @param \ArrayObject<int, AuditEvent> $audited
     */
    protected function command(bool $manages, array $ids, \ArrayObject $stored, \ArrayObject $audited): ManageGraphGrants
    {
        $operator = $this->createStub(ConsoleOperator::class);
        $operator->method('actor')->willReturn(new Actor(1, 'admin'));
        $operator->method('canManageUsers')->willReturn($manages);
        $store = $this->createStub(GraphGrantStore::class);
        $store->method('principalIds')->willReturn($ids);
        $store->method('add')->willReturnCallback(static function (GraphGrant $grant) use ($stored): void {
            $stored->append($grant);
        });
        $trail = $this->createStub(AuditTrail::class);
        $trail->method('record')->willReturnCallback(static function (AuditEvent $event) use ($audited): void {
            $audited->append($event);
        });
        $clock = $this->createStub(Clock::class);
        $clock->method('now')->willReturn(new \DateTimeImmutable('2027-01-01T00:00:00Z'));

        return new ManageGraphGrants($operator, $store, $trail, $clock);
    }
}

uses(GraphGrantCommandFixture::class);

test('an added grant is what was asked for and is audited', function (string $kind, bool $deny, bool $inherit): void {
    // Named in the dataset so the enum is loaded while coverage is collected.
    $type = GraphPrincipalType::from($kind);
    [$stored, $audited] = [new \ArrayObject(), new \ArrayObject()];

    $grant = $this->command(true, [7], $stored, $audited)->add('admin', $type, 'ops', SCOPE, $deny, $inherit);

    expect($grant)->toEqual(new GraphGrant($type, 7, SCOPE, $deny, $inherit, 'ops'))
        ->and($stored->getArrayCopy())->toEqual([$grant])
        ->and($audited)->toHaveCount(1)
        ->and($audited[0]->targetId)->toBe(SCOPE . ':' . $type->value . ':7:' . ($deny ? 'deny' : 'allow'))
        ->and($audited[0]->outcome)->toBe(AuditEvent::SUCCEEDED);
})->with([
    'account, inherited allow' => ['user', false, true],
    'group, deny on one scope' => ['group', true, false],
]);

test('a refused grant stores nothing', function (bool $manages, array $ids, string $scope, string $why): void {
    [$stored, $audited] = [new \ArrayObject(), new \ArrayObject()];
    $command = $this->command($manages, $ids, $stored, $audited);

    expect(fn() => $command->add('admin', GraphPrincipalType::User, 'ops', $scope, false, true))
        ->toThrow(GraphGrantRefused::class, $why)
        ->and($stored)->toHaveCount(0);
})->with([
    'no user management' => [false, [7], SCOPE, 'User management access denied.'],
    'no such account' => [true, [], SCOPE, 'No user has that name.'],
    'name in two realms' => [true, [7, 8], SCOPE, 'More than one user has that name.'],
    'not a scope id' => [true, [7], 'lab', '--scope must be a scope id'],
]);
