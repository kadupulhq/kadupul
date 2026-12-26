<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\DeviceUnreadableResult;

use Kadupul\Inventory\Infrastructure\Legacy\ConfirmedRows;
use Kadupul\Inventory\Infrastructure\Legacy\DeviceWriteAuthorization;
use Kadupul\Inventory\Infrastructure\Legacy\LegacyDeviceCollectorAssignments;
use Kadupul\Inventory\Infrastructure\Legacy\LegacyDeviceTemplateAssignments;
use Kadupul\Inventory\Infrastructure\Legacy\LegacyDeviceVisibility;
use Kadupul\Platform\Contract\DatabaseConnection;

// A connection in silent mode answers false where it would otherwise throw.

test('a fetched value that is not a row is refused', function (): void {
    expect(ConfirmedRows::confirm([['id' => 1]], 'Read could not be confirmed.'))->toBe([['id' => 1]]);
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('Read could not be confirmed.');
    ConfirmedRows::confirm([['id' => 1], false], 'Read could not be confirmed.');
});

test('unreadable grants do not allow the write', function (): void {
    $pdo = $this->createMock(\PDO::class);
    $pdo->method('query')->willReturn(false);
    $pdo->expects($this->never())->method('prepare');

    expect((new DeviceWriteAuthorization())->allows($pdo, 7))->toBeFalse();
});

test('unreadable choice lists are empty', function (): void {
    $pdo = $this->createMock(\PDO::class);
    $pdo->method('query')->willReturn(false);
    $database = database($pdo);
    $visibility = new LegacyDeviceVisibility($database);

    expect((new LegacyDeviceCollectorAssignments($database, $visibility, __DIR__))->collectors())->toBe([])
        ->and((new LegacyDeviceTemplateAssignments($database, $visibility, __DIR__))->templates())->toBe([]);
});

test('unreadable exceptions never widen a write condition', function (): void {
    $mode = $this->createMock(\PDOStatement::class);
    $mode->method('fetchColumn')->willReturn('1');
    $policy = $this->createMock(\PDOStatement::class);
    $policy->method('execute')->willReturn(true);
    $policy->method('fetchAll')->willReturn([['id' => 7, 'kind' => 'user', 'policy_graphs' => 1, 'policy_hosts' => 1, 'policy_graph_templates' => 1]]);
    $pdo = $this->createMock(\PDO::class);
    $pdo->method('inTransaction')->willReturn(true);
    $pdo->method('query')->willReturnCallback(static fn(string $sql): \PDOStatement|false => str_contains($sql, 'graph_auth_method') ? $mode : false);
    $pdo->method('prepare')->willReturn($policy);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('Visibility exceptions unavailable.');
    (new LegacyDeviceVisibility(database($pdo)))->predicate(7, true);
});

function database(\PDO $pdo): DatabaseConnection
{
    $database = test()->createMock(DatabaseConnection::class);
    $database->method('get')->willReturn($pdo);

    return $database;
}
