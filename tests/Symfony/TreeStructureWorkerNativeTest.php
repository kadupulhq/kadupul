<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

require_once __DIR__ . '/NativeWorkerCandidate.php';

use PHPUnit\Framework\TestCase;

/**
 * Runs the unchanged bin/legacy-tree-nodes.php and bin/legacy-tree-save.php
 * against cacti.sql and checks the structure that they store: each position is
 * used once, every branch reaches the root, a sorting type passes to the
 * branches that inherit it, and a tree that is already corrupt can be repaired.
 */
final class TreeStructureWorkerNativeTest extends TestCase
{
    use NativeWorkerCandidate;

    private const int OPERATOR = 9;
    private const int TREE = 3;
    /** Titles whose manual, numeric, alphabetic and natural orders all differ. */
    private const array TITLES = ['Beta 10', '10 z', 'alpha', '9 a', 'beta 9'];
    private const array ORDERS = [
        1 => ['Beta 10', '10 z', 'alpha', '9 a', 'beta 9'],
        2 => ['10 z', '9 a', 'alpha', 'Beta 10', 'beta 9'],
        3 => ['Beta 10', 'alpha', 'beta 9', '9 a', '10 z'],
        4 => ['9 a', '10 z', 'alpha', 'beta 9', 'Beta 10'],
    ];

    public static function setUpBeforeClass(): void
    {
        self::prepareCandidate('tree-structure', 'bin/legacy-tree-nodes.php');
    }

    /** Account 9 owns and has locked tree 3. Tree 4 is another tree of the same account. */
    protected function setUp(): void
    {
        $this->createSchema('kadupul_graph_editor_');
        $this->db->exec("REPLACE INTO settings (name, value) VALUES ('auth_method', '1'), ('graph_auth_method', '1');
            INSERT INTO user_auth (id, username, password, realm, full_name, enabled) VALUES (9, 'operator', '', 0, 'Operator', 'on');
            INSERT INTO user_auth_realm (user_id, realm_id) VALUES (9, 8), (9, 4);
            INSERT INTO graph_tree (id, name, sort_type, sequence, user_id, locked, modified_by) VALUES (3, 'Main', 1, 5, 9, 1, 9), (4, 'Other', 1, 6, 9, 1, 9);
            INSERT INTO graph_tree_items (id, parent, position, graph_tree_id, title) VALUES
                (10, 0, 2, 3, 'North'), (11, 0, 2, 3, 'South'), (12, 0, 9, 3, 'West'),
                (20, 10, 1, 3, 'Racks'), (21, 20, 1, 3, 'Cages'), (40, 0, 1, 4, 'Elsewhere')");
    }

    public function testEveryChangeNumbersTheBranchItTouchesWithoutGaps(): void
    {
        // North and South share a position and West left a gap, as older versions stored them.
        $created = $this->perform('create_node', ['node_id' => '#', 'position' => 1, 'text' => ' East '])['id'];
        self::assertSame(['North' => 1, 'East' => 2, 'South' => 3, 'West' => 4], $this->positions(0), 'inserted between branches');
        $this->perform('create_node', ['node_id' => '#', 'position' => 4294967295, 'text' => 'Last']);
        self::assertSame(['North' => 1, 'East' => 2, 'South' => 3, 'West' => 4, 'Last' => 5], $this->positions(0), 'a position past the end');

        // Branches come first, then sites, devices and graphs, whatever position is asked for.
        $this->devicesAndGraphs();
        foreach (['thost:51' => 0, 'thost:50' => 0, 'tgraph:71' => 0, 'tsite:1' => 9, 'tgraph:70' => 99] as $node => $position) {
            $this->perform('copy_node', ['node_id' => $node, 'parent' => 'tbranch:11', 'position' => $position]);
        }
        self::assertSame(['site 1' => 1, 'device 50' => 2, 'device 51' => 3, 'graph 71' => 4, 'graph 70' => 5], $this->positions(11));

        $this->perform('move_node', ['node_id' => $created, 'parent' => 'tbranch:10', 'position' => 0]);
        self::assertSame(['North' => 1, 'South' => 2, 'West' => 3, 'Last' => 4], $this->positions(0), 'the branch it left');
        self::assertSame(['East' => 1, 'Racks' => 2], $this->positions(10), 'the branch it entered');
        $this->perform('move_node', ['node_id' => 'tbranch:12', 'parent' => '#', 'position' => 0]);
        self::assertSame(['West' => 1, 'North' => 2, 'South' => 3, 'Last' => 4], $this->positions(0), 'up in its own branch');
        $this->perform('move_node', ['node_id' => 'tbranch:12', 'parent' => '#', 'position' => 2]);
        self::assertSame(['North' => 1, 'South' => 2, 'West' => 3, 'Last' => 4], $this->positions(0), 'down in its own branch');
        $device = 'tbranch:' . $this->cell('SELECT id FROM graph_tree_items WHERE parent = 11 AND host_id = 50') . '_thost:50';
        $this->perform('move_node', ['node_id' => $device, 'parent' => 'tbranch:21', 'position' => 7]);
        self::assertSame(['site 1' => 1, 'device 51' => 2, 'graph 71' => 3, 'graph 70' => 4], $this->positions(11));
        self::assertSame(['device 50' => 1], $this->positions(21));

        $this->perform('delete_node', ['node_id' => 'tbranch:11']);
        self::assertSame(['North' => 1, 'West' => 2, 'Last' => 3], $this->positions(0), 'the place of a removed branch is closed');
        self::assertSame(['Elsewhere' => 1], $this->positions(0, 4), 'the other tree');
    }

    public function testAChangeThatWouldBreakTheTreeIsRefused(): void
    {
        $this->devicesAndGraphs();
        $this->db->exec("UPDATE host SET deleted = 'on' WHERE id = 51;
            INSERT INTO graph_tree_items (id, parent, position, graph_tree_id, title, host_id) VALUES (30, 0, 4, 3, '', 50), (31, 0, 5, 3, ' ', 0), (32, 99, 1, 3, 'Lost', 0)");
        $before = $this->items();
        $destination = 'Invalid destination branch.';
        foreach ([
            'a branch into itself' => ['move_node', 'tbranch:10', 'tbranch:10', $destination],
            'a branch into its child' => ['move_node', 'tbranch:10', 'tbranch:20', $destination],
            'a branch into a deeper descendant' => ['move_node', 'tbranch:10', 'tbranch:21', $destination],
            'a branch below one that is gone' => ['move_node', 'tbranch:11', 'tbranch:32', $destination],
            'a branch into a device' => ['move_node', 'tbranch:11', 'tbranch:30_thost:50', $destination],
            'a branch into one without a title' => ['move_node', 'tbranch:11', 'tbranch:31', $destination],
            'a new branch in a device' => ['create_node', 'tbranch:30_thost:50', '#', $destination],
            'a copy into a device' => ['copy_node', 'thost:50', 'tbranch:30_thost:50', $destination],
            'a copy of a branch' => ['copy_node', 'tbranch:10', '#', 'Invalid tree node identifier.'],
            'a copy of a removed device' => ['copy_node', 'thost:51', '#', 'Selected device does not exist.'],
            'a copy of a missing site' => ['copy_node', 'tsite:99', '#', 'Selected site does not exist.'],
            'a blank name' => ['rename_node', 'tbranch:10', '#', 'Enter a valid branch title.', " \t"],
            'the name of a device' => ['rename_node', 'tbranch:30_thost:50', '#', 'Invalid tree branch.', 'Core'],
        ] as $case => $change) {
            self::assertSame([1, 'invalid', ['message' => $change[3]]], $this->tryChange($change[0], $change[1], $change[2], $change[4] ?? 'New'), $case);
            self::assertSame($before, $this->items(), $case);
        }
        foreach ([
            'a branch of another tree' => ['move_node', 'tbranch:40', '#'],
            'a branch into another tree' => ['move_node', 'tbranch:10', 'tbranch:40'],
            'a node that is no item' => ['move_node', 'thost:50', '#'],
            'a copy of a missing graph' => ['copy_node', 'tgraph:99', '#'],
            'a copy of a missing device' => ['copy_node', 'thost:99', '#'],
            'a copy into another tree' => ['copy_node', 'thost:50', 'tbranch:40'],
            'a copy out of another tree' => ['copy_node', 'tbranch:40_thost:50', '#'],
            'a new branch in another tree' => ['create_node', 'tbranch:40', '#'],
            'the name of a branch of another tree' => ['rename_node', 'tbranch:40', '#'],
            'the name of a missing branch' => ['rename_node', 'tbranch:99', '#'],
        ] as $case => [$action, $node, $parent]) {
            self::assertSame([1, 'denied', ['unauthenticated' => false]], $this->tryChange($action, $node, $parent), $case);
            self::assertSame($before, $this->items(), $case);
        }
    }

    public function testABranchTakesEveryTitle(): void
    {
        foreach (['Zürich & <b>', '東京', str_repeat('é', 255)] as $title) {
            $this->perform('rename_node', ['node_id' => 'tbranch:20', 'text' => " $title "]);
            self::assertSame($title, $this->cell('SELECT title FROM graph_tree_items WHERE id = 20'));
        }
        // The connection of the workers replaces a character of four bytes. The new name is kept all the same.
        $this->perform('rename_node', ['node_id' => 'tbranch:20', 'text' => 'Rack 🗼']);
        self::assertStringStartsWith('Rack ', $this->cell('SELECT title FROM graph_tree_items WHERE id = 20'));
    }

    public function testAChangeThatTheDatabaseDoesNotKeepIsRolledBack(): void
    {
        $this->devicesAndGraphs();
        $before = $this->items();
        $this->db->exec('CREATE TRIGGER keep_parent BEFORE UPDATE ON graph_tree_items FOR EACH ROW SET NEW.parent = OLD.parent');
        self::assertSame([1, 'failed', []], $this->tryChange('move_node', 'tbranch:20', '#'), 'a move that is undone');
        $this->db->exec("DROP TRIGGER keep_parent; CREATE TRIGGER refuse_all BEFORE UPDATE ON graph_tree_items FOR EACH ROW SIGNAL SQLSTATE '45000'");
        self::assertSame([1, 'failed', []], $this->tryChange('move_node', 'tbranch:20', '#'), 'a move that is refused');
        self::assertSame([1, 'failed', []], $this->tryChange('rename_node', 'tbranch:20', '#', 'Rows'), 'a name that is refused');
        $this->db->exec('DROP TRIGGER refuse_all');
        // The library answers this node with "false" and changes nothing.
        self::assertSame([1, 'failed', []], $this->tryChange('rename_node', 'tbranch:20_x', '#', 'Rows'), 'a name for a node that cannot be read');
        // The new row is stored, but its neighbours cannot be numbered.
        $this->db->exec("CREATE TRIGGER last_neighbour BEFORE UPDATE ON graph_tree_items FOR EACH ROW IF OLD.id = 12 THEN SIGNAL SQLSTATE '45000'; END IF");
        self::assertSame([1, 'failed', []], $this->tryChange('create_node', '#', '#'), 'a new branch');
        self::assertSame([1, 'failed', []], $this->tryChange('copy_node', 'thost:50', '#'), 'a copy');
        self::assertSame($before, $this->items());
    }

    public function testANodeThatWasNotSavedIsReportedAsAFailure(): void
    {
        // The save refuses a column that the table does not have, as after an incomplete upgrade, without a database error.
        $this->devicesAndGraphs();
        $this->db->exec('ALTER TABLE graph_tree_items DROP COLUMN host_grouping_type');
        $before = $this->items();

        self::assertSame([1, 'failed', []], $this->tryChange('create_node', '#', '#'), 'a new branch');
        self::assertSame([1, 'failed', []], $this->tryChange('copy_node', 'thost:50', '#'), 'a copy');
        self::assertSame($before, $this->items());
    }

    public function testABranchThatInheritsIsSortedLikeItsParent(): void
    {
        // North and Racks inherit, Cages holds one item of each kind per title, and South has an order of its own.
        $this->devicesAndGraphs();
        $this->db->exec('UPDATE graph_tree_items SET sort_children_type = 1 WHERE id = 11');
        $mixed = [];
        foreach (self::TITLES as $index => $title) {
            $number = $index + 1;
            $this->db->exec("INSERT INTO sites (id, name) VALUES (6$number, '$title');
                INSERT INTO host (id, description, hostname) VALUES (6$number, '$title', 'sorted.invalid');
                INSERT INTO graph_local (id, host_id, graph_template_id, snmp_query_id, snmp_index) VALUES (6$number, 6$number, 0, 0, '');
                INSERT INTO graph_templates_graph (local_graph_id, graph_template_id, title, title_cache) VALUES (6$number, 0, '', '$title');
                INSERT INTO graph_tree_items (id, parent, position, graph_tree_id, title, site_id, host_id, local_graph_id) VALUES
                    (10$number, 21, $number, 3, '$title', 0, 0, 0), (11$number, 21, $number, 3, '', 6$number, 0, 0),
                    (12$number, 21, $number, 3, '', 0, 6$number, 0), (13$number, 21, $number, 3, '', 0, 0, 6$number),
                    (14$number, 11, $number, 3, '$title', 0, 0, 0)");
            $mixed[$title] = $number;
        }
        $expected = static function (int $type) use ($mixed): array {
            $items = [];
            foreach ([10, 11, 12, 13] as $kind) {
                foreach (self::ORDERS[$type] as $title) {
                    $items[] = $kind . $mixed[$title];
                }
            }

            return array_combine($items, range(1, 20));
        };
        $positions = fn(int $parent): array => array_map(intval(...), $this->db->query("SELECT id, position FROM graph_tree_items WHERE parent = $parent ORDER BY position, id")->fetchAll(\PDO::FETCH_KEY_PAIR));
        $scramble = fn(): int => $this->db->exec('UPDATE graph_tree_items SET position = id % 10 WHERE parent = 21');

        foreach (['manual' => 1, 'alpha' => 2, 'numeric' => 3, 'natural' => 4] as $name => $type) {
            // From the tree, as after a save of its sorting type.
            $scramble();
            $this->db->exec("UPDATE graph_tree SET sort_type = $type WHERE id = 3");
            self::assertSame([0, 3], $this->save(['kind' => 'resort', 'tree_id' => self::TREE]));
            self::assertSame($expected($type), $positions(21), $name . ' of the tree');

            // From a branch two levels up, against another type of the tree.
            $scramble();
            $this->db->exec('UPDATE graph_tree SET sort_type = ' . ($type === 4 ? 2 : 4) . ' WHERE id = 3');
            $this->perform('set_branch_sort', ['node_id' => 'tbranch:10', 'type' => $name]);
            self::assertSame($expected($type), $positions(21), $name . ' of a branch');
            $this->db->exec('UPDATE graph_tree_items SET sort_children_type = 0 WHERE id = 10');
        }
        self::assertSame(array_combine(range(141, 145), range(1, 5)), $positions(11), 'a branch with a type of its own');

        // A branch takes the order of the parent that it moves to.
        $scramble();
        $this->db->exec('UPDATE graph_tree SET sort_type = 1 WHERE id = 3; UPDATE graph_tree_items SET sort_children_type = 4 WHERE id = 12');
        $this->perform('move_node', ['node_id' => 'tbranch:20', 'parent' => 'tbranch:12', 'position' => 0]);
        self::assertSame($expected(4), $positions(21));
    }

    public function testADeepBranchIsSortedMovedAndRemovedWhole(): void
    {
        $values = [];
        foreach (range(1001, 1060) as $id) {
            $values[] = "($id, " . ($id === 1001 ? 12 : $id - 1) . ", 1, 3, 'Level $id')";
        }
        $this->db->exec('INSERT INTO graph_tree_items (id, parent, position, graph_tree_id, title) VALUES ' . implode(', ', $values)
            . ", (1101, 1060, 1, 3, 'b'), (1102, 1060, 2, 3, 'a'); UPDATE graph_tree SET sort_type = 2 WHERE id = 3");

        self::assertSame([0, 3], $this->save(['kind' => 'resort', 'tree_id' => self::TREE]));
        self::assertSame(['a' => 1, 'b' => 2], $this->positions(1060));
        self::assertSame([1, 'invalid'], array_slice($this->tryChange('move_node', 'tbranch:1001', 'tbranch:1060'), 0, 2));
        $this->perform('move_node', ['node_id' => 'tbranch:1060', 'parent' => '#', 'position' => 0]);
        self::assertSame(['Level 1060' => 1, 'North' => 2, 'South' => 3, 'West' => 4], $this->positions(0));

        $this->perform('delete_node', ['node_id' => 'tbranch:12']);
        self::assertSame('0', $this->cell('SELECT COUNT(*) FROM graph_tree_items WHERE id = 12 OR id BETWEEN 1001 AND 1059'));
        self::assertSame(['a' => 1, 'b' => 2], $this->positions(1060), 'the branch that had moved out');
    }

    public function testATreeThatAlreadyHoldsACycleCanBeSortedReadAndRepaired(): void
    {
        // 30 and 31 hold each other, 32 holds itself, and none of them reaches the root.
        $cycle = "INSERT INTO graph_tree_items (id, parent, position, graph_tree_id, title) VALUES
            (30, 31, 1, 3, 'Ring a'), (31, 30, 4, 3, 'Ring b'), (32, 32, 6, 3, 'Self'), (33, 31, 9, 3, 'Inside')";
        $this->db->exec($cycle);
        self::assertSame([0, 3], $this->save(['kind' => 'resort', 'tree_id' => self::TREE]));
        self::assertSame(['North' => 1, 'South' => 2, 'West' => 3], $this->positions(0));
        $listed = $this->worker('items', [])[1]['result']['items'];
        self::assertSame(['10', '20', '21', '11', '12'], array_column($listed, 'id'), 'what the root reaches');

        // The order of a branch that inherits from a ring is the manual one.
        $this->perform('set_branch_sort', ['node_id' => 'tbranch:30', 'type' => 'inherit']);
        $this->perform('create_node', ['node_id' => 'tbranch:31', 'position' => 0, 'text' => 'Added']);
        self::assertSame(['Added' => 1, 'Ring a' => 2, 'Inside' => 3], $this->positions(31));
        $this->perform('copy_node', ['node_id' => 'tsite:1', 'parent' => 'tbranch:32', 'position' => 0]);
        self::assertSame(['Self' => 1, 'site 1' => 2], $this->positions(32));

        $before = $this->items();
        self::assertSame([1, 'invalid'], array_slice($this->tryChange('move_node', 'tbranch:11', 'tbranch:33'), 0, 2), 'a place that never reaches the root');
        self::assertSame($before, $this->items());

        // A move to the root opens the ring, and its content is reachable again.
        $this->perform('move_node', ['node_id' => 'tbranch:30', 'parent' => '#', 'position' => 0]);
        self::assertSame(['Ring a' => 1, 'North' => 2, 'South' => 3, 'West' => 4], $this->positions(0));
        self::assertSame(['Added' => 1, 'Inside' => 2], $this->positions(31));
        self::assertContains('33', array_column($this->worker('items', [])[1]['result']['items'], 'id'));

        // A branch of a ring takes the whole ring with it, and nothing else.
        $this->perform('delete_node', ['node_id' => 'tbranch:32']);
        $this->db->exec('UPDATE graph_tree_items SET parent = 33 WHERE id = 30');
        $this->perform('delete_node', ['node_id' => 'tbranch:31']);
        self::assertSame(['10', '11', '12', '20', '21', '40'], $this->db->query('SELECT id FROM graph_tree_items ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function testOnlyADeviceGroupsItsGraphs(): void
    {
        $this->devicesAndGraphs();
        $this->db->exec("INSERT INTO graph_tree_items (id, parent, position, graph_tree_id, title, host_id, site_id, local_graph_id, host_grouping_type) VALUES (30, 11, 1, 3, '', 50, 0, 0, 1), (31, 11, 2, 3, '', 0, 1, 0, 1), (33, 11, 3, 3, '', 0, 0, 70, 1)");

        foreach (['hsdq' => '2', 'hsgt' => '1'] as $type => $stored) {
            foreach (['tbranch:30_thost:50', 'tbranch:31_tsite:1', 'tbranch:33_tgraph:70'] as $node) {
                $this->perform('set_host_sort', ['node_id' => $node, 'type' => $type]);
            }
            self::assertSame(['30' => $stored, '31' => '1', '33' => '1'], $this->db->query('SELECT id, host_grouping_type FROM graph_tree_items WHERE parent = 11 ORDER BY id')->fetchAll(\PDO::FETCH_KEY_PAIR), $type);
        }
    }

    public function testWhatPointsAtARemovedBranchIsReleased(): void
    {
        // Rules and report items keep the tree id beside the branch id; the number 21 of another tree is no reference to it.
        $this->db->exec("INSERT INTO settings_tree (user_id, graph_tree_item_id, status) VALUES (1, 10, 1), (9, 21, 1), (9, 11, 1);
            INSERT INTO automation_tree_rules (id, name, tree_id, tree_item_id, enabled) VALUES (71, 'Inside', 3, 21, 'on'), (72, 'Beside', 3, 11, 'on'), (73, 'Other tree', 4, 21, 'on');
            INSERT INTO reports_items (id, report_id, tree_id, branch_id, item_text) VALUES (81, 1, 3, 20, ''), (82, 1, 3, 11, ''), (83, 1, 4, 20, '')");

        $this->perform('delete_node', ['node_id' => 'tbranch:10']);

        self::assertSame(['11'], $this->db->query('SELECT graph_tree_item_id FROM settings_tree')->fetchAll(\PDO::FETCH_COLUMN));
        self::assertSame([['71', '0', ''], ['72', '11', 'on'], ['73', '21', 'on']], $this->db->query('SELECT id, tree_item_id, enabled FROM automation_tree_rules WHERE id > 70 ORDER BY id')->fetchAll(\PDO::FETCH_NUM), 'a rule without its branch must not fill the root');
        self::assertSame(['81' => '0', '82' => '11', '83' => '20'], $this->db->query('SELECT id, branch_id FROM reports_items ORDER BY id')->fetchAll(\PDO::FETCH_KEY_PAIR));
    }

    public function testTheCommandLineSavesTreesAndItemsAtTheEnd(): void
    {
        $this->devicesAndGraphs();
        [$status, $tree] = $this->save(['kind' => 'tree', 'name' => 'Third', 'sort_type' => 2]);
        self::assertSame([0, ['Third', '2', '7']], [$status, $this->db->query("SELECT name, sort_type, sequence FROM graph_tree WHERE id = $tree")->fetch(\PDO::FETCH_NUM)], 'after the last tree');

        $node = static fn(array $fields): array => $fields + ['kind' => 'node', 'tree_id' => self::TREE, 'item_type' => 1, 'parent_id' => 0,
            'title' => '', 'graph_id' => 0, 'host_id' => 0, 'site_id' => 0, 'grouping_type' => 1, 'sort_type' => 0];
        foreach ([['title' => 'East'], ['item_type' => 2, 'graph_id' => 70], ['item_type' => 3, 'host_id' => 50], ['item_type' => 4, 'site_id' => 1], ['title' => 'Inner', 'parent_id' => 11]] as $fields) {
            self::assertSame(0, $this->save($node($fields))[0], json_encode($fields, JSON_THROW_ON_ERROR));
        }
        self::assertSame(['North' => 1, 'South' => 2, 'West' => 3, 'East' => 4, 'site 1' => 5, 'device 50' => 6, 'graph 70' => 7], $this->positions(0));
        self::assertSame(['Inner' => 1], $this->positions(11));

        $device = (int) $this->cell('SELECT id FROM graph_tree_items WHERE host_id = 50');
        $this->db->exec("INSERT INTO graph_tree_items (id, parent, position, graph_tree_id, title) VALUES (31, 11, 2, 3, ' ')");
        $before = $this->items();
        foreach ([
            'a second time' => ['item_type' => 3, 'host_id' => 50], 'a graph a second time' => ['item_type' => 2, 'graph_id' => 70],
            'a site a second time' => ['item_type' => 4, 'site_id' => 1], 'in a device' => ['title' => 'New', 'parent_id' => $device],
            'in a branch without a title' => ['title' => 'New', 'parent_id' => 31], 'in a branch of another tree' => ['title' => 'New', 'parent_id' => 40],
            'in a missing branch' => ['title' => 'New', 'parent_id' => 99], 'in a missing tree' => ['title' => 'New', 'tree_id' => 99],
        ] as $case => $fields) {
            self::assertSame([1, 0], $this->save($node($fields)), $case);
            self::assertSame($before, $this->items(), $case);
        }
        self::assertSame([1, 0], $this->save(['kind' => 'resort', 'tree_id' => 99]));
    }

    /** Devices 50 and 51 and graphs 70 and 71, which belong to them. */
    private function devicesAndGraphs(): void
    {
        $this->db->exec("INSERT INTO host (id, description, hostname) VALUES (50, 'Alpha', 'alpha.invalid'), (51, 'Beta', 'beta.invalid');
            INSERT INTO graph_local (id, host_id, graph_template_id, snmp_query_id, snmp_index) VALUES (70, 50, 0, 0, ''), (71, 51, 0, 0, '');
            INSERT INTO graph_templates_graph (local_graph_id, graph_template_id, title, title_cache) VALUES (70, 0, '', 'Alpha load'), (71, 0, '', 'Beta load')");
    }

    /**
     * A change that must succeed, and its answer.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function perform(string $action, array $payload): array
    {
        [$status, $answer] = $this->worker('perform', ['node_action' => $action] + $payload);
        self::assertSame([0, 'ok'], [$status, $answer['status']], $action . ' ' . json_encode([$payload, $answer], JSON_THROW_ON_ERROR));

        return json_decode($answer['result']['body'], true) ?? [];
    }

    /** @return array{int, string, array<string, mixed>} */
    private function tryChange(string $action, string $node, string $parent, string $text = 'New'): array
    {
        [$status, $answer] = $this->worker('perform', ['node_action' => $action, 'node_id' => $node, 'parent' => $parent, 'position' => 0, 'text' => $text]);

        return [$status, $answer['status'], $answer['result']];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{int, array<string, mixed>}
     */
    private function worker(string $action, array $payload): array
    {
        return $this->runWorker('bin/legacy-tree-nodes.php', 'KADUPUL_TREE_NODE_RESULT', self::OPERATOR, $action, $payload, self::TREE);
    }

    /**
     * @param array<string, mixed> $command
     * @return array{int, int} the exit status and the id that was saved
     */
    private function save(array $command): array
    {
        $process = (new ApplicationWorker(self::$candidate, 'bin/legacy-tree-save.php'))->run(
            json_encode(['database' => 'local'] + $command, JSON_THROW_ON_ERROR),
            ['KADUPUL_NATIVE_WORKER_TEST_SCHEMA' => $this->schema, 'KADUPUL_NATIVE_WORKER_TEST_POLLER' => '1']
        );
        self::assertSame('', $process->getErrorOutput());
        self::assertSame(1, preg_match('/^KADUPUL_TREE_SAVE_RESULT=(\{.+\})\n\z/', $process->getOutput(), $match), $process->getOutput());
        $answer = json_decode($match[1], true, 4, JSON_THROW_ON_ERROR);
        self::assertSame($process->getExitCode() === 0 ? 'ok' : 'failed', $answer['status']);

        return [(int) $process->getExitCode(), $answer['id']];
    }

    /** @return array<string, int> the position of each item of a branch, in their order */
    private function positions(int $parent, int $tree = self::TREE): array
    {
        $rows = $this->db->query("SELECT CASE WHEN host_id > 0 THEN CONCAT('device ', host_id) WHEN site_id > 0 THEN CONCAT('site ', site_id)
            WHEN local_graph_id > 0 THEN CONCAT('graph ', local_graph_id) ELSE title END, position
            FROM graph_tree_items WHERE graph_tree_id = $tree AND parent = $parent ORDER BY position, id")->fetchAll(\PDO::FETCH_KEY_PAIR);

        return array_map(intval(...), $rows);
    }

    /** @return list<array<string, ?string>> */
    private function items(): array
    {
        return $this->db->query('SELECT * FROM graph_tree_items ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
    }

    private function cell(string $sql): string
    {
        return (string) $this->db->query($sql)->fetchColumn();
    }
}
