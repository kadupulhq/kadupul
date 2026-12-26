<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DeviceCollectorAssignment;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Inventory\Application\Command\AssignDeviceCollector;
use Kadupul\Inventory\Application\Port\DeviceCollectorAssignments;
use Kadupul\Inventory\Application\Query\InventoryAccessDenied;
use Kadupul\Inventory\Application\Query\PrepareDeviceCollectorAssignment;
use Kadupul\Inventory\Domain\DeviceCollectorAssignment;
use Kadupul\Inventory\Domain\DeviceEditConflict;

test('stale and invalid assignments do not mutate', function (): void {
    $device = new DeviceCollectorAssignment(7, 'Router', 1, 1);
    foreach ([0, -1, 16777216] as $invalid) {
        try {
            $device->assign($invalid, $device->revision());
            $this->fail('Invalid collector accepted');
        } catch (\InvalidArgumentException) {
            expect($device->collectorId())->toBe(1);
        }
    }
    $revision = $device->revision();
    $device->assign(3, $revision);
    expect($device->collectorId())->toBe(3)
        ->and($device->revision())->not->toBe($revision);
    $this->expectException(DeviceEditConflict::class);
    $device->assign(2, $revision);
});

test('template changes invalidate collector confirmation', function (): void {
    $before = new DeviceCollectorAssignment(7, 'Router', 1, 1);
    $moved = new DeviceCollectorAssignment(7, 'Router', 1, 2);
    $this->expectException(DeviceEditConflict::class);
    $moved->assign(2, $before->revision());
});

test('authorized command uses visible aggregate and expected revision', function (): void {
    $access = $this->createMock(ConsoleAccess::class);
    $access->method('consoleActor')->willReturn(new Actor(42, 'operator'));
    $access->method('canManageDevices')->willReturn(true);
    $device = new DeviceCollectorAssignment(7, 'Router', 1, 1);
    $revision = $device->revision();
    $port = $this->createMock(DeviceCollectorAssignments::class);
    $port->expects($this->once())->method('findVisible')->with(42, 7)->willReturn($device);
    $port->expects($this->once())->method('save')->with(42, $this->callback(fn($value) => $value->collectorId() === 2), $revision);
    (new AssignDeviceCollector($access, $port))(7, 2, $revision);
});

test('denied commands and queries do not read or write', function (): void {
    foreach ([null, new Actor(42, 'operator')] as $actor) {
        $access = $this->createMock(ConsoleAccess::class);
        $access->method('consoleActor')->willReturn($actor);
        $access->method('canManageDevices')->willReturn(false);
        $port = $this->createMock(DeviceCollectorAssignments::class);
        $port->expects($this->never())->method('findVisible');
        $port->expects($this->never())->method('collectors');
        $port->expects($this->never())->method('save');
        foreach ([fn() => (new AssignDeviceCollector($access, $port))(7, 2, ''), fn() => (new PrepareDeviceCollectorAssignment($access, $port))(7)] as $action) {
            expect(fn() => $action())->toThrow(function (InventoryAccessDenied $error) use (&$actor): void {
                expect($error->unauthenticated)->toBe($actor === null);
            }, message: 'Denied action accepted');
        }
    }
});

test('missing and hidden devices cannot be written', function (): void {
    $access = $this->createMock(ConsoleAccess::class);
    $access->method('consoleActor')->willReturn(new Actor(42, 'operator'));
    $access->method('canManageDevices')->willReturn(true);
    $port = $this->createMock(DeviceCollectorAssignments::class);
    $port->method('findVisible')->willReturn(null);
    $port->expects($this->never())->method('collectors');
    $port->expects($this->never())->method('save');
    expect((new PrepareDeviceCollectorAssignment($access, $port))(7))->toBe(['device' => null, 'collectors' => []]);
    $this->expectException(InventoryAccessDenied::class);
    (new AssignDeviceCollector($access, $port))(7, 2, '');
});
