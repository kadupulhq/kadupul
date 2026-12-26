<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\RecordLocalLoginFailure;

use Kadupul\IdentityAccess\Application\Command\RecordLocalLoginFailure;
use Kadupul\IdentityAccess\Application\Port\AccountLockoutFailure;
use Kadupul\IdentityAccess\Application\Port\AccountLockoutStatus;

test('disabled policy skips persistence', function (): void {
    $status = $this->createMock(AccountLockoutStatus::class);
    $status->expects($this->once())->method('failureLimit')->willReturn(0);
    $failure = $this->createMock(AccountLockoutFailure::class);
    $failure->expects($this->never())->method('find');

    expect((new RecordLocalLoginFailure($status, $failure))('alice', 0, 123, '192.0.2.1'))->toBeNull();
});

test('unknown account has no counter or audit mutation', function (): void {
    $status = $this->createMock(AccountLockoutStatus::class);
    $status->method('failureLimit')->willReturn(3);
    $failure = $this->createMock(AccountLockoutFailure::class);
    $failure->expects($this->once())->method('find')->with('alice', '01')->willReturn(null);
    $failure->expects($this->never())->method('increment');
    $failure->expects($this->never())->method('recordAudit');

    $result = (new RecordLocalLoginFailure($status, $failure))('alice', '01', 123, '192.0.2.1');
    expect($result)->not->toBeNull()
        ->and($result->accountFound)->toBeFalse();
});

test('threshold locks before writing audit and returns locked outcome', function (): void {
    $status = $this->createMock(AccountLockoutStatus::class);
    $status->method('failureLimit')->willReturn(3);
    $events = [];
    $failure = $this->createMock(AccountLockoutFailure::class);
    $failure->expects($this->once())->method('find')->with('alice', 0)->willReturn(['id' => 42, 'enabled' => 'on', 'locked' => '']);
    $failure->expects($this->once())->method('increment')->with('alice', 0, 123)->willReturnCallback(static function () use (&$events): void {
        $events[] = 'increment';
    });
    $failure->expects($this->once())->method('failedAttempts')->with('alice', 0)->willReturnCallback(static function () use (&$events): int {
        $events[] = 'count';
        return 3;
    });
    $failure->expects($this->once())->method('recordProgress')->with('alice', 3, 3)->willReturnCallback(static function () use (&$events): void {
        $events[] = 'progress';
    });
    $failure->expects($this->once())->method('lock')->with('alice', 0)->willReturnCallback(static function () use (&$events): void {
        $events[] = 'lock';
    });
    $failure->expects($this->once())->method('recordAudit')->with('alice', 42, '192.0.2.1')->willReturnCallback(static function () use (&$events): void {
        $events[] = 'audit';
    });

    $result = (new RecordLocalLoginFailure($status, $failure))('alice', 0, 123, '192.0.2.1');
    expect($events)->toBe(['increment', 'count', 'progress', 'lock', 'audit'])
        ->and($result)->not->toBeNull()
        ->and($result->locked)->toBeTrue()
        ->and($result->failedAttempts)->toBe(3);
});

test('disabled account still increments but skips failure audit', function (): void {
    $status = $this->createMock(AccountLockoutStatus::class);
    $status->method('failureLimit')->willReturn(3);
    $failure = $this->createMock(AccountLockoutFailure::class);
    $failure->method('find')->willReturn(['id' => 42, 'enabled' => '', 'locked' => '']);
    $failure->expects($this->once())->method('increment')->with('alice', 0, 123);
    $failure->expects($this->never())->method('failedAttempts');
    $failure->expects($this->never())->method('recordProgress');
    $failure->expects($this->never())->method('recordAudit');

    $result = (new RecordLocalLoginFailure($status, $failure))('alice', 0, 123, '192.0.2.1');
    expect($result)->not->toBeNull()
        ->and($result->disabled)->toBeTrue();
});
