<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DbalGraphTitleCatalog;

use Doctrine\DBAL\DriverManager;
use Kadupul\Graphing\Domain\GraphSelection;
use Kadupul\Graphing\Infrastructure\Persistence\DbalGraphTitleCatalog;
use Kadupul\IdentityAccess\Contract\OperatorDatabase;

beforeEach(function (): void {
    $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    foreach ([
        'CREATE TABLE graph_templates (id INTEGER PRIMARY KEY, name TEXT)',
        'CREATE TABLE graph_local (id INTEGER PRIMARY KEY, host_id INTEGER, graph_template_id INTEGER)',
        'CREATE TABLE graph_templates_graph (id INTEGER PRIMARY KEY, local_graph_id INTEGER, title_cache TEXT)',
        "INSERT INTO graph_templates VALUES (1, 'Interface Traffic'), (2, 'Load Average')",
        // Graph 5 has no template; graph 6 sits on device 0.
        'INSERT INTO graph_local VALUES (3, 10, 1), (4, 10, 2), (5, 11, 0), (6, 0, 2), (7, 12, 1)',
        "INSERT INTO graph_templates_graph VALUES (1, 7, 'Edge - Traffic'), (2, 3, 'Core - Traffic'), (3, 4, 'Core - Load'), (4, 5, 'Lone graph'), (5, 6, 'Unhosted')",
    ] as $statement) {
        $this->db->executeStatement($statement);
    }
    $this->catalog = new DbalGraphTitleCatalog($this->db, $this->db);
});

/** @return list<int> */
function ids(string $hosts, string $filter = ''): array
{
    $selection = GraphSelection::parse($hosts, $filter) ?? throw new \LogicException('selector');

    return array_map(static fn($graph): int => $graph->localGraphId, test()->catalog->select(OperatorDatabase::Local, $selection));
}

test('all returns every graph in id order including ones without a template', function (): void {
    expect(ids('all'))->toBe([3, 4, 5, 6, 7]);
});

test('devices are selected by list and zero means no device', function (): void {
    expect(ids('10'))->toBe([3, 4])
        ->and(ids('10,11'))->toBe([3, 4, 5])
        ->and(ids('0'))->toBe([6]);
});

test('the filter matches a title or a template name', function (): void {
    expect(ids('all', 'Traffic'))->toBe([3, 7])
        ->and(ids('all', 'Load Av'))->toBe([4, 6])
        ->and(ids('10', 'Traffic'))->toBe([3]);
});

test('a quote in the filter is text not sql', function (): void {
    expect(ids('all', "x') OR 1=1 -- "))->toBe([])
        ->and((int) $this->db->fetchOne('SELECT COUNT(*) FROM graph_local'))->toBe(5);
});

test('the title is the stored title cache', function (): void {
    $selection = GraphSelection::parse('11') ?? throw new \LogicException('selector');

    expect($this->catalog->select(OperatorDatabase::Local, $selection)[0]->title)->toBe('Lone graph');
});
