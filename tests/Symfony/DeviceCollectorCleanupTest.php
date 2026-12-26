<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DeviceCollectorCleanup;

use Kadupul\Inventory\Infrastructure\Legacy\DeviceCollectorTransfer;
use PDO;
use RuntimeException;

test('primary and unchanged owners have no cleanup transaction', function (): void {
    $primary = $this->createMock(PDO::class);
    $primary->expects($this->never())->method('beginTransaction');
    $primary->expects($this->never())->method('prepare');
    $primary->expects($this->never())->method('commit');
    (new DeviceCollectorTransfer(new \Kadupul\Platform\Infrastructure\Legacy\NativeReferenceWriteTransactionRunner()))->finish($primary, 42, [], [7 => 1, 8 => 3], 3);
});

test('cleanup never takes over a caller transaction', function (): void {
    $primary = $this->createMock(PDO::class);
    $primary->method('inTransaction')->willReturn(true);
    $primary->expects($this->never())->method('beginTransaction');
    $primary->expects($this->never())->method('rollBack');
    $primary->expects($this->never())->method('commit');
    $this->expectException(RuntimeException::class);
    $this->expectExceptionMessage('Collector cleanup transaction unavailable');
    (new DeviceCollectorTransfer(new \Kadupul\Platform\Infrastructure\Legacy\NativeReferenceWriteTransactionRunner()))->finish($primary, 42, [], [7 => 2], 1);
});

test('rejected transaction cannot read or purge', function (): void {
    $primary = $this->createMock(PDO::class);
    $primary->method('inTransaction')->willReturn(false);
    $primary->expects($this->once())->method('beginTransaction')->willReturn(false);
    $primary->expects($this->never())->method('prepare');
    $this->expectException(RuntimeException::class);
    (new DeviceCollectorTransfer(new \Kadupul\Platform\Infrastructure\Legacy\NativeReferenceWriteTransactionRunner()))->finish($primary, 42, [], [7 => 2], 1);
});
