<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\SiteCatalog;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Inventory\Application\Port\SiteCatalog;
use Kadupul\Inventory\Application\Query\InventoryAccessDenied;
use Kadupul\Inventory\Application\Query\ListSites;
use Kadupul\Inventory\Application\ReadModel\SitePage;
use Kadupul\Inventory\Domain\SiteListCriteria;
use Kadupul\Inventory\Infrastructure\Symfony\SiteListParameters;

test('denial prevents catalog access', function (?Actor $actor): void {
    $access = $this->createMock(ConsoleAccess::class);
    $access->method('consoleActor')->willReturn($actor);
    $access->method('canManageDevices')->willReturn(false);
    $catalog = $this->createMock(SiteCatalog::class);
    $catalog->expects($this->never())->method('listFor');
    $this->expectException(InventoryAccessDenied::class);
    (new ListSites($access, $catalog))(new SiteListCriteria());
})->with('denied actors');

dataset('denied actors', function (): iterable {
    yield [null];
    yield [new Actor(42, 'viewer')];
});

test('device counts use current actor and validated criteria', function (): void {
    $access = $this->createMock(ConsoleAccess::class);
    $actor = new Actor(42, 'operator');
    $access->method('consoleActor')->willReturn($actor);
    $access->expects($this->once())->method('canManageDevices')->with($actor)->willReturn(true);
    $catalog = $this->createMock(SiteCatalog::class);
    $criteria = new SiteListCriteria(' Tokyo ', 2, 50, 'desc');
    $page = new SitePage([], false);
    $catalog->expects($this->once())->method('listFor')->with(42, $criteria)->willReturn($page);
    expect((new ListSites($access, $catalog))($criteria))->toBe($page)
        ->and($criteria->search)->toBe('Tokyo')
        ->and($criteria->offset())->toBe(50)
        ->and(SiteListParameters::parse(['q' => ' Tokyo ', 'page' => '2', 'size' => '50', 'direction' => 'desc']))->toEqual($criteria)
        ->and(SiteListParameters::encode($criteria))->toBe(['q' => 'Tokyo', 'page' => 2, 'size' => 50, 'direction' => 'desc']);
});

test('domain bounds apply outside http', function (array $arguments): void {
    $this->expectException(\InvalidArgumentException::class);
    new SiteListCriteria(...$arguments);
})->with('invalid criteria');

dataset('invalid criteria', function (): iterable {
    yield 'long filter' => [ [str_repeat('x', 201)] ];
    yield 'invalid UTF-8' => [ ["\xff"] ];
    yield 'NUL byte' => [ ["a\0b"] ];
    yield 'zero page' => [ ['', 0] ];
    yield 'page limit' => [ ['', 100001] ];
    yield 'page size' => [ ['', 1, 26] ];
    yield 'sort order' => [ ['', 1, 25, 'invalid'] ];
});

test('http rejects malformed parameters', function (array $query): void {
    $this->expectException(\InvalidArgumentException::class);
    SiteListParameters::parse($query);
})->with('invalid parameters');

dataset('invalid parameters', function (): iterable {
    foreach (['q', 'page', 'size', 'direction'] as $key) {
        yield [[$key => ['bad']]];
    }
    yield [['page' => '-1']];
    yield [['page' => '1000000']];
    yield [['size' => '1000']];
    yield [['size' => '2.5']];
});
