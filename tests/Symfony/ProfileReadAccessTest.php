<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\ProfileReadAccess;

use Kadupul\Graphing\Application\Port\DataSourceProfileAccess;
use Kadupul\Graphing\Application\Query\DataSourceProfileAccessDenied;
use Kadupul\Graphing\Contract\ProfileReadDenied;
use Kadupul\Graphing\Infrastructure\Persistence\DbalProfileReadAccess;
use Kadupul\IdentityAccess\Contract\Actor;

test('admitted profile policy is delegated without write checks', function (): void {
    $policy = $this->createMock(DataSourceProfileAccess::class);
    $policy->expects($this->once())->method('authorize')->willReturn(new Actor(42, 'operator'));
    $policy->expects($this->never())->method('assertCurrent');
    expect((new DbalProfileReadAccess($policy))->authorize())->toBeNull();
});

test('denials preserve the authentication outcome', function (): void {
    foreach ([false, true] as $anonymous) {
        $policy = $this->createMock(DataSourceProfileAccess::class);
        $policy->method('authorize')->willThrowException(new DataSourceProfileAccessDenied($anonymous));
        expect(fn() => (new DbalProfileReadAccess($policy))->authorize())->toThrow(function (ProfileReadDenied $error) use (&$anonymous): void {
            expect($error->unauthenticated)->toBe($anonymous);
        }, message: 'Profile denial was swallowed');
    }
});

test('backend failure is not converted to an access decision', function (): void {
    $policy = $this->createMock(DataSourceProfileAccess::class);
    $failure = new \RuntimeException('unavailable');
    $policy->method('authorize')->willThrowException($failure);
    expect(fn() => (new DbalProfileReadAccess($policy))->authorize())->toThrow(function (\RuntimeException $error) use (&$failure): void {
        expect($error)->toBe($failure);
    }, message: 'Backend failure was swallowed');
});
