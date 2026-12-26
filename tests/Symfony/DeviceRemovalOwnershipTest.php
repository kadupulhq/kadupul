<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DeviceRemovalOwnership;

use Kadupul\Inventory\Infrastructure\Legacy\DeviceRemovalDependencies;

test('remaining parents must match captured owner', function (array $graphs, array $data, bool $accepted): void {
    $db = $this->createMock(\PDO::class);
    $db->method('inTransaction')->willReturn(true);
    $db->expects($this->exactly($graphs !== [] && $graphs[0] !== 7 ? 1 : 2))->method('prepare')->willReturnCallback(function (string $sql) use ($graphs, $data): \PDOStatement {
        expect($sql)->toEndWith(' FOR UPDATE');
        $graph = str_contains($sql, 'graph_local');
        $statement = $this->createMock(\PDOStatement::class);
        $statement->expects($this->once())->method('execute')->with($graph ? [11] : [12])->willReturn(true);
        $statement->method('fetchAll')->willReturn($graph ? $graphs : $data);
        $statement->method('errorCode')->willReturn('00000');
        return $statement;
    });
    expect(DeviceRemovalDependencies::ownsRemaining($db, [7 => ['graphs' => [11], 'data_sources' => [12]]]))->toBe($accepted);
})->with('owners');

dataset('owners', function (): iterable {
    yield 'unchanged parents' => [[7], [7], true];
    yield 'already deleted parents' => [[], [], true];
    yield 'graph reassigned by hook' => [[99], [7], false];
    yield 'data reassigned by hook' => [[7], [99], false];
});

test('requires transaction', function (): void {
    $db = $this->createMock(\PDO::class);
    $db->method('inTransaction')->willReturn(false);
    $this->expectException(\LogicException::class);
    DeviceRemovalDependencies::ownsRemaining($db, []);
});
