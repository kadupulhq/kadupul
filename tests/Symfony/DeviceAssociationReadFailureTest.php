<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DeviceAssociationReadFailure;

use Kadupul\Inventory\Infrastructure\Legacy\DeviceAssociationRecords;

test('failed reads never produce an empty snapshot or catalog', function (string $kind, bool $catalog, string $failure): void {
    $statement = $this->createMock(\PDOStatement::class);
    $statement->method('execute')->willReturn($failure !== 'execute');
    if ($failure === 'fetch') {
        $statement->method('fetchAll')->willThrowException(new \PDOException('Fixture fetch failed'));
    } else {
        $statement->expects($this->never())->method('fetchAll');
    }
    $db = $this->createMock(\PDO::class);
    $db->method('prepare')->willReturn($failure === 'prepare' ? false : $statement);
    $this->expectException(\RuntimeException::class);
    $records = new DeviceAssociationRecords();
    if ($catalog) {
        $records->available($db, $kind);
    } else {
        $records->snapshot($db, ['id' => 7], $kind);
    }
})->with('failures');

dataset('failures', function (): iterable {
    foreach (['graph', 'query'] as $kind) {
        foreach ([false, true] as $catalog) {
            foreach (['prepare', 'execute', 'fetch'] as $failure) {
                yield [$kind, $catalog, $failure];
            }
        }
    }
});

test('read failures never become empty snapshots', function (string $kind, string $failure): void {
    $db = $this->createMock(\PDO::class);
    $statement = $this->createMock(\PDOStatement::class);
    $db->expects($this->once())->method('prepare')->willReturn($failure === 'prepare' ? false : $statement);
    if ($failure !== 'prepare') {
        $statement->expects($this->once())->method('execute')->with([7])->willReturn($failure !== 'execute');
        if ($failure !== 'execute') {
            $statement->expects($this->once())->method('fetchAll')->willReturn([]);
            $statement->method('errorCode')->willReturn('HY000');
        } else {
            $statement->expects($this->never())->method('fetchAll');
        }
    }
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('Association snapshot unavailable');
    (new DeviceAssociationRecords())->snapshot($db, ['id' => 7], $kind);
})->with('snapshot failures');

dataset('snapshot failures', function (): iterable {
    foreach (['query', 'graph'] as $kind) {
        foreach (['prepare', 'execute', 'fetch'] as $failure) {
            yield "$kind $failure" => [$kind, $failure];
        }
    }
});

test('successful empty reads remain valid', function (): void {
    $db = new \PDO('sqlite::memory:');
    $db->exec('CREATE TABLE host_snmp_query (host_id INTEGER, snmp_query_id INTEGER, reindex_method INTEGER); CREATE TABLE snmp_query (id INTEGER, name TEXT); CREATE TABLE host_graph (host_id INTEGER, graph_template_id INTEGER); CREATE TABLE graph_templates (id INTEGER, name TEXT)');
    $row = ['id' => 7, 'description' => 'fixture', 'site_id' => 0, 'poller_id' => 1, 'host_template_id' => 0, 'snmp_version' => 2];
    foreach (['query', 'graph'] as $kind) {
        $snapshot = (new DeviceAssociationRecords())->snapshot($db, $row, $kind);
        expect($snapshot->id)->toBe(7);
    }
});
