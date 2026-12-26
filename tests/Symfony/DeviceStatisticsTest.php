<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DeviceStatistics;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Inventory\Application\Command\ClearDeviceStatistics;
use Kadupul\Inventory\Application\Port\DeviceStatistics;
use Kadupul\Inventory\Application\Query\InventoryAccessDenied;
use Kadupul\Inventory\Domain\DeviceSelection;

test('authorized reset preserves selection and actor', function (): void {
    $access = $this->createMock(ConsoleAccess::class);
    $access->method('consoleActor')->willReturn(new Actor(42, 'operator'));
    $access->method('canManageDevices')->willReturn(true);
    $selection = new DeviceSelection([7 => str_repeat('a', 64)]);
    $port = $this->createMock(DeviceStatistics::class);
    $port->expects($this->once())->method('clearStatistics')->with(42, $selection);
    (new ClearDeviceStatistics($access, $port))($selection);
});

test('authorization precedes reset', function (): void {
    foreach ([null, new Actor(42, 'operator')] as $actor) {
        $access = $this->createMock(ConsoleAccess::class);
        $access->method('consoleActor')->willReturn($actor);
        $access->method('canManageDevices')->willReturn(false);
        $port = $this->createMock(DeviceStatistics::class);
        $port->expects($this->never())->method('clearStatistics');
        expect(fn() => (new ClearDeviceStatistics($access, $port))(new DeviceSelection([7 => str_repeat('a', 64)])))->toThrow(function (InventoryAccessDenied $error) use (&$actor): void {
            expect($error->unauthenticated)->toBe($actor === null);
        }, message: 'Unauthorized reset accepted');
    }
});
