<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DeviceAssociationVerification;

use Kadupul\Inventory\Domain\DeviceAssociationChange;
use Kadupul\Inventory\Domain\DeviceAssociations;
use Kadupul\Inventory\Infrastructure\Legacy\DeviceAssociationWriter;

function database(bool $template, bool $mapping): \PDO
{
    $db = new \PDO('sqlite::memory:');
    $db->exec('CREATE TABLE host (id INTEGER, site_id INTEGER, poller_id INTEGER, host_template_id INTEGER, deleted TEXT)');
    $db->exec("INSERT INTO host VALUES (7, 0, 3, 0, '')");
    $db->exec('CREATE TABLE graph_templates (id INTEGER)');
    $db->exec('CREATE TABLE host_graph (host_id INTEGER, graph_template_id INTEGER)');
    if ($template) {
        $db->exec('INSERT INTO graph_templates VALUES (9)');
    }
    if ($mapping) {
        $db->exec('INSERT INTO host_graph VALUES (7, 9)');
    }
    return $db;
}

test('adds require catalog and removals reject orphan mappings', function (string $operation, bool $template, bool $mapping, bool $remote, bool $accepted): void {
    $tested = database($template, $mapping);
    $primary = $remote ? database(true, $operation === 'add') : $tested;
    if (!$accepted) {
        $this->expectException(\RuntimeException::class);
    }
    (new DeviceAssociationWriter())->verify(
        $primary,
        $remote ? $tested : null,
        new DeviceAssociations(7, 'fixture', 0, 3, 0, []),
        new DeviceAssociationChange('graph', $operation, 9)
    );
    if ($accepted) {
        $this->addToAssertionCount(1);
    }
})->with('outcomes');

test('removal uses caller transactions on both databases', function (): void {
    $primary = database(true, true);
    $remote = database(true, true);
    $primary->beginTransaction();
    $remote->beginTransaction();
    $writer = new DeviceAssociationWriter();
    $device = new DeviceAssociations(7, 'fixture', 0, 3, 0, []);
    $change = new DeviceAssociationChange('graph', 'remove', 9);
    $writer->apply($primary, $remote, $device, $change);
    $writer->verify($primary, $remote, $device, $change);
    foreach ([$primary, $remote] as $db) {
        expect($db->inTransaction())->toBeTrue();
        $db->rollBack();
        expect((int) $db->query('SELECT COUNT(*) FROM host_graph')->fetchColumn())->toBe(1);
    }
});

test('silent read failures cannot confirm query removal', function (string $table, bool $remote): void {
    $valid = database(false, false);
    $valid->exec('CREATE TABLE host_snmp_query (host_id INTEGER, snmp_query_id INTEGER, reindex_method INTEGER); CREATE TABLE host_snmp_cache (host_id INTEGER, snmp_query_id INTEGER); CREATE TABLE poller_reindex (host_id INTEGER, data_query_id INTEGER)');
    $failed = $this->createMock(\PDOStatement::class);
    $failed->method('execute')->willReturn(false);
    $failed->expects($this->never())->method('fetchColumn');
    $db = $this->createMock(\PDO::class);
    $db->method('prepare')->willReturnCallback(static fn(string $sql): \PDOStatement => str_contains($sql, 'FROM ' . $table . ' ') ? $failed : $valid->prepare($sql));
    $this->expectException(\RuntimeException::class);
    (new DeviceAssociationWriter())->verify($remote ? $valid : $db, $remote ? $db : null, new DeviceAssociations(7, 'fixture', 0, 3, 0, []), new DeviceAssociationChange('query', 'remove', 9));
})->with('failed query checks');

dataset('failed query checks', function (): iterable {
    foreach (['host_snmp_query', 'host_snmp_cache', 'poller_reindex'] as $table) {
        foreach ([false, true] as $remote) {
            yield [$table, $remote];
        }
    }
});

dataset('outcomes', function (): iterable {
    foreach ([false, true] as $remote) {
        $side = $remote ? 'remote' : 'primary';
        yield "$side orphaned mapping must not confirm removal" => ['remove', false, true, $remote, false];
        yield "$side remaining mapping must not confirm removal" => ['remove', true, true, $remote, false];
        yield "$side removed orphan confirms removal" => ['remove', false, false, $remote, true];
        yield "$side valid addition" => ['add', true, true, $remote, true];
        yield "$side addition requires catalog entry" => ['add', false, true, $remote, false];
        yield "$side addition requires mapping" => ['add', true, false, $remote, false];
    }
});
