<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DeviceRemovalDependencies;

use Kadupul\Inventory\Infrastructure\Legacy\DeviceRemovalDependencies;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;

function database(): PDO
{
    // SQLite exercises the actual joins and filters, not MySQL locking.
    // The HTTP/database integration suite covers production transactions.
    $db = new class ('sqlite::memory:') extends PDO {
        public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
        {
            TestCase::assertStringEndsWith(' FOR UPDATE', $query);
            return parent::query(substr($query, 0, -strlen(' FOR UPDATE')));
        }
    };
    $db->exec('CREATE TABLE graph_templates_item (local_graph_id INTEGER, task_item_id INTEGER)');
    $db->exec('CREATE TABLE data_template_rrd (id INTEGER, local_data_id INTEGER)');
    $db->exec('CREATE TABLE aggregate_graphs (id INTEGER, local_graph_id INTEGER)');
    $db->exec('CREATE TABLE aggregate_graphs_items (aggregate_graph_id INTEGER, local_graph_id INTEGER)');
    return $db;
}

test('dependency ownership', function (string $fixture, bool $exclusive): void {
    $db = database();
    $db->exec('INSERT INTO data_template_rrd VALUES (100, 10), (200, 20)');
    $db->exec($fixture);
    $db->beginTransaction();
    expect(DeviceRemovalDependencies::exclusive($db, [1], [10]))->toBe($exclusive);
    $db->rollBack();
})->with('dependencies');

dataset('dependencies', function (): iterable {
    yield 'owned data' => ['INSERT INTO graph_templates_item VALUES (1, 100)', true];
    yield 'selected graph uses outside data' => ['INSERT INTO graph_templates_item VALUES (1, 200)', false];
    yield 'outside graph uses selected data' => ['INSERT INTO graph_templates_item VALUES (2, 100)', false];
    yield 'unrelated graph and data' => ['INSERT INTO graph_templates_item VALUES (2, 200)', true];
    yield 'selected aggregate output' => ['INSERT INTO aggregate_graphs VALUES (70, 1)', false];
    yield 'selected aggregate member' => ['INSERT INTO aggregate_graphs_items VALUES (70, 1)', false];
    yield 'aggregate id is not graph id' => ['INSERT INTO aggregate_graphs VALUES (1, 2)', true];
    yield 'membership owner id is not graph id' => ['INSERT INTO aggregate_graphs_items VALUES (1, 2)', true];
});

test('dependency check requires active transaction', function (): void {
    $this->expectException(\LogicException::class);
    DeviceRemovalDependencies::exclusive(database(), [1], [10]);
});

test('a failed aggregate query is reported not dereferenced', function (): void {
    // In silent error mode query() returns false, which must not be called on.
    $db = $this->createMock(PDO::class);
    $db->method('inTransaction')->willReturn(true);
    $db->method('query')->willReturnCallback(function (string $sql): PDOStatement|false {
        if (str_contains($sql, 'aggregate_graphs')) {
            return false;
        }
        $statement = $this->createMock(PDOStatement::class);
        $statement->method('fetchAll')->willReturn([]);
        $statement->method('errorCode')->willReturn('00000');
        return $statement;
    });

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('Dependency scope unavailable');
    DeviceRemovalDependencies::exclusive($db, [1], [10]);
});

test('empty selections ignore template rows', function (array $graphs, array $data, bool $outsideReference, bool $expected): void {
    $db = database();
    $db->exec('INSERT INTO data_template_rrd VALUES (100, 0), (200, 10)');
    $db->exec('INSERT INTO graph_templates_item VALUES (0, 100)');
    if ($outsideReference) {
        $db->exec('INSERT INTO graph_templates_item VALUES (2, 200)');
    }
    $db->beginTransaction();
    expect(DeviceRemovalDependencies::exclusive($db, $graphs, $data))->toBe($expected);
    $db->rollBack();
})->with('empty selections');

dataset('empty selections', function (): iterable {
    yield 'no graphs or data' => [[], [], false, true];
    yield 'ungraphed owned data' => [[], [10], false, true];
    yield 'graph without owned data' => [[1], [], false, true];
    yield 'ungraphed selection still protects outside reference' => [[], [10], true, false];
});
