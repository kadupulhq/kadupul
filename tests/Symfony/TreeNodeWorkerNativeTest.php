<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

require_once __DIR__ . '/NativeWorkerCandidate.php';
require_once __DIR__ . '/UnremovableWorkerBuffer.php';

use PHPUnit\Framework\TestCase;

/**
 * Runs the unchanged bin/legacy-tree-nodes.php against cacti.sql and compares it
 * with the item editor of the old tree.php: what an account sees, what each
 * change stores, and that a refused change stores nothing. Order is asserted
 * instead of position numbers, which are the store's own business.
 */
final class TreeNodeWorkerNativeTest extends TestCase
{
    use NativeWorkerCandidate;
    use UnremovableWorkerBuffer;

    private const int OPERATOR = 9;
    private const int TREE = 3;

    public static function setUpBeforeClass(): void
    {
        self::prepareCandidate('tree-node', 'bin/legacy-tree-nodes.php');
    }

    /**
     * Tree 3 is locked by its owner, account 9. Tree 4 is the same account's but
     * not locked, tree 5 may not be seen by it, tree 6 is account 1's and locked
     * by account 9. Device 6 and graph 22 may not be seen by account 9.
     */
    protected function setUp(): void
    {
        $this->createSchema('kadupul_tree_node_');
        $this->db->exec("REPLACE INTO settings (name, value) VALUES ('auth_method', '1'), ('graph_auth_method', '2'), ('autocomplete_rows', '30');
            INSERT INTO user_auth (id, username, password, realm, full_name, enabled, policy_graphs, policy_trees, policy_hosts, policy_graph_templates) VALUES (9, 'operator', '', 0, 'Operator', 'on', 1, 1, 1, 1);
            INSERT INTO user_auth_realm (user_id, realm_id) VALUES (9, 8), (9, 4);
            INSERT INTO user_auth_perms (user_id, item_id, type) VALUES (9, 22, 1), (9, 5, 2), (9, 6, 3);
            INSERT INTO sites (id, name, city) VALUES (3, 'Harbour <east>', 'Oslo');
            INSERT INTO host (id, site_id, host_template_id, description, hostname) VALUES (5, 3, 0, 'Alpha', 'alpha.example'), (6, 3, 0, 'Secret', 'secret.example'), (7, 1, 0, '', 'nameless.example');
            INSERT INTO graph_templates (id, hash, name, multiple, test_source) VALUES (1, '11111111111111111111111111111111', 'Traffic', '', '');
            INSERT INTO graph_local (id, graph_template_id, host_id, snmp_query_id, snmp_index) VALUES (21, 1, 5, 0, ''), (22, 1, 6, 0, ''), (23, 1, 7, 0, '');
            INSERT INTO graph_templates_graph (local_graph_id, graph_template_id, title, title_cache) VALUES (0, 1, 'Traffic', ''), (21, 1, 'a', 'Alpha <in>'), (22, 1, 's', 'Secret <in>'), (23, 1, '', '');
            INSERT INTO graph_tree (id, name, sort_type, user_id, locked, modified_by) VALUES (3, 'Main', 1, 9, 1, 9), (4, 'Unlocked', 1, 9, 0, 9), (5, 'Closed', 1, 9, 1, 9), (6, 'Foreign', 1, 1, 1, 9);
            INSERT INTO graph_tree_items (id, parent, position, graph_tree_id, title, host_id, site_id, local_graph_id, host_grouping_type, sort_children_type) VALUES
                (10, 0, 1, 3, 'North <hall>', 0, 0, 0, 1, 1), (11, 0, 2, 3, 'South', 0, 0, 0, 1, 4), (15, 0, 3, 3, '', 0, 3, 0, 1, 0),
                (12, 10, 1, 3, 'Racks', 0, 0, 0, 1, 3), (13, 10, 2, 3, '', 5, 0, 0, 2, 0), (16, 10, 3, 3, '', 6, 0, 0, 1, 0), (14, 10, 4, 3, '', 0, 0, 21, 1, 0),
                (18, 12, 1, 3, '', 7, 0, 0, 1, 2), (17, 11, 1, 3, '', 0, 0, 22, 1, 0), (19, 11, 2, 3, '', 0, 0, 23, 1, 0),
                (40, 0, 1, 4, 'Elsewhere', 0, 0, 0, 1, 0), (50, 0, 1, 5, 'Closed branch', 0, 0, 0, 1, 0), (60, 0, 1, 6, 'Foreign branch', 0, 0, 0, 1, 0)");
    }

    public function testTheItemListDescribesEachNodeTheAccountMaySee(): void
    {
        $item = static fn(string $id, string $node, string $parent, int $position, string $kind, string $label, string $sort, int $depth, string $grouping = 'hsgt'): array => [
            'id' => $id, 'node_id' => 'tbranch:' . $id . $node, 'parent' => $parent, 'position' => $position, 'kind' => $kind,
            'label' => $label, 'sort_type' => $sort, 'host_grouping' => $grouping, 'depth' => $depth,
        ];

        // The old editor left out device 6 and graph 22.
        self::assertSame([
            $item('10', '', '#', 1, 'branch', 'North <hall>', 'manual', 0),
            $item('12', '', 'tbranch:10', 1, 'branch', 'Racks', 'numeric', 1),
            $item('18', '_thost:7', 'tbranch:12', 1, 'device', 'Device #7', 'alpha', 2),
            $item('13', '_thost:5', 'tbranch:10', 2, 'device', 'Alpha (alpha.example)', 'inherit', 1, 'hsdq'),
            $item('14', '_tgraph:21', 'tbranch:10', 4, 'graph', 'Alpha <in>', 'inherit', 1),
            $item('11', '', '#', 2, 'branch', 'South', 'natural', 0),
            $item('19', '_tgraph:23', 'tbranch:11', 2, 'graph', 'Graph #23', 'inherit', 1),
            $item('15', '_tsite:3', '#', 3, 'site', 'Harbour <east>', 'inherit', 0),
        ], $this->ok('items', [])['items']);

        self::assertSame([], $this->ok('items', [], 1)['items'], 'a tree without items');
        // No unique key keeps a second row of settings away from a graph.
        $before = array_column($this->ok('items', [])['items'], 'id');
        $this->db->exec("INSERT INTO graph_templates_graph (local_graph_id, graph_template_id, title, title_cache) VALUES (21, 1, 'a', 'Alpha again')");
        self::assertSame($before, array_column($this->ok('items', [])['items'], 'id'), 'each item once');
        $this->db->exec("UPDATE sites SET name = ' ' WHERE id = 3");
        self::assertSame('Site #3', array_column($this->ok('items', [])['items'], 'label', 'id')['15']);
    }

    public function testEachLevelIsServedToTheTreeWidget(): void
    {
        $level = fn(string $node): array => preg_match_all("/id='([^']+)'[^>]*>([^<]*)</", $this->perform('get_node', ['node_id' => $node]), $found) ? array_combine($found[1], $found[2]) : [];

        self::assertSame(['tbranch:10' => 'North &lt;hall&gt;', 'tbranch:11' => 'South', 'tbranch:15_tsite:3' => 'Harbour &lt;east&gt;'], $level('#'));
        self::assertSame(['tbranch:12' => 'Racks', 'tbranch:13_thost:5' => 'Alpha', 'tbranch:14_tgraph:21' => 'Alpha &lt;in&gt;'], $level('tbranch:10'));
        self::assertSame(['tbranch:19_tgraph:23' => ''], $level('tbranch:11'), 'without the graph the account may not see');
        self::assertSame([], $level('tbranch:14_tgraph:21'));
        self::assertStringContainsString("id='tbranch:40'", $this->ok('perform', ['node_action' => 'get_node', 'node_id' => '#'], 4)['body'], 'reading needs no lock');
    }

    public function testTheSearchPaneOffersWhatTheAccountMayPlace(): void
    {
        $offered = fn(string $kind, array $filters = []): array => array_column($this->ok('available', ['kind' => $kind] + $filters)['items'], 'label', 'node_id');

        self::assertSame(['tsite:2' => 'Core', 'tsite:1' => 'Edge', 'tsite:3' => 'Harbour <east>'], $offered('sites'));
        self::assertSame(['tsite:3' => 'Harbour <east>'], $offered('sites', ['filter' => 'oslo']), 'by city');
        self::assertSame(['thost:7' => ' (nameless.example)', 'thost:5' => 'Alpha (alpha.example)'], $offered('hosts'));
        self::assertSame(['thost:5' => 'Alpha (alpha.example)'], $offered('hosts', ['site_id' => '3, 3']));
        self::assertSame([], $offered('hosts', ['site_id' => '2', 'filter' => 'alpha']));
        self::assertSame(['tgraph:23' => '', 'tgraph:21' => 'Alpha <in>'], $offered('graphs'));
        self::assertSame(['tgraph:21' => 'Alpha <in>'], $offered('graphs', ['site_id' => '3']));
        self::assertSame(['tgraph:23' => ''], $offered('graphs', ['host_id' => '7', 'filter' => 'traf']), 'by template name');
        self::assertSame([], $offered('graphs', ['filter' => '%']), 'a wildcard is an ordinary character');
        self::assertSame(
            "<ul><li id='thost:5' data-jstree='{ \"type\" : \"device\"}'>Alpha (alpha.example)</li></ul>\n",
            $this->ok('available', ['kind' => 'hosts', 'filter' => 'alpha'])['html']
        );

        $this->db->exec("UPDATE settings SET value = '1' WHERE name = 'autocomplete_rows'");
        self::assertSame([1, 1, 1], [count($offered('sites')), count($offered('hosts')), count($offered('graphs'))]);
        $this->db->exec("UPDATE settings SET value = '0' WHERE name = 'autocomplete_rows'");
        self::assertCount(3, $offered('sites'), 'an unusable limit reads as the default');

        foreach ([['kind' => 'reports'], [], ['kind' => 'hosts', 'site_id' => '1,x'], ['kind' => 'graphs', 'host_id' => '16777216']] as $payload) {
            [$status, $answer] = $this->worker('available', $payload);
            self::assertSame([1, 'invalid'], [$status, $answer['status']], json_encode($payload, JSON_THROW_ON_ERROR));
        }
    }

    public function testABranchIsAddedRenamedAndRemovedWithItsContent(): void
    {
        $created = json_decode($this->perform('create_node', ['node_id' => 'tbranch:10', 'text' => 'Racks']), true, 8, JSON_THROW_ON_ERROR);
        self::assertSame('Racks (1)', $created['text'], 'a title is unique in its branch');
        self::assertSame('New Branch', json_decode($this->perform('create_node', ['node_id' => '#', 'text' => '']), true, 8, JSON_THROW_ON_ERROR)['text']);
        self::assertContains($created['text'], $this->children(10));
        self::assertContains('New Branch', $this->children(0));

        self::assertSame(['id' => $created['id'], 'result' => 'true'], json_decode($this->perform('rename_node', ['node_id' => $created['id'], 'text' => 'Cages "B"']), true, 8, JSON_THROW_ON_ERROR));
        self::assertContains('Cages "B"', $this->children(10));

        $this->perform('delete_node', ['node_id' => 'tbranch:13_thost:5']);
        self::assertNotContains('device 5', $this->children(10));
        $this->perform('delete_node', ['node_id' => 'tbranch:10']);
        self::assertNotContains('North <hall>', $this->children(0));
        self::assertSame('0', $this->cell('SELECT COUNT(*) FROM graph_tree_items WHERE id IN (10, 12, 14, 16, 18)'), 'every node below the branch');
        self::assertSame('3', $this->cell('SELECT COUNT(*) FROM graph_tree_items WHERE id IN (40, 50, 60)'), 'other trees');
    }

    public function testDevicesGraphsAndSitesArePlacedMovedAndKeptUnique(): void
    {
        $id = static fn(string $body): string => (string) json_decode($body, true, 8, JSON_THROW_ON_ERROR)['id'];
        $device = $id($this->perform('copy_node', ['node_id' => 'thost:5', 'parent' => 'tbranch:11']));
        $this->perform('copy_node', ['node_id' => 'tsite:1', 'parent' => 'tbranch:11']);
        $this->perform('copy_node', ['node_id' => 'tbranch:14_tgraph:21', 'parent' => 'tbranch:11']);
        self::assertSame(['device 5', 'graph 21', 'graph 22', 'graph 23', 'site 1'], $this->children(11, true));
        self::assertContains('graph 21', $this->children(10), 'a copy leaves the original');

        // A second copy into the same branch names the node that is there.
        self::assertSame($device, $this->perform('copy_node', ['node_id' => 'thost:5', 'parent' => 'tbranch:11']));
        self::assertCount(5, $this->children(11));

        $this->perform('move_node', ['node_id' => $device . '_thost:5', 'parent' => 'tbranch:12']);
        self::assertSame(['device 5', 'device 7'], $this->children(12, true));
        self::assertNotContains('device 5', $this->children(11));
        $this->perform('move_node', ['node_id' => 'tbranch:12', 'parent' => '#']);
        self::assertContains('Racks', $this->children(0));
        self::assertSame(['device 5', 'device 7'], $this->children(12, true), 'a branch moves with its content');
        $this->perform('move_node', ['node_id' => 'tbranch:11', 'parent' => '#', 'position' => 0]);
        self::assertSame(['South', 'North <hall>'], array_values(array_intersect($this->children(0), ['North <hall>', 'South'])));
    }

    public function testTheSortingTypesAreReadStoredAndApplied(): void
    {
        self::assertSame(['hsgt', 'hsdq'], [$this->perform('get_host_sort', ['node_id' => 'tbranch:10']), $this->perform('get_host_sort', ['node_id' => 'tbranch:13_thost:5'])]);
        foreach (['hsdq' => '2', 'hsgt' => '1'] as $type => $stored) {
            $this->perform('set_host_sort', ['node_id' => 'tbranch:10', 'type' => $type]);
            self::assertSame($stored, $this->cell('SELECT host_grouping_type FROM graph_tree_items WHERE id = 10'));
        }

        $this->db->exec("INSERT INTO graph_tree_items (id, parent, position, graph_tree_id, title, sort_children_type) VALUES (70, 40, 1, 3, 'x', 0), (30, 0, 9, 3, 'Sorted', 0), (31, 30, 1, 3, 'b10', 0), (32, 30, 2, 3, 'b9', 0), (33, 30, 3, 3, 'a1', 0)");
        $orders = ['alpha' => ['a1', 'b10', 'b9'], 'natural' => ['a1', 'b9', 'b10'], 'numeric' => null, 'manual' => null, 'inherit' => null];
        foreach ($orders as $type => $order) {
            $this->perform('set_branch_sort', ['node_id' => 'tbranch:30', 'type' => $type]);
            self::assertSame($type, $this->perform('get_branch_sort', ['node_id' => 'tbranch:30']));
            if ($order !== null) {
                self::assertSame($order, $this->children(30), $type);
            }
        }

        $before = $this->items();
        $this->perform('set_branch_sort', ['node_id' => 'tbranch:30', 'type' => 'random']);
        self::assertSame($before, $this->items(), 'an unknown order stores nothing');
        $this->db->exec('UPDATE graph_tree_items SET sort_children_type = 9 WHERE id = 30');
        foreach (['tbranch:30' => 'an unknown stored order', 'tbranch:999' => 'a branch that is gone', 'thost:5' => 'no branch at all'] as $node => $case) {
            self::assertSame('', $this->perform('get_branch_sort', ['node_id' => $node]), $case);
        }
        self::assertSame('', $this->perform('get_host_sort', ['node_id' => 'tbranch:999']));
    }

    public function testAChangeNeedsAVisibleTreeThatTheActorLockedAndMayEdit(): void
    {
        $before = $this->items();
        $rename = fn(int $tree, int $branch, int $actor = self::OPERATOR, string $poller = '1'): array => [
            $this->worker('perform', ['node_action' => 'rename_node', 'node_id' => 'tbranch:' . $branch, 'text' => 'Changed'], $tree, $actor, $poller)[1]['status'], $this->items() === $before,
        ];

        self::assertSame(['denied', true], $rename(4, 40), 'a tree that is not locked');
        self::assertSame(['denied', true], $rename(5, 50), 'a tree the account may not see');
        self::assertSame(['denied', true], $rename(6, 60), 'a tree of another account');
        self::assertSame(['denied', true], $rename(99, 40), 'a tree that is gone');
        self::assertSame(['failed', true], $rename(3, 10, self::OPERATOR, '2'), 'a collector');
        $this->db->exec('UPDATE graph_tree SET modified_by = 1 WHERE id = 3');
        self::assertSame(['denied', true], $rename(3, 10), 'a tree another account locked');
        $this->db->exec('UPDATE graph_tree SET modified_by = 9 WHERE id = 3; DELETE FROM user_auth_realm WHERE user_id = 9 AND realm_id = 4');
        self::assertSame(['denied', true], $rename(3, 10), 'an account without tree management');
        self::assertSame('denied', $this->worker('items', [])[1]['status']);

        // User management may edit the trees of other accounts, as in the old page.
        $this->db->exec('INSERT INTO user_auth_realm (user_id, realm_id) VALUES (9, 4), (9, 1)');
        self::assertSame(['ok', false], $rename(6, 60));
    }

    public function testANodeOfAnotherTreeIsLeftAlone(): void
    {
        $before = $this->items();
        foreach ([
            'move out of another tree' => ['move_node', ['node_id' => 'tbranch:40', 'parent' => 'tbranch:10']],
            'move into another tree' => ['move_node', ['node_id' => 'tbranch:10', 'parent' => 'tbranch:40']],
            'copy into another tree' => ['copy_node', ['node_id' => 'thost:5', 'parent' => 'tbranch:40']],
            'create in another tree' => ['create_node', ['node_id' => 'tbranch:40', 'text' => 'New']],
            'delete from another tree' => ['delete_node', ['node_id' => 'tbranch:40']],
            'a device the account may not see' => ['copy_node', ['node_id' => 'thost:6', 'parent' => 'tbranch:11']],
            'a graph the account may not see' => ['copy_node', ['node_id' => 'tgraph:22', 'parent' => 'tbranch:10']],
            'the grouping of a hidden tree' => ['set_host_sort', ['node_id' => 'tbranch:50', 'type' => 'hsdq']],
            'the order of a hidden tree' => ['set_branch_sort', ['node_id' => 'tbranch:50', 'type' => 'alpha']],
            'the order of no branch' => ['set_branch_sort', ['node_id' => 'thost:5', 'type' => 'alpha']],
        ] as $case => [$action, $payload]) {
            [, $answer] = $this->worker('perform', ['node_action' => $action] + $payload);
            self::assertContains($answer['status'], ['ok', 'denied'], $case . ': left alone or refused, not failed');
            self::assertSame('', $answer['result']['body'] ?? '', $case);
            self::assertSame($before, $this->items(), $case);
        }
        $this->perform('rename_node', ['node_id' => 'tbranch:10', 'text' => 'Changed']);
        self::assertNotSame($before, $this->items(), 'the same account may change the tree itself');
    }

    public function testAFailureStoresNothingAndSaysSo(): void
    {
        $before = $this->items();
        self::assertSame([1, 'invalid'], $this->outcome('explode', []));
        self::assertSame([1, 'invalid'], $this->outcome('perform', ['node_action' => 'explode', 'node_id' => 'tbranch:10']));

        $this->db->exec("CREATE TRIGGER refuse_write BEFORE UPDATE ON graph_tree_items FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused'");
        self::assertSame([1, 'failed'], $this->outcome('perform', ['node_action' => 'create_node', 'node_id' => '#', 'text' => 'New']));
        self::assertSame($before, $this->items(), 'the inserted branch is rolled back');
        self::assertSame([1, 'failed'], self::withUnremovableBuffer(fn(): array => $this->outcome('items', [])));
        $this->db->exec('RENAME TABLE host TO unreadable');
        self::assertSame([[1, 'failed'], [1, 'failed']], [$this->outcome('items', []), $this->outcome('available', ['kind' => 'hosts'])], 'a failed read is not an empty list');
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{int, string}
     */
    private function outcome(string $action, array $payload): array
    {
        [$status, $answer] = $this->worker($action, $payload);

        return [$status, $answer['status']];
    }

    /** @param array<string, mixed> $payload */
    private function perform(string $action, array $payload): string
    {
        return $this->ok('perform', ['node_action' => $action] + $payload)['body'];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function ok(string $action, array $payload, int $tree = self::TREE): array
    {
        [$status, $answer] = $this->worker($action, $payload, $tree);
        self::assertSame([0, 'ok'], [$status, $answer['status']], json_encode($answer, JSON_THROW_ON_ERROR));

        return $answer['result'];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{int, array<string, mixed>}
     */
    private function worker(string $action, array $payload, int $tree = self::TREE, int $actor = self::OPERATOR, string $poller = '1'): array
    {
        return $this->runWorker('bin/legacy-tree-nodes.php', 'KADUPUL_TREE_NODE_RESULT', $actor, $action, $payload, $tree, $poller);
    }

    /** @return list<string> the titles, devices, graphs and sites of a branch of tree 3 in their order */
    private function children(int $parent, bool $sorted = false): array
    {
        $names = $this->db->query("SELECT CASE WHEN host_id > 0 THEN CONCAT('device ', host_id) WHEN site_id > 0 THEN CONCAT('site ', site_id)
            WHEN local_graph_id > 0 THEN CONCAT('graph ', local_graph_id) ELSE title END
            FROM graph_tree_items WHERE graph_tree_id = 3 AND parent = $parent ORDER BY position, id")->fetchAll(\PDO::FETCH_COLUMN);
        if ($sorted) {
            sort($names);
        }

        return $names;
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
