<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleOperator;
use Kadupul\IdentityAccess\Contract\OperatorDatabase;
use Kadupul\Platform\Application\Command\InstallationAccessDenied;
use Kadupul\Platform\Application\Command\MaintenanceRealm;
use Kadupul\Platform\Application\Command\MaintenanceTarget;
use Kadupul\Platform\Application\Port\DatabaseMaintenance;
use Kadupul\Platform\Application\Port\DatabaseTarget;
use Kadupul\Tests\Fixtures\MaintenanceOperator;
use PHPUnit\Framework\TestCase;

abstract class MaintenanceTargetFixture extends TestCase
{
    use MaintenanceOperator;

    /** @return iterable<string, array{MaintenanceRealm, bool, bool, bool}> */
    public static function grants(): iterable
    {
        yield 'utilities with realm 15' => [MaintenanceRealm::Utilities, true, false, true];
        yield 'utilities with only realm 26' => [MaintenanceRealm::Utilities, false, true, false];
        yield 'upgrade with realm 26' => [MaintenanceRealm::Upgrade, false, true, true];
        yield 'upgrade with only realm 15' => [MaintenanceRealm::Upgrade, true, false, false];
    }
}

pest()->extend(MaintenanceTargetFixture::class);

dataset('grants', MaintenanceTargetFixture::grants(...));

test('each realm checks only its own grant', function (MaintenanceRealm $realm, bool $utilities, bool $upgrade, bool $allowed): void {
    $target = $this->maintenanceTarget(false, $upgrade, $utilities, new Actor(4, 'ops'));
    if (!$allowed) {
        $this->expectException(InstallationAccessDenied::class);
    }
    $scope = $target->select(false, 'ops', $realm);
    expect([$scope->target, $scope->actor->id])->toBe([DatabaseTarget::Local, 4]);
})->with('grants');

test('a collector operator is checked on main', function (): void {
    $operator = $this->createMock(ConsoleOperator::class);
    $operator->expects(self::once())->method('select')->with('ops', OperatorDatabase::Main);
    $operator->method('actor')->willReturn(new Actor(4, 'ops'));
    $operator->method('canUpgradeInstallation')->willReturn(true);
    $maintenance = $this->createStub(DatabaseMaintenance::class);
    $maintenance->method('isRemoteCollector')->willReturn(true);
    $scope = (new MaintenanceTarget($operator, $maintenance))->select(false, 'ops', MaintenanceRealm::Upgrade);
    expect($scope->target)->toBe(DatabaseTarget::Main);
});

test('a refusal carries the actor and target', function (): void {
    $target = $this->maintenanceTarget(true, false, true, new Actor(4, 'ops'));
    try {
        $target->select(false, 'ops', MaintenanceRealm::Upgrade);
        self::fail('Expected a refusal');
    } catch (InstallationAccessDenied $denied) {
        expect([$denied->actorId, $denied->target])->toBe([4, DatabaseTarget::Main]);
    }
});

test('an unknown operator is refused without an actor', function (): void {
    $target = $this->maintenanceTarget(actor: null);
    try {
        $target->select(true, 'nobody', MaintenanceRealm::Upgrade);
        self::fail('Expected a refusal');
    } catch (InstallationAccessDenied $denied) {
        expect([$denied->actorId, $denied->target])->toBe([null, DatabaseTarget::Local]);
    }
});

test('an empty operator is refused before any lookup', function (): void {
    $operator = $this->createMock(ConsoleOperator::class);
    $operator->expects(self::never())->method(self::anything());
    $maintenance = $this->createMock(DatabaseMaintenance::class);
    $maintenance->expects(self::never())->method(self::anything());
    try {
        (new MaintenanceTarget($operator, $maintenance))->select(false, '', MaintenanceRealm::Upgrade);
        self::fail('Expected a refusal');
    } catch (InstallationAccessDenied $denied) {
        expect($denied->target)->toBeNull();
    }
});
