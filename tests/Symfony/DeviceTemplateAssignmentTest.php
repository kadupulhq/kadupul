<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DeviceTemplateAssignment;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Inventory\Application\Command\AssignDeviceTemplate;
use Kadupul\Inventory\Application\Port\DeviceTemplateAssignments;
use Kadupul\Inventory\Application\Query\InventoryAccessDenied;
use Kadupul\Inventory\Application\Query\PrepareDeviceTemplateAssignment;
use Kadupul\Inventory\Domain\DeviceEditConflict;
use Kadupul\Inventory\Domain\DeviceTemplateAssignment;

test('stale and invalid assignments do not mutate', function (): void {
    $device = new DeviceTemplateAssignment(7, 'Router', 1, 1);
    foreach ([-1, 16777216] as $invalid) {
        try {
            $device->assign($invalid, $device->revision());
            $this->fail('Invalid template accepted');
        } catch (\InvalidArgumentException) {
            expect($device->templateId())->toBe(1);
        }
    }
    $revision = $device->revision();
    $device->assign(0, $revision);
    expect($device->templateId())->toBe(0)
        ->and($device->revision())->not->toBe($revision);
    $this->expectException(DeviceEditConflict::class);
    $device->assign(2, $revision);
});

test('collector changes invalidate assignment confirmation', function (): void {
    $before = new DeviceTemplateAssignment(7, 'Router', 1, 1);
    $moved = new DeviceTemplateAssignment(7, 'Router', 1, 2);
    $this->expectException(DeviceEditConflict::class);
    $moved->assign(2, $before->revision());
});

test('authorized command uses visible aggregate and expected revision', function (): void {
    $access = $this->createMock(ConsoleAccess::class);
    $access->method('consoleActor')->willReturn(new Actor(42, 'operator'));
    $access->method('canManageDevices')->willReturn(true);
    $device = new DeviceTemplateAssignment(7, 'Router', 1, 1);
    $revision = $device->revision();
    $port = $this->createMock(DeviceTemplateAssignments::class);
    $port->expects($this->once())->method('findVisible')->with(42, 7)->willReturn($device);
    $port->expects($this->once())->method('save')->with(42, $this->callback(fn($value) => $value->templateId() === 2), $revision);
    (new AssignDeviceTemplate($access, $port))(7, 2, $revision);
});

test('denied commands and queries do not read or write', function (): void {
    foreach ([null, new Actor(42, 'operator')] as $actor) {
        $access = $this->createMock(ConsoleAccess::class);
        $access->method('consoleActor')->willReturn($actor);
        $access->method('canManageDevices')->willReturn(false);
        $port = $this->createMock(DeviceTemplateAssignments::class);
        $port->expects($this->never())->method('findVisible');
        $port->expects($this->never())->method('templates');
        $port->expects($this->never())->method('save');
        foreach ([fn() => (new AssignDeviceTemplate($access, $port))(7, 2, ''), fn() => (new PrepareDeviceTemplateAssignment($access, $port))(7)] as $action) {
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
    $port = $this->createMock(DeviceTemplateAssignments::class);
    $port->method('findVisible')->willReturn(null);
    $port->expects($this->never())->method('templates');
    $port->expects($this->never())->method('save');
    expect((new PrepareDeviceTemplateAssignment($access, $port))(7))->toBe(['device' => null, 'templates' => []]);
    $this->expectException(InventoryAccessDenied::class);
    (new AssignDeviceTemplate($access, $port))(7, 2, '');
});
