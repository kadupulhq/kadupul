<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DeviceRemoval;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Inventory\Application\Command\RemoveDevices;
use Kadupul\Inventory\Application\Port\DeviceRemovals;
use Kadupul\Inventory\Application\Query\InventoryAccessDenied;
use Kadupul\Inventory\Application\Query\PrepareDeviceRemoval;
use Kadupul\Inventory\Domain\DeviceEditConflict;
use Kadupul\Inventory\Domain\DeviceRemoval;
use Kadupul\Inventory\Domain\DeviceRemovalPolicy;
use Kadupul\Inventory\Domain\DeviceSelection;
use Kadupul\Inventory\Domain\DeviceState;

test('changed associations invalidate removal confirmation', function (): void {
    $device = new DeviceState(7, 'Router', 'router.invalid', true, 0, 1, 0);
    $before = new DeviceRemoval($device, [11], [12]);
    $before->assertRevision($before->revision());
    foreach ([new DeviceRemoval($device, [11, 13], [12]), new DeviceRemoval($device, [11], [12, 13]), new DeviceRemoval($device, [], [12])] as $changed) {
        try {
            $changed->assertRevision($before->revision());
            $this->fail('Changed associations accepted');
        } catch (DeviceEditConflict) {
            expect($changed->revision())->not->toBe($before->revision());
        }
    }
});

test('authorized commands preserve policy and all expected revisions', function (): void {
    foreach (DeviceRemovalPolicy::cases() as $policy) {
        $access = $this->createMock(ConsoleAccess::class);
        $access->method('consoleActor')->willReturn(new Actor(42, 'operator'));
        $access->method('canManageDevices')->willReturn(true);
        $states = [new DeviceRemoval(new DeviceState(7, 'Router', 'router.invalid', true, 0, 1, 0), [11], [12])];
        $selection = new DeviceSelection([7 => $states[0]->revision()]);
        $port = $this->createMock(DeviceRemovals::class);
        $port->expects($this->once())->method('findVisible')->with(42, [7])->willReturn($states);
        $port->expects($this->once())->method('remove')->with(42, $selection, $policy);
        expect((new PrepareDeviceRemoval($access, $port))(['7']))->toBe($states);
        (new RemoveDevices($access, $port))($selection, $policy);
    }
});

test('authorization precedes all reads and writes', function (): void {
    foreach ([null, new Actor(42, 'operator')] as $actor) {
        $access = $this->createMock(ConsoleAccess::class);
        $access->method('consoleActor')->willReturn($actor);
        $access->method('canManageDevices')->willReturn(false);
        $port = $this->createMock(DeviceRemovals::class);
        $port->expects($this->never())->method('findVisible');
        $port->expects($this->never())->method('remove');
        foreach ([fn() => (new PrepareDeviceRemoval($access, $port))([7]), fn() => (new RemoveDevices($access, $port))(new DeviceSelection([7 => str_repeat('a', 64)]), DeviceRemovalPolicy::Purge)] as $action) {
            expect(fn() => $action())->toThrow(function (InventoryAccessDenied $error) use (&$actor): void {
                expect($error->unauthenticated)->toBe($actor === null);
            }, message: 'Unauthorized removal accepted');
        }
    }
});
