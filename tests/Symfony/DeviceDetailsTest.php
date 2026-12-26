<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DeviceDetails;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Inventory\Application\Port\DeviceDetailsReader;
use Kadupul\Inventory\Application\Query\FindDeviceDetails;
use Kadupul\Inventory\Application\Query\InventoryAccessDenied;
use Kadupul\Inventory\Application\ReadModel\DeviceDetails;
use Kadupul\Inventory\Application\ReadModel\DeviceSummary;

test('unauthorized actors cannot read details', function (?Actor $actor): void {
    $access = $this->createMock(ConsoleAccess::class);
    $access->method('consoleActor')->willReturn($actor);
    $access->method('canManageDevices')->willReturn(false);
    $reader = $this->createMock(DeviceDetailsReader::class);
    $reader->expects($this->never())->method('findVisible');
    $this->expectException(InventoryAccessDenied::class);
    (new FindDeviceDetails($access, $reader))(12);
})->with('denied actors');

dataset('denied actors', function (): iterable {
    yield [null];
    yield [new Actor(42, 'operator')];
});

test('read is scoped to current actor', function (?DeviceDetails $details): void {
    $access = $this->createMock(ConsoleAccess::class);
    $actor = new Actor(42, 'operator');
    $access->method('consoleActor')->willReturn($actor);
    $access->expects($this->once())->method('canManageDevices')->with($actor)->willReturn(true);
    $reader = $this->createMock(DeviceDetailsReader::class);
    $reader->expects($this->once())->method('findVisible')->with(42, 12)->willReturn($details);
    expect((new FindDeviceDetails($access, $reader))(12))->toBe($details);
})->with('details');

dataset('details', function (): iterable {
    yield [null];
    yield [new DeviceDetails(new DeviceSummary(12, 'Router', 'router.invalid', false, 'Up', 'West', 'asset-1'), 'Notes', 1, 'HQ')];
});
