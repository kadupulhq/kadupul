<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

use Kadupul\Inventory\Domain\DeviceListCriteria;
use Kadupul\Inventory\Domain\SiteListCriteria;

test('a window takes any offset and up to 100 rows', function (Closure $window) {
    $criteria = $window(37, 100);

    expect($criteria->offset())->toBe(37)
        ->and($criteria->pageSize)->toBe(100)
        ->and($criteria->search)->toBe('core')
        ->and($window(0, 1)->offset())->toBe(0)
        ->and($window(10_000_000, 1)->offset())->toBe(10_000_000);
})->with([
    'devices' => [fn(int $offset, int $limit) => DeviceListCriteria::window($offset, $limit, ' core ')],
    'sites' => [fn(int $offset, int $limit) => SiteListCriteria::window($offset, $limit, ' core ')],
]);

test('a window outside its bounds is refused', function (string $class, int $offset, int $limit) {
    expect(fn() => $class::window($offset, $limit))->toThrow(InvalidArgumentException::class);
})->with([DeviceListCriteria::class, SiteListCriteria::class])->with([[-1, 25], [10_000_001, 25], [0, 0], [0, 101]]);

test('a device window keeps the device filters', function () {
    $criteria = DeviceListCriteria::window(5, 10, state: 'disabled', status: 'down', siteId: 3);

    expect([$criteria->state, $criteria->status, $criteria->siteId])->toBe(['disabled', 'down', 3])
        ->and(fn() => DeviceListCriteria::window(0, 25, status: 'sideways'))->toThrow(InvalidArgumentException::class);
});

test('a web page still takes only the sizes the page offers', function (string $class) {
    expect(fn() => new $class(pageSize: 10))->toThrow(InvalidArgumentException::class)
        ->and((new $class(page: 3, pageSize: 50))->offset())->toBe(100);
})->with([DeviceListCriteria::class, SiteListCriteria::class]);
