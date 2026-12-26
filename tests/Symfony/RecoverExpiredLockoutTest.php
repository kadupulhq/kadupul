<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

namespace Kadupul\Tests\RecoverExpiredLockout;

use Kadupul\IdentityAccess\Application\Command\RecoverExpiredLockout;
use Kadupul\IdentityAccess\Application\Port\AccountLockoutRecovery;
use Kadupul\IdentityAccess\Application\Port\AccountLockoutStatus;
use Kadupul\IdentityAccess\Application\Port\Clock;

test('expired lockout clears only after the strict boundary', function (): void {
    $status = $this->createMock(AccountLockoutStatus::class);
    $status->method('failureLimit')->willReturn(3);
    $recovery = $this->createMock(AccountLockoutRecovery::class);
    $recovery->expects(test()->atLeastOnce())->method('find')->with('alice', 0)->willReturn(['lastfail' => 100, 'failed_attempts' => 3]);
    $recovery->method('unlockMinutes')->willReturn(1);
    $recovery->expects($this->once())->method('recordCheck')->with('alice', 61, 60);
    $recovery->expects($this->once())->method('clear')->with('alice', 0, 100, 3);
    $clock = new class implements Clock {
        public function now(): \DateTimeImmutable
        {
            return new \DateTimeImmutable('@161');
        }
    };

    (new RecoverExpiredLockout($status, $recovery, $clock))('alice', 0);
});

test('disabled failure policy does not read or mutate account', function (): void {
    $status = $this->createMock(AccountLockoutStatus::class);
    $status->method('failureLimit')->willReturn(0);
    $recovery = $this->createMock(AccountLockoutRecovery::class);
    $recovery->expects($this->never())->method('find');
    $recovery->expects($this->never())->method('clear');
    $clock = $this->createMock(Clock::class);
    $clock->expects($this->never())->method('now');

    (new RecoverExpiredLockout($status, $recovery, $clock))('alice', 0);
});
