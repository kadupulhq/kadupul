<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\FunctionReadAccess;

use Kadupul\GraphDefinition\Application\Port\CdefAccess;
use Kadupul\GraphDefinition\Application\Query\CdefAccessDenied;
use Kadupul\GraphDefinition\Contract\FunctionReadDenied;
use Kadupul\GraphDefinition\Infrastructure\Persistence\DbalFunctionReadAccess;
use Kadupul\IdentityAccess\Contract\Actor;

test('admitted function policy is delegated without write checks', function (): void {
    $policy = $this->createMock(CdefAccess::class);
    $policy->expects($this->once())->method('authorize')->willReturn(new Actor(42, 'operator'));
    $policy->expects($this->never())->method('assertCurrent');
    expect((new DbalFunctionReadAccess($policy))->authorize())->toBeNull();
});

test('denials preserve the authentication outcome', function (): void {
    foreach ([false, true] as $anonymous) {
        $policy = $this->createMock(CdefAccess::class);
        $policy->method('authorize')->willThrowException(new CdefAccessDenied($anonymous));
        expect(fn() => (new DbalFunctionReadAccess($policy))->authorize())->toThrow(function (FunctionReadDenied $error) use (&$anonymous): void {
            expect($error->unauthenticated)->toBe($anonymous);
        }, message: 'Function denial was swallowed');
    }
});

test('backend failure is not converted to an access decision', function (): void {
    $policy = $this->createMock(CdefAccess::class);
    $failure = new \RuntimeException('unavailable');
    $policy->method('authorize')->willThrowException($failure);
    expect(fn() => (new DbalFunctionReadAccess($policy))->authorize())->toThrow(function (\RuntimeException $error) use (&$failure): void {
        expect($error)->toBe($failure);
    }, message: 'Backend failure was swallowed');
});
