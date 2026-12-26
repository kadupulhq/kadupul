<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DbalDataSourceTitleCatalog;

use Doctrine\DBAL\DriverManager;
use Kadupul\Graphing\Domain\GraphSelection;
use Kadupul\Graphing\Infrastructure\Persistence\DbalDataSourceTitleCatalog;
use Kadupul\IdentityAccess\Contract\OperatorDatabase;

beforeEach(function (): void {
    $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    foreach ([
        'CREATE TABLE data_template (id INTEGER PRIMARY KEY, name TEXT)',
        'CREATE TABLE data_input (id INTEGER PRIMARY KEY, name TEXT)',
        'CREATE TABLE data_local (id INTEGER PRIMARY KEY, host_id INTEGER, data_template_id INTEGER)',
        'CREATE TABLE data_template_data (id INTEGER PRIMARY KEY, local_data_id INTEGER, data_input_id INTEGER, name_cache TEXT)',
        "INSERT INTO data_template VALUES (1, 'Interface Traffic'), (2, 'Load Average')",
        "INSERT INTO data_input VALUES (1, 'Get SNMP Data'), (2, 'Script Query')",
        // Data source 5 has no template and no input method; 6 sits on device 0. Row 99 is a template row (local_data_id 0).
        'INSERT INTO data_local VALUES (3, 10, 1), (4, 10, 2), (5, 11, 0), (6, 0, 2), (7, 12, 1)',
        "INSERT INTO data_template_data VALUES (1, 7, 1, 'Edge - Traffic'), (2, 3, 1, 'Core - Traffic'), (3, 4, 2, 'Core - Load'), (4, 5, NULL, 'Lone source'), (5, 6, 2, 'Unhosted'), (99, 0, 1, 'Template row')",
    ] as $statement) {
        $this->db->executeStatement($statement);
    }
    $this->catalog = new DbalDataSourceTitleCatalog($this->db, $this->db);
});

/** @return list<int> */
function ids(string $hosts, string $filter = ''): array
{
    $selection = GraphSelection::parse($hosts, $filter) ?? throw new \LogicException('selector');

    return array_map(static fn($source): int => $source->localDataId, test()->catalog->select(OperatorDatabase::Local, $selection));
}

test('all returns every data source in id order without the template rows', function (): void {
    expect(ids('all'))->toBe([3, 4, 5, 6, 7]);
});

test('devices are selected by list and zero means no device', function (): void {
    expect(ids('10'))->toBe([3, 4])
        ->and(ids('10,11'))->toBe([3, 4, 5])
        ->and(ids('0'))->toBe([6]);
});

test('the filter matches a title a data id a template or an input method', function (): void {
    expect(ids('all', 'Traffic'))->toBe([3, 7])
        ->and(ids('all', 'Load Av'))->toBe([4, 6])
        ->and(ids('all', 'Script Query'))->toBe([4, 6], 'a data input method name')
        ->and(ids('all', 'Get SNMP'))->toBe([3, 7], 'another data input method name')
        ->and(ids('all', '6'))->toBe([6], 'a data id')
        ->and(ids('10', 'Traffic'))->toBe([3]);
});

test('a quote in the filter is text not sql', function (): void {
    expect(ids('all', "x') OR 1=1 -- "))->toBe([])
        ->and((int) $this->db->fetchOne('SELECT COUNT(*) FROM data_local'))->toBe(5);
});

test('the title is the stored name cache', function (): void {
    $selection = GraphSelection::parse('11') ?? throw new \LogicException('selector');

    expect($this->catalog->select(OperatorDatabase::Local, $selection)[0]->title)->toBe('Lone source');
});
