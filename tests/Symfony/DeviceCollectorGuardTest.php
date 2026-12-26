<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DeviceCollectorGuard;

use Kadupul\Inventory\Infrastructure\Legacy\DeviceCollectorGuard;
use PDO;
use PDOStatement;

test('transaction setup verifies maria db current read semantics and leaves mysql alone', function (): void {
    foreach ([false, ['Variable_name' => 'innodb_snapshot_isolation', 'Value' => 'ON']] as $initial) {
        $db = $this->createMock(PDO::class);
        $db->method('inTransaction')->willReturn(false);
        $first = $this->createMock(PDOStatement::class);
        $first->method('fetch')->willReturn($initial);
        $first->method('errorCode')->willReturn('00000');
        $second = $this->createMock(PDOStatement::class);
        $second->method('fetch')->willReturn(['Value' => 'OFF']);
        $second->method('errorCode')->willReturn('00000');
        $db->expects($this->exactly($initial === false ? 1 : 2))->method('query')->with("SHOW SESSION VARIABLES LIKE 'innodb_snapshot_isolation'")->willReturnOnConsecutiveCalls($first, $second);
        $db->expects($initial === false ? $this->never() : $this->once())->method('exec')->with('SET SESSION innodb_snapshot_isolation = OFF')->willReturn(0);
        DeviceCollectorGuard::prepareTransaction($db);
    }
});

test('transaction setup rejects active transaction and unconfirmed configuration', function (): void {
    foreach (['active', 'query', 'fetch-error', 'set', 'verify'] as $failure) {
        $db = $this->createMock(PDO::class);
        $db->method('inTransaction')->willReturn($failure === 'active');
        $first = $this->createMock(PDOStatement::class);
        $first->method('fetch')->willReturn(['Value' => 'ON']);
        $first->method('errorCode')->willReturn($failure === 'fetch-error' ? 'HY000' : '00000');
        $second = $this->createMock(PDOStatement::class);
        $second->method('fetch')->willReturn(['Value' => 'ON']);
        $second->method('errorCode')->willReturn('00000');
        $db->method('query')->willReturnOnConsecutiveCalls($failure === 'query' ? false : $first, $second);
        $db->method('exec')->willReturn($failure === 'set' ? false : 0);
        try {
            DeviceCollectorGuard::prepareTransaction($db);
            $this->fail('Unconfirmed transaction configuration accepted');
        } catch (\LogicException|\RuntimeException) {
            $this->addToAssertionCount(1);
        }
    }
});

function statement(array|false $row): PDOStatement
{
    $query = test()->createMock(PDOStatement::class);
    $query->expects(test()->atLeastOnce())->method('execute')->with([3])->willReturn(true);
    $query->expects(test()->atLeastOnce())->method('fetch')->with(PDO::FETCH_ASSOC)->willReturn($row);
    $query->method('errorCode')->willReturn('00000');
    return $query;
}

test('heartbeat progress is accepted and final read locks current configuration', function (): void {
    $db = $this->createMock(PDO::class);
    $db->method('inTransaction')->willReturn(true);
    $calls = [];
    $row = ['id' => 3, 'disabled' => '', 'dbhost' => 'collector.invalid', 'heartbeat_age' => 10];
    $statements = [statement($row), statement(array_replace($row, ['heartbeat_age' => 0]))];
    $db->method('prepare')->willReturnCallback(static function (string $sql) use (&$calls, &$statements): PDOStatement {
        $calls[] = $sql;
        return array_shift($statements);
    });
    $guard = DeviceCollectorGuard::capture($db, 3, 600);
    $guard->assertCurrent();
    expect($calls[0])->not->toContain('FOR UPDATE')
        ->and($calls[1])->toContain('FOR UPDATE');
});

test('current metadata removal disablement and lost heartbeat are rejected', function (): void {
    $row = ['id' => 3, 'disabled' => '', 'dbhost' => 'collector.invalid', 'heartbeat_age' => 0];
    foreach ([false, array_replace($row, ['disabled' => 'on']), array_replace($row, ['heartbeat_age' => 600]), array_replace($row, ['dbhost' => 'changed.invalid'])] as $after) {
        $db = $this->createMock(PDO::class);
        $db->method('inTransaction')->willReturn(true);
        $db->method('prepare')->willReturnOnConsecutiveCalls(statement($row), statement($after));
        $guard = DeviceCollectorGuard::capture($db, 3, 600);
        expect(fn() => $guard->assertCurrent())->toThrow(function (\RuntimeException $error): void {
            expect($error->getMessage())->not->toContain('changed.invalid');
        }, message: 'Changed or unavailable collector was accepted');
    }
});

test('unconfirmed driver reads cannot establish a collector snapshot', function (): void {
    foreach (['prepare', 'execute', 'fetch', 'late-error'] as $stage) {
        $db = $this->createMock(PDO::class);
        $db->method('inTransaction')->willReturn(true);
        $query = $this->createMock(PDOStatement::class);
        $query->method('execute')->willReturn($stage !== 'execute');
        $query->method('fetch')->willReturn($stage === 'fetch' ? false : ['disabled' => '', 'heartbeat_age' => 0]);
        $query->method('errorCode')->willReturn($stage === 'late-error' ? 'HY000' : '00000');
        $db->method('prepare')->willReturn($stage === 'prepare' ? false : $query);
        expect(fn() => DeviceCollectorGuard::capture($db, 3))->toThrow(\RuntimeException::class, message: 'Unconfirmed collector read succeeded');
    }
});

test('capture requires the existing worker transaction', function (): void {
    $db = $this->createMock(PDO::class);
    $db->method('inTransaction')->willReturn(false);
    $db->expects($this->never())->method('prepare');
    $this->expectException(\LogicException::class);
    DeviceCollectorGuard::capture($db, 3);
});
