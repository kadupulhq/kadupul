<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DevicePlacement;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Inventory\Application\Command\PlaceDevices;
use Kadupul\Inventory\Application\Port\DevicePlacements;
use Kadupul\Inventory\Application\Query\InventoryAccessDenied;
use Kadupul\Inventory\Domain\DevicePlacement;
use Kadupul\Inventory\Domain\DeviceSelection;

test('destination and display settings are bounded', function (): void {
    foreach ([['tree','1:0',0,0], ['tree','1:7',0,0], ['report','7',28,3]] as $args) {
        expect((new DevicePlacement(...$args))->targetId)->toBeGreaterThan(0);
    }
    foreach ([['other','1',0,0], ['tree','1',0,0], ['tree','1:0',1,0], ['report','1',29,1], ['report','1',7,4], ['tree','1:4294967296',0,0], ['report','01',7,1]] as $args) {
        try {
            new DevicePlacement(...$args);
            $this->fail('Invalid placement accepted');
        } catch (\InvalidArgumentException) {
            expect(true)->toBeTrue();
        }
    }
});

test('authorization precedes placement', function (): void {
    foreach ([null, new Actor(42, 'operator')] as $actor) {
        $access = $this->createMock(ConsoleAccess::class);
        $access->method('consoleActor')->willReturn($actor);
        $access->method('canManageDevices')->willReturn(false);
        $port = $this->createMock(DevicePlacements::class);
        $port->expects($this->never())->method('place');
        expect(fn() => (new PlaceDevices($access, $port))(new DeviceSelection([7 => str_repeat('a', 64)]), new DevicePlacement('tree', '1:0')))->toThrow(function (InventoryAccessDenied $error) use (&$actor): void {
            expect($error->unauthenticated)->toBe($actor === null);
        }, message: 'Unauthorized placement accepted');
    }
});
