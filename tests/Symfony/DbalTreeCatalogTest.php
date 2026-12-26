<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DbalTreeCatalog;

use Doctrine\DBAL\DriverManager;
use Kadupul\Graphing\Application\Port\TreeNodeRow;
use Kadupul\Graphing\Infrastructure\Persistence\DbalTreeCatalog;
use Kadupul\IdentityAccess\Contract\OperatorDatabase;

beforeEach(function (): void {
    $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    foreach ([
        'CREATE TABLE graph_tree (id INTEGER PRIMARY KEY, sort_type INTEGER, name TEXT)',
        'CREATE TABLE graph_tree_items (id INTEGER PRIMARY KEY, parent INTEGER, position INTEGER, graph_tree_id INTEGER, local_graph_id INTEGER DEFAULT 0, title TEXT, host_id INTEGER DEFAULT 0, site_id INTEGER DEFAULT 0, host_grouping_type INTEGER DEFAULT 1, sort_children_type INTEGER DEFAULT 0)',
        'CREATE TABLE host (id INTEGER PRIMARY KEY, hostname TEXT, description TEXT, host_template_id INTEGER, deleted TEXT DEFAULT \'\')',
        'CREATE TABLE sites (id INTEGER PRIMARY KEY, name TEXT)',
        'CREATE TABLE graph_local (id INTEGER PRIMARY KEY, graph_template_id INTEGER, host_id INTEGER)',
        'CREATE TABLE graph_templates (id INTEGER PRIMARY KEY, name TEXT)',
        'CREATE TABLE graph_templates_graph (local_graph_id INTEGER, title_cache TEXT)',
        "INSERT INTO graph_tree VALUES (1, 2, 'Default Tree'), (2, 1, 'Other')",
        "INSERT INTO host VALUES (7, 'core1', 'Core router', 2, ''), (8, 'sw1', 'Switch', 1, ''), (19, 'old1', 'Retired', 1, 'on')",
        "INSERT INTO sites VALUES (2, 'Berlin'), (1, 'Oslo')",
        "INSERT INTO graph_templates VALUES (4, 'Traffic')",
        "INSERT INTO graph_local VALUES (3, 4, 7), (5, 0, 7), (6, 4, 0)",
        "INSERT INTO graph_templates_graph VALUES (3, 'core1 - Traffic'), (5, 'core1 - Loose'), (6, 'floating')",
        // A header with a graph, a device and a header below it, a site node at the root, and a node of the other tree.
        "INSERT INTO graph_tree_items (id, parent, position, graph_tree_id, local_graph_id, title, host_id, site_id, host_grouping_type, sort_children_type) VALUES
                (10, 0, 1, 1, 0, 'Core', 0, 0, 1, 2), (11, 10, 2, 1, 3, NULL, 0, 0, 1, 0), (12, 10, 1, 1, 0, NULL, 7, 0, 2, 0),
                (13, 10, 3, 1, 0, 'Inner', 0, 0, 1, 1), (14, 0, 2, 1, 0, NULL, 0, 2, 1, 0), (15, 0, 1, 2, 0, 'Elsewhere', 0, 0, 1, 0)",
    ] as $statement) {
        $this->db->executeStatement($statement);
    }
    $this->catalog = new DbalTreeCatalog($this->db, $this->db);
});

test('trees are found by name and id and listed in id order', function (): void {
    expect($this->catalog->treeIdByName(OperatorDatabase::Local, 'Other'))->toBe(2)
        ->and($this->catalog->treeIdByName(OperatorDatabase::Local, 'Nothing'))->toBeNull()
        ->and($this->catalog->treeExists(OperatorDatabase::Local, 2))->toBeTrue()
        ->and($this->catalog->treeExists(OperatorDatabase::Local, 3))->toBeFalse()
        ->and(array_map(static fn($tree): array => [$tree->id, $tree->sortType, $tree->name], $this->catalog->trees(OperatorDatabase::Local)))->toBe([[1, 2, 'Default Tree'], [2, 1, 'Other']]);
});

test('only a header with a title can be a parent', function (): void {
    expect($this->catalog->findItem(OperatorDatabase::Local, 1, 10)?->isHeader())->toBeTrue()
        ->and($this->catalog->findItem(OperatorDatabase::Local, 1, 11)?->isHeader())->toBeFalse('a graph node')
        ->and($this->catalog->findItem(OperatorDatabase::Local, 1, 12)?->isHeader())->toBeFalse('a device node')
        ->and($this->catalog->findItem(OperatorDatabase::Local, 1, 14)?->isHeader())->toBeFalse('a site node')
        ->and($this->catalog->findItem(OperatorDatabase::Local, 2, 10))->toBeNull('a node of another tree');
});

test('devices and sites are found only by the canonical spelling of their id', function (): void {
    expect($this->catalog->deviceExists(OperatorDatabase::Local, '7'))->toBeTrue()
        ->and($this->catalog->deviceExists(OperatorDatabase::Local, '19'))->toBeFalse('a soft-deleted device must not be placed on a tree')
        ->and($this->catalog->deviceExists(OperatorDatabase::Local, '07'))->toBeFalse()
        ->and($this->catalog->deviceExists(OperatorDatabase::Local, '7.0'))->toBeFalse()
        ->and($this->catalog->deviceExists(OperatorDatabase::Local, ' 7'))->toBeFalse()
        ->and($this->catalog->deviceExists(OperatorDatabase::Local, '9'))->toBeFalse()
        ->and($this->catalog->siteExists(OperatorDatabase::Local, '2'))->toBeTrue()
        ->and($this->catalog->siteExists(OperatorDatabase::Local, '02'))->toBeFalse();
    expect($this->catalog->findGraph(OperatorDatabase::Local, '3.0'))->toBe(3)
        ->and($this->catalog->findGraph(OperatorDatabase::Local, '3 OR 1=1'))->toBeNull()
        ->and($this->catalog->findGraph(OperatorDatabase::Local, '9'))->toBeNull();
});

test('nodes are walked depth first in position order with their parents', function (): void {
    $rows = array_map(static fn(TreeNodeRow $row): array => [$row->kind, $row->id, $row->parent, $row->title, $row->attribute], $this->catalog->nodes(OperatorDatabase::Local, '1', '', '0'));

    expect($rows)->toBe([
        ['header', 10, 'N/A', 'Core', 2],
        ['host', 12, '10', 'core1', 2],
        ['graph', 11, '10', 'core1 - Traffic', null],
        ['header', 13, '10', 'Inner', 1],
        ['header', 14, 'N/A', '', 0],
    ], 'a site node counts as a header, as in the original');
});

test('a node type filters what is listed but not what is walked', function (): void {
    expect(array_map(static fn(TreeNodeRow $row): int => $row->id, $this->catalog->nodes(OperatorDatabase::Local, '1', 'graph', '0')))->toBe([11], 'the graph is under a header the walk still enters')
        ->and(array_map(static fn(TreeNodeRow $row): int => $row->id, $this->catalog->nodes(OperatorDatabase::Local, '1', 'host', '0')))->toBe([12])
        ->and(array_map(static fn(TreeNodeRow $row): int => $row->id, $this->catalog->nodes(OperatorDatabase::Local, '1', 'header', '0')))->toBe([10, 13, 14])
        ->and(array_map(static fn(TreeNodeRow $row): int => $row->id, $this->catalog->nodes(OperatorDatabase::Local, '1', 'leaf', '0')))->toBe([])
        ->and(array_map(static fn(TreeNodeRow $row): string => $row->parent, $this->catalog->nodes(OperatorDatabase::Local, '1', '', '10')))->toBe(['10', '10', '10'], 'below the root the parent is the one asked for');
});

test('a device lists its graphs with their templates', function (): void {
    expect(array_map(static fn($graph): array => [$graph->id, $graph->name, $graph->template], $this->catalog->deviceGraphs(OperatorDatabase::Local, '7')))->toBe([[3, 'core1 - Traffic', 'Traffic'], [5, 'core1 - Loose', '']])
        ->and($this->catalog->deviceGraphs(OperatorDatabase::Local, '8'))->toBe([]);
});

test('sites and devices are listed in id order', function (): void {
    expect(array_map(static fn($site): int => $site->id, $this->catalog->sites(OperatorDatabase::Local)))->toBe([1, 2])
        ->and(array_map(static fn($device): int => $device->id, $this->catalog->devices(OperatorDatabase::Local)))->toBe([7, 8, 19]);
});

test('walk does not recurse into site nodes or parent cycles', function (): void {
    // A corrupt child under site node 14 must not be walked, and a 2-node parent cycle in tree 2 terminates once.
    $this->db->executeStatement("INSERT INTO graph_tree_items (id, parent, position, graph_tree_id, local_graph_id, title, host_id, site_id) VALUES
            (25, 14, 1, 1, 0, 'Hidden Under Site', 0, 0),
            (26, 15, 1, 2, 0, 'Cycle Child', 0, 0)");
    $this->db->executeStatement('UPDATE graph_tree_items SET parent = 26 WHERE id = 15');

    expect(array_map(static fn(TreeNodeRow $row): int => $row->id, $this->catalog->nodes(OperatorDatabase::Local, '1', '', '0')))->toBe([10, 12, 11, 13, 14])
        ->and(array_map(static fn(TreeNodeRow $row): int => $row->id, $this->catalog->nodes(OperatorDatabase::Local, '2', '', '15')))->toBe([26]);
});

test('the main connection is used for main', function (): void {
    $other = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $other->executeStatement('CREATE TABLE graph_tree (id INTEGER PRIMARY KEY, sort_type INTEGER, name TEXT)');
    $other->executeStatement("INSERT INTO graph_tree VALUES (9, 1, 'Main only')");
    $catalog = new DbalTreeCatalog($this->db, $other);

    expect($catalog->treeIdByName(OperatorDatabase::Main, 'Main only'))->toBe(9)
        ->and($catalog->treeIdByName(OperatorDatabase::Local, 'Main only'))->toBeNull();
});
