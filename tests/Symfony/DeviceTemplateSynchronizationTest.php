<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DeviceTemplateSynchronization;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Inventory\Application\Command\SynchronizeDeviceTemplates;
use Kadupul\Inventory\Application\Port\DeviceTemplateSynchronization;
use Kadupul\Inventory\Application\Query\InventoryAccessDenied;
use Kadupul\Inventory\Domain\DeviceSelection;

test('authorized synchronization preserves selection and actor', function (): void {
    $access = $this->createMock(ConsoleAccess::class);
    $access->method('consoleActor')->willReturn(new Actor(42, 'operator'));
    $access->method('canManageDevices')->willReturn(true);
    $selection = new DeviceSelection([7 => str_repeat('a', 64)]);
    $port = $this->createMock(DeviceTemplateSynchronization::class);
    $port->expects($this->once())->method('synchronizeTemplates')->with(42, $selection);
    (new SynchronizeDeviceTemplates($access, $port))($selection);
});

test('authorization precedes synchronization', function (): void {
    foreach ([null, new Actor(42, 'operator')] as $actor) {
        $access = $this->createMock(ConsoleAccess::class);
        $access->method('consoleActor')->willReturn($actor);
        $access->method('canManageDevices')->willReturn(false);
        $port = $this->createMock(DeviceTemplateSynchronization::class);
        $port->expects($this->never())->method('synchronizeTemplates');
        expect(fn() => (new SynchronizeDeviceTemplates($access, $port))(new DeviceSelection([7 => str_repeat('a', 64)])))->toThrow(function (InventoryAccessDenied $error) use (&$actor): void {
            expect($error->unauthenticated)->toBe($actor === null);
        }, message: 'Unauthorized template synchronization accepted');
    }
});
