<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DeviceQueryCatalog;

use Kadupul\Inventory\Domain\DeviceAssociationChange;
use Kadupul\Inventory\Domain\DeviceAssociations;
use Kadupul\Inventory\Infrastructure\Legacy\DeviceAssociationWriter;

test('catalog honors snmp capability and retains existing mappings', function (): void {
    $db = new \PDO('sqlite::memory:');
    $db->exec("CREATE TABLE snmp_query (id INTEGER,name TEXT,data_input_id INTEGER); INSERT INTO snmp_query VALUES (1,'SNMP',2),(2,'Script',3); CREATE TABLE host_snmp_query (host_id INTEGER,snmp_query_id INTEGER,reindex_method INTEGER); INSERT INTO host_snmp_query VALUES (7,1,0)");
    $records = new \Kadupul\Inventory\Infrastructure\Legacy\DeviceAssociationRecords();
    expect($records->available($db, 'query', false, 0))->toBe([2 => 'Script'])
        ->and($records->available($db, 'query', false, 2))->toBe([1 => 'SNMP', 2 => 'Script']);
    $snapshot = $records->snapshot($db, ['id' => 7, 'description' => 'fixture', 'site_id' => 0, 'poller_id' => 1, 'host_template_id' => 0, 'snmp_version' => 0], 'query');
    expect($snapshot->items)->toBe([1 => 'SNMP']);
    $snapshot->assertChange(new DeviceAssociationChange('query', 'remove', 1), $snapshot->revision());
});

function database(bool $catalog): \PDO
{
    $db = new \PDO('sqlite::memory:');
    $db->exec("CREATE TABLE snmp_query (id INT); CREATE TABLE host (id INT,site_id INT,poller_id INT,host_template_id INT,deleted TEXT); INSERT INTO host VALUES (7,0,2,0,''); CREATE TABLE host_snmp_query (host_id INT,snmp_query_id INT,reindex_method INT); INSERT INTO host_snmp_query VALUES (7,9,2)");
    if ($catalog) {
        $db->exec('INSERT INTO snmp_query VALUES (9)');
    }
    return $db;
}

dataset('changes', function (): array {
    return [['add',false],['add',true],['change',false],['change',true]];
});

test('every catalog is validated before legacy effects', function (string $operation, bool $remoteMissing): void {
    $primary = database($remoteMissing);
    $remote = database(!$remoteMissing);
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('Data query unavailable');
    (new DeviceAssociationWriter())->apply($primary, $remote, new DeviceAssociations(7, 'Router', 0, 2, 0, [9 => 'Query'], [9 => 2], 'query'), new DeviceAssociationChange('query', $operation, 9, 2));
})->with('changes');

test('an orphan mapping cannot confirm successful query assignment', function (): void {
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('Data query unavailable');
    (new DeviceAssociationWriter())->verify(database(true), database(false), new DeviceAssociations(7, 'Router', 0, 2, 0, [9 => 'Query'], [9 => 2], 'query'), new DeviceAssociationChange('query', 'add', 9, 2));
});
