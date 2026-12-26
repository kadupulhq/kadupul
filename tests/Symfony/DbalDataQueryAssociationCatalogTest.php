<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DbalDataQueryAssociationCatalog;

use Doctrine\DBAL\DriverManager;
use Kadupul\Graphing\Domain\ReindexMethod;
use Kadupul\Graphing\Infrastructure\Persistence\DbalDataQueryAssociationCatalog;
use Kadupul\IdentityAccess\Contract\OperatorDatabase;

beforeEach(function (): void {
    $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    foreach ([
        'CREATE TABLE host (id INTEGER PRIMARY KEY, hostname TEXT, description TEXT, host_template_id INTEGER)',
        'CREATE TABLE snmp_query (id INTEGER PRIMARY KEY, name TEXT)',
        'CREATE TABLE host_snmp_query (host_id INTEGER, snmp_query_id INTEGER, reindex_method INTEGER)',
        "INSERT INTO host VALUES (1, 'sw1', 'Access switch', 1), (2, 'rt1', 'Core router', 2)",
        "INSERT INTO snmp_query VALUES (3, 'Interfaces'), (4, 'Disks')",
        'INSERT INTO host_snmp_query VALUES (2, 4, 1)',
    ] as $statement) {
        $this->db->executeStatement($statement);
    }
    $this->catalog = new DbalDataQueryAssociationCatalog($this->db, $this->db);
});

function method(string $typed): ReindexMethod
{
    return ReindexMethod::parse($typed) ?? throw new \LogicException('The method parses.');
}

test('a device and a query are found by id', function (): void {
    $device = $this->catalog->findDevice(OperatorDatabase::Local, '2');
    $query = $this->catalog->findDataQuery(OperatorDatabase::Local, '4');

    expect([$device?->id, $device?->hostname, $device?->hostTemplateId, $device?->description])->toBe([2, 'rt1', 2, 'Core router'])
        ->and([$query?->id, $query?->name])->toBe([4, 'Disks'])
        ->and($this->catalog->findDevice(OperatorDatabase::Local, '9'))->toBeNull()
        ->and($this->catalog->findDataQuery(OperatorDatabase::Local, '9'))->toBeNull();
});

test('an association is per device query and method', function (): void {
    expect($this->catalog->isAssociated(OperatorDatabase::Local, 2, 4, method('uptime')))->toBeTrue()
        ->and($this->catalog->isAssociated(OperatorDatabase::Local, 2, 4, method('2')))->toBeFalse('another method is not the same association')
        ->and($this->catalog->isAssociated(OperatorDatabase::Local, 1, 4, method('1')))->toBeFalse()
        ->and($this->catalog->isAssociated(OperatorDatabase::Local, 2, 3, method('1')))->toBeFalse();
});

test('the lists are in id order', function (): void {
    expect(array_map(static fn($device): int => $device->id, $this->catalog->devices(OperatorDatabase::Local)))->toBe([1, 2])
        ->and(array_map(static fn($query): array => [$query->id, $query->name], $this->catalog->dataQueries(OperatorDatabase::Local)))->toBe([[3, 'Interfaces'], [4, 'Disks']]);
});

test('the main connection is used for main', function (): void {
    $other = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $other->executeStatement('CREATE TABLE snmp_query (id INTEGER PRIMARY KEY, name TEXT)');
    $other->executeStatement("INSERT INTO snmp_query VALUES (7, 'Main only')");
    $catalog = new DbalDataQueryAssociationCatalog($this->db, $other);

    expect($catalog->findDataQuery(OperatorDatabase::Main, '7')?->id)->toBe(7)
        ->and($catalog->findDataQuery(OperatorDatabase::Local, '7'))->toBeNull();
});
