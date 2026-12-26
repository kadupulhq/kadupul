<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Inventory;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Inventory\Application\Port\DeviceCatalog;
use Kadupul\Inventory\Application\Port\DeviceSites;
use Kadupul\Inventory\Application\Query\InventoryAccessDenied;
use Kadupul\Inventory\Application\Query\ListDevices;
use Kadupul\Inventory\Application\Query\ListDeviceSites;
use Kadupul\Inventory\Application\ReadModel\DevicePage;
use Kadupul\Inventory\Application\ReadModel\DeviceSite;
use Kadupul\Inventory\Domain\DeviceListCriteria;
use Kadupul\Inventory\Domain\DeviceOrder;

test('denial prevents any device query', function (?Actor $actor, bool $permitted): void {
    $access = $this->createMock(ConsoleAccess::class);
    $access->method('consoleActor')->willReturn($actor);
    $access->method('canManageDevices')->willReturn($permitted);
    $catalog = $this->createMock(DeviceCatalog::class);
    $catalog->expects($this->never())->method('visibleTo');
    $this->expectException(InventoryAccessDenied::class);
    (new ListDevices($access, $catalog))(new DeviceListCriteria());
})->with('denied identities');

dataset('denied identities', function (): iterable {
    yield [null, false];
    yield [new Actor(42, 'viewer'), false];
});

test('actor cannot choose another users visibility', function (): void {
    $access = $this->createMock(ConsoleAccess::class);
    $actor = new Actor(42, 'operator');
    $access->method('consoleActor')->willReturn($actor);
    $access->expects($this->once())->method('canManageDevices')->with($actor)->willReturn(true);
    $catalog = $this->createMock(DeviceCatalog::class);
    $criteria = new DeviceListCriteria(' router ', 'enabled', 2, 50, 'down', new DeviceOrder('hostname', 'desc'), 12);
    $page = new DevicePage([], false);
    $catalog->expects($this->once())->method('visibleTo')->with(42, $criteria)->willReturn($page);
    expect((new ListDevices($access, $catalog))($criteria))->toBe($page)
        ->and($criteria->search)->toBe('router')
        ->and($criteria->offset())->toBe(50);
});

test('query bounds are independent of http', function (array $arguments): void {
    $this->expectException(\InvalidArgumentException::class);
    new DeviceListCriteria(...$arguments);
})->with('invalid criteria');

test('denied identity cannot discover sites', function (?Actor $actor, bool $permitted): void {
    $access = $this->createMock(ConsoleAccess::class);
    $access->method('consoleActor')->willReturn($actor);
    $access->method('canManageDevices')->willReturn($permitted);
    $sites = $this->createMock(DeviceSites::class);
    $sites->expects($this->never())->method('visibleTo');
    $this->expectException(InventoryAccessDenied::class);
    (new ListDeviceSites($access, $sites))();
})->with('denied identities');

test('site discovery uses the current actor', function (): void {
    $access = $this->createMock(ConsoleAccess::class);
    $actor = new Actor(42, 'operator');
    $access->method('consoleActor')->willReturn($actor);
    $access->expects($this->once())->method('canManageDevices')->with($actor)->willReturn(true);
    $sites = $this->createMock(DeviceSites::class);
    $result = [new DeviceSite(12, 'West')];
    $sites->expects($this->once())->method('visibleTo')->with(42)->willReturn($result);
    expect((new ListDeviceSites($access, $sites))())->toBe($result);
});

test('ordering rejects sql fragments', function (): void {
    $this->expectException(\InvalidArgumentException::class);
    new DeviceOrder('hostname; DROP TABLE host', 'desc');
});

test('ordering rejects unsupported directions', function (): void {
    $this->expectException(\InvalidArgumentException::class);
    new DeviceOrder('name', 'DESC NULLS FIRST');
});

dataset('invalid criteria', function (): iterable {
    yield [ ['page' => 0] ];
    yield [ ['page' => 100001] ];
    yield [ ['pageSize' => 1000] ];
    yield [ ['state' => 'any SQL'] ];
    yield [ ['status' => 'other'] ];
    yield [ ['status' => '3 OR 1=1'] ];
    yield [ ['siteId' => -1] ];
    yield [ ['siteId' => 4294967296] ];
    yield [ ['search' => str_repeat('x', 201)] ];
});
