<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DeviceState;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Inventory\Application\Command\SetDevicesEnabled;
use Kadupul\Inventory\Application\Port\DeviceStates;
use Kadupul\Inventory\Application\Query\InventoryAccessDenied;
use Kadupul\Inventory\Application\Query\PrepareDeviceStateChange;
use Kadupul\Inventory\Domain\DeviceEditConflict;
use Kadupul\Inventory\Domain\DeviceSelection;
use Kadupul\Inventory\Domain\DeviceState;

test('selection rejects ambiguous or unbounded identifiers', function (): void {
    foreach ([[], range(1, 101), [1, '1'], [0], [-1], ['01'], [true], [1.5], ['1e1'], [16777216], [[]], [2 => 1], ['id' => 1]] as $ids) {
        try {
            DeviceSelection::validateIds($ids);
            $this->fail('Invalid selection accepted');
        } catch (\InvalidArgumentException) {
            expect(true)->toBeTrue();
        }
    }
    expect(DeviceSelection::validateIds(['16777215', '3', 1]))->toBe([1, 3, 16777215])
        ->and(DeviceSelection::validateIds(range(1, 100)))->toHaveCount(100);
    $selection = new DeviceSelection([3 => str_repeat('b', 64), 1 => str_repeat('a', 64)]);
    expect(array_keys($selection->revisions))->toBe([1, 3]);
    foreach (['', str_repeat('A', 64), str_repeat('a', 63), null, []] as $revision) {
        try {
            new DeviceSelection([1 => $revision]);
            $this->fail('Invalid revision accepted');
        } catch (\InvalidArgumentException) {
            expect(true)->toBeTrue();
        }
    }
});

test('every displayed identity and assignment change invalidates confirmation', function (): void {
    $values = [7, 'Router', 'router.invalid', true, 2, 1, 4];
    $before = new DeviceState(...$values);
    $before->assertRevision($before->revision());
    foreach ([8, 'Renamed', 'new.invalid', false, 3, 2, 5] as $index => $replacement) {
        $changed = new DeviceState(...array_replace($values, [$index => $replacement]));
        try {
            $changed->assertRevision($before->revision());
            $this->fail('Stale confirmation accepted');
        } catch (DeviceEditConflict) {
            expect($changed->revision())->not->toBe($before->revision());
        }
    }
});

test('authorized queries normalize selection and commands preserve expected revisions', function (): void {
    $access = $this->createMock(ConsoleAccess::class);
    $access->method('consoleActor')->willReturn(new Actor(42, 'operator'));
    $access->method('canManageDevices')->willReturn(true);
    $states = [new DeviceState(7, 'Router', 'router.invalid', true, 0, 1, 0)];
    $selection = new DeviceSelection([7 => $states[0]->revision()]);
    $port = $this->createMock(DeviceStates::class);
    $port->expects($this->once())->method('findVisible')->with(42, [7])->willReturn($states);
    $port->expects($this->once())->method('setEnabled')->with(42, $selection, false);
    expect((new PrepareDeviceStateChange($access, $port))(['7']))->toBe($states);
    (new SetDevicesEnabled($access, $port))($selection, false);
});

test('authorization precedes reads and writes', function (): void {
    foreach ([null, new Actor(42, 'operator')] as $actor) {
        $access = $this->createMock(ConsoleAccess::class);
        $access->method('consoleActor')->willReturn($actor);
        $access->method('canManageDevices')->willReturn(false);
        $port = $this->createMock(DeviceStates::class);
        $port->expects($this->never())->method('findVisible');
        $port->expects($this->never())->method('setEnabled');
        foreach ([fn() => (new PrepareDeviceStateChange($access, $port))([]), fn() => (new SetDevicesEnabled($access, $port))(new DeviceSelection([7 => str_repeat('a', 64)]), false)] as $action) {
            expect(fn() => $action())->toThrow(function (InventoryAccessDenied $error) use (&$actor): void {
                expect($error->unauthenticated)->toBe($actor === null);
            }, message: 'Unauthorized action accepted');
        }
    }
});
