<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\IsAccountLocked;

use Kadupul\IdentityAccess\Application\Port\AccountLockoutStatus;
use Kadupul\IdentityAccess\Application\Query\IsAccountLocked;

dataset('decisions', function (): iterable {
    yield 'disabled' => [0, true, false];
    yield 'negative disabled' => [-1, true, false];
    yield 'locked' => [3, true, true];
    yield 'unlocked or absent' => [3, false, false];
});

test('disabled policy skips lookup and enabled policy uses exact identity', function (int $limit, bool $persistedLock, bool $expected): void {
    $status = $this->createMock(AccountLockoutStatus::class);
    $status->expects($this->once())->method('failureLimit')->willReturn($limit);
    $status->expects($limit > 0 ? $this->once() : $this->never())
        ->method('hasLockedEnabledAccount')->with('alice', '1003')->willReturn($persistedLock);
    expect((new IsAccountLocked($status))('alice', '1003'))->toBe($expected);
})->with('decisions');

test('reused query reads current policy and account state on every invocation', function (): void {
    $status = $this->createMock(AccountLockoutStatus::class);
    $status->expects($this->exactly(3))->method('failureLimit')->willReturnOnConsecutiveCalls(3, 3, 0);
    $status->expects($this->exactly(2))->method('hasLockedEnabledAccount')->with('alice', 0)->willReturnOnConsecutiveCalls(false, true);
    $query = new IsAccountLocked($status);
    expect($query('alice', 0))->toBeFalse()
        ->and($query('alice', 0))->toBeTrue()
        ->and($query('alice', 0))->toBeFalse();
});

test('lookup exception cannot become an unlocked result', function (): void {
    $status = $this->createMock(AccountLockoutStatus::class);
    $status->method('failureLimit')->willReturn(3);
    $failure = new \RuntimeException('lookup unavailable');
    $status->method('hasLockedEnabledAccount')->willThrowException($failure);
    $this->expectExceptionObject($failure);
    (new IsAccountLocked($status))('alice', 0);
});

test('unavailable policy never performs lookup', function (): void {
    $status = $this->createMock(AccountLockoutStatus::class);
    $failure = new \RuntimeException('settings unavailable');
    $status->method('failureLimit')->willThrowException($failure);
    $status->expects($this->never())->method('hasLockedEnabledAccount');
    $this->expectExceptionObject($failure);
    (new IsAccountLocked($status))('alice', 0);
});
