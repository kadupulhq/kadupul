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
abstract class TreeNodeWorkerNativeFixture extends TestCase
{
    use NativeWorkerCandidate;

    use UnremovableWorkerBuffer;

    protected const int OPERATOR = 9;

    protected const int TREE = 3;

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

    /**
     * @param array<string, mixed> $payload
     * @return array{int, string}
     */
    protected function outcome(string $action, array $payload): array
    {
        [$status, $answer] = $this->worker($action, $payload);

        return [$status, $answer['status']];
    }

    /** @param array<string, mixed> $payload */
    protected function perform(string $action, array $payload): string
    {
        return $this->ok('perform', ['node_action' => $action] + $payload)['body'];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    protected function ok(string $action, array $payload, int $tree = self::TREE): array
    {
        [$status, $answer] = $this->worker($action, $payload, $tree);
        self::assertSame([0, 'ok'], [$status, $answer['status']], json_encode($answer, JSON_THROW_ON_ERROR));

        return $answer['result'];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{int, array<string, mixed>}
     */
    protected function worker(string $action, array $payload, int $tree = self::TREE, int $actor = self::OPERATOR, string $poller = '1'): array
    {
        return $this->runWorker('bin/legacy-tree-nodes.php', 'KADUPUL_TREE_NODE_RESULT', $actor, $action, $payload, $tree, $poller);
    }

    /** @return list<string> the titles, devices, graphs and sites of a branch of tree 3 in their order */
    protected function children(int $parent, bool $sorted = false): array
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
    protected function items(): array
    {
        return $this->db->query('SELECT * FROM graph_tree_items ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
    }

    protected function cell(string $sql): string
    {
        return (string) $this->db->query($sql)->fetchColumn();
    }
}

pest()->extend(TreeNodeWorkerNativeFixture::class);

test('the item list describes each node the account may see', function (): void {
    $item = static fn(string $id, string $node, string $parent, int $position, string $kind, string $label, string $sort, int $depth, string $grouping = 'hsgt'): array => [
        'id' => $id, 'node_id' => 'tbranch:' . $id . $node, 'parent' => $parent, 'position' => $position, 'kind' => $kind,
        'label' => $label, 'sort_type' => $sort, 'host_grouping' => $grouping, 'depth' => $depth,
    ];

    // The old editor left out device 6 and graph 22.
    expect($this->ok('items', [])['items'])->toBe([
        $item('10', '', '#', 1, 'branch', 'North <hall>', 'manual', 0),
        $item('12', '', 'tbranch:10', 1, 'branch', 'Racks', 'numeric', 1),
        $item('18', '_thost:7', 'tbranch:12', 1, 'device', 'Device #7', 'alpha', 2),
        $item('13', '_thost:5', 'tbranch:10', 2, 'device', 'Alpha (alpha.example)', 'inherit', 1, 'hsdq'),
        $item('14', '_tgraph:21', 'tbranch:10', 4, 'graph', 'Alpha <in>', 'inherit', 1),
        $item('11', '', '#', 2, 'branch', 'South', 'natural', 0),
        $item('19', '_tgraph:23', 'tbranch:11', 2, 'graph', 'Graph #23', 'inherit', 1),
        $item('15', '_tsite:3', '#', 3, 'site', 'Harbour <east>', 'inherit', 0),
    ]);

    expect($this->ok('items', [], 1)['items'])->toBe([], 'a tree without items');
    // No unique key keeps a second row of settings away from a graph.
    $before = array_column($this->ok('items', [])['items'], 'id');
    $this->db->exec("INSERT INTO graph_templates_graph (local_graph_id, graph_template_id, title, title_cache) VALUES (21, 1, 'a', 'Alpha again')");
    expect(array_column($this->ok('items', [])['items'], 'id'))->toBe($before, 'each item once');
    $this->db->exec("UPDATE sites SET name = ' ' WHERE id = 3");
    expect(array_column($this->ok('items', [])['items'], 'label', 'id')['15'])->toBe('Site #3');
});

test('each level is served to the tree widget', function (): void {
    $level = fn(string $node): array => preg_match_all("/id='([^']+)'[^>]*>([^<]*)</", $this->perform('get_node', ['node_id' => $node]), $found) ? array_combine($found[1], $found[2]) : [];

    expect($level('#'))->toBe(['tbranch:10' => 'North &lt;hall&gt;', 'tbranch:11' => 'South', 'tbranch:15_tsite:3' => 'Harbour &lt;east&gt;']);
    expect($level('tbranch:10'))->toBe(['tbranch:12' => 'Racks', 'tbranch:13_thost:5' => 'Alpha', 'tbranch:14_tgraph:21' => 'Alpha &lt;in&gt;']);
    expect($level('tbranch:11'))->toBe(['tbranch:19_tgraph:23' => ''], 'without the graph the account may not see');
    expect($level('tbranch:14_tgraph:21'))->toBe([]);
    self::assertStringContainsString("id='tbranch:40'", $this->ok('perform', ['node_action' => 'get_node', 'node_id' => '#'], 4)['body'], 'reading needs no lock');
});

test('the search pane offers what the account may place', function (): void {
    $offered = fn(string $kind, array $filters = []): array => array_column($this->ok('available', ['kind' => $kind] + $filters)['items'], 'label', 'node_id');

    expect($offered('sites'))->toBe(['tsite:2' => 'Core', 'tsite:1' => 'Edge', 'tsite:3' => 'Harbour <east>']);
    expect($offered('sites', ['filter' => 'oslo']))->toBe(['tsite:3' => 'Harbour <east>'], 'by city');
    expect($offered('hosts'))->toBe(['thost:7' => ' (nameless.example)', 'thost:5' => 'Alpha (alpha.example)']);
    expect($offered('hosts', ['site_id' => '3, 3']))->toBe(['thost:5' => 'Alpha (alpha.example)']);
    expect($offered('hosts', ['site_id' => '2', 'filter' => 'alpha']))->toBe([]);
    expect($offered('graphs'))->toBe(['tgraph:23' => '', 'tgraph:21' => 'Alpha <in>']);
    expect($offered('graphs', ['site_id' => '3']))->toBe(['tgraph:21' => 'Alpha <in>']);
    expect($offered('graphs', ['host_id' => '7', 'filter' => 'traf']))->toBe(['tgraph:23' => ''], 'by template name');
    expect($offered('graphs', ['filter' => '%']))->toBe([], 'a wildcard is an ordinary character');
    expect($this->ok('available', ['kind' => 'hosts', 'filter' => 'alpha'])['html'])->toBe("<ul><li id='thost:5' data-jstree='{ \"type\" : \"device\"}'>Alpha (alpha.example)</li></ul>\n");

    $this->db->exec("UPDATE settings SET value = '1' WHERE name = 'autocomplete_rows'");
    expect([count($offered('sites')), count($offered('hosts')), count($offered('graphs'))])->toBe([1, 1, 1]);
    $this->db->exec("UPDATE settings SET value = '0' WHERE name = 'autocomplete_rows'");
    expect($offered('sites'))->toHaveCount(3, 'an unusable limit reads as the default');

    foreach ([['kind' => 'reports'], [], ['kind' => 'hosts', 'site_id' => '1,x'], ['kind' => 'graphs', 'host_id' => '16777216']] as $payload) {
        [$status, $answer] = $this->worker('available', $payload);
        expect([$status, $answer['status']])->toBe([1, 'invalid'], json_encode($payload, JSON_THROW_ON_ERROR));
    }
});

test('a branch is added renamed and removed with its content', function (): void {
    $created = json_decode($this->perform('create_node', ['node_id' => 'tbranch:10', 'text' => 'Racks']), true, 8, JSON_THROW_ON_ERROR);
    expect($created['text'])->toBe('Racks (1)', 'a title is unique in its branch');
    expect(json_decode($this->perform('create_node', ['node_id' => '#', 'text' => '']), true, 8, JSON_THROW_ON_ERROR)['text'])->toBe('New Branch');
    self::assertContains($created['text'], $this->children(10));
    self::assertContains('New Branch', $this->children(0));

    expect(json_decode($this->perform('rename_node', ['node_id' => $created['id'], 'text' => 'Cages "B"']), true, 8, JSON_THROW_ON_ERROR))->toBe(['id' => $created['id'], 'result' => 'true']);
    self::assertContains('Cages "B"', $this->children(10));

    $this->perform('delete_node', ['node_id' => 'tbranch:13_thost:5']);
    self::assertNotContains('device 5', $this->children(10));
    $this->perform('delete_node', ['node_id' => 'tbranch:10']);
    self::assertNotContains('North <hall>', $this->children(0));
    expect($this->cell('SELECT COUNT(*) FROM graph_tree_items WHERE id IN (10, 12, 14, 16, 18)'))->toBe('0', 'every node below the branch');
    expect($this->cell('SELECT COUNT(*) FROM graph_tree_items WHERE id IN (40, 50, 60)'))->toBe('3', 'other trees');
});

test('devices graphs and sites are placed moved and kept unique', function (): void {
    $id = static fn(string $body): string => (string) json_decode($body, true, 8, JSON_THROW_ON_ERROR)['id'];
    $device = $id($this->perform('copy_node', ['node_id' => 'thost:5', 'parent' => 'tbranch:11']));
    $this->perform('copy_node', ['node_id' => 'tsite:1', 'parent' => 'tbranch:11']);
    $this->perform('copy_node', ['node_id' => 'tbranch:14_tgraph:21', 'parent' => 'tbranch:11']);
    expect($this->children(11, true))->toBe(['device 5', 'graph 21', 'graph 22', 'graph 23', 'site 1']);
    self::assertContains('graph 21', $this->children(10), 'a copy leaves the original');

    // A second copy into the same branch names the node that is there.
    expect($this->perform('copy_node', ['node_id' => 'thost:5', 'parent' => 'tbranch:11']))->toBe($device);
    expect($this->children(11))->toHaveCount(5);

    $this->perform('move_node', ['node_id' => $device . '_thost:5', 'parent' => 'tbranch:12']);
    expect($this->children(12, true))->toBe(['device 5', 'device 7']);
    self::assertNotContains('device 5', $this->children(11));
    $this->perform('move_node', ['node_id' => 'tbranch:12', 'parent' => '#']);
    self::assertContains('Racks', $this->children(0));
    expect($this->children(12, true))->toBe(['device 5', 'device 7'], 'a branch moves with its content');
    $this->perform('move_node', ['node_id' => 'tbranch:11', 'parent' => '#', 'position' => 0]);
    expect(array_values(array_intersect($this->children(0), ['North <hall>', 'South'])))->toBe(['South', 'North <hall>']);
});

test('the sorting types are read stored and applied', function (): void {
    expect([$this->perform('get_host_sort', ['node_id' => 'tbranch:10']), $this->perform('get_host_sort', ['node_id' => 'tbranch:13_thost:5'])])->toBe(['hsgt', 'hsdq']);
    foreach (['hsdq' => '2', 'hsgt' => '1'] as $type => $stored) {
        $this->perform('set_host_sort', ['node_id' => 'tbranch:10', 'type' => $type]);
        expect($this->cell('SELECT host_grouping_type FROM graph_tree_items WHERE id = 10'))->toBe($stored);
    }

    $this->db->exec("INSERT INTO graph_tree_items (id, parent, position, graph_tree_id, title, sort_children_type) VALUES (70, 40, 1, 3, 'x', 0), (30, 0, 9, 3, 'Sorted', 0), (31, 30, 1, 3, 'b10', 0), (32, 30, 2, 3, 'b9', 0), (33, 30, 3, 3, 'a1', 0)");
    $orders = ['alpha' => ['a1', 'b10', 'b9'], 'natural' => ['a1', 'b9', 'b10'], 'numeric' => null, 'manual' => null, 'inherit' => null];
    foreach ($orders as $type => $order) {
        $this->perform('set_branch_sort', ['node_id' => 'tbranch:30', 'type' => $type]);
        expect($this->perform('get_branch_sort', ['node_id' => 'tbranch:30']))->toBe($type);
        if ($order !== null) {
            expect($this->children(30))->toBe($order, $type);
        }
    }

    $before = $this->items();
    $this->perform('set_branch_sort', ['node_id' => 'tbranch:30', 'type' => 'random']);
    expect($this->items())->toBe($before, 'an unknown order stores nothing');
    $this->db->exec('UPDATE graph_tree_items SET sort_children_type = 9 WHERE id = 30');
    foreach (['tbranch:30' => 'an unknown stored order', 'tbranch:999' => 'a branch that is gone', 'thost:5' => 'no branch at all'] as $node => $case) {
        expect($this->perform('get_branch_sort', ['node_id' => $node]))->toBe('', $case);
    }
    expect($this->perform('get_host_sort', ['node_id' => 'tbranch:999']))->toBe('');
});

test('a change needs a visible tree that the actor locked and may edit', function (): void {
    $before = $this->items();
    $rename = fn(int $tree, int $branch, int $actor = self::OPERATOR, string $poller = '1'): array => [
        $this->worker('perform', ['node_action' => 'rename_node', 'node_id' => 'tbranch:' . $branch, 'text' => 'Changed'], $tree, $actor, $poller)[1]['status'], $this->items() === $before,
    ];

    expect($rename(4, 40))->toBe(['denied', true], 'a tree that is not locked');
    expect($rename(5, 50))->toBe(['denied', true], 'a tree the account may not see');
    expect($rename(6, 60))->toBe(['denied', true], 'a tree of another account');
    expect($rename(99, 40))->toBe(['denied', true], 'a tree that is gone');
    expect($rename(3, 10, self::OPERATOR, '2'))->toBe(['failed', true], 'a collector');
    $this->db->exec('UPDATE graph_tree SET modified_by = 1 WHERE id = 3');
    expect($rename(3, 10))->toBe(['denied', true], 'a tree another account locked');
    $this->db->exec('UPDATE graph_tree SET modified_by = 9 WHERE id = 3; DELETE FROM user_auth_realm WHERE user_id = 9 AND realm_id = 4');
    expect($rename(3, 10))->toBe(['denied', true], 'an account without tree management');
    expect($this->worker('items', [])[1]['status'])->toBe('denied');

    // User management may edit the trees of other accounts, as in the old page.
    $this->db->exec('INSERT INTO user_auth_realm (user_id, realm_id) VALUES (9, 4), (9, 1)');
    expect($rename(6, 60))->toBe(['ok', false]);
});

test('a node of another tree is left alone', function (): void {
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
        expect($answer['result']['body'] ?? '')->toBe('', $case);
        expect($this->items())->toBe($before, $case);
    }
    $this->perform('rename_node', ['node_id' => 'tbranch:10', 'text' => 'Changed']);
    self::assertNotSame($before, $this->items(), 'the same account may change the tree itself');
});

test('a failure stores nothing and says so', function (): void {
    $before = $this->items();
    expect($this->outcome('explode', []))->toBe([1, 'invalid']);
    expect($this->outcome('perform', ['node_action' => 'explode', 'node_id' => 'tbranch:10']))->toBe([1, 'invalid']);

    $this->db->exec("CREATE TRIGGER refuse_write BEFORE UPDATE ON graph_tree_items FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused'");
    expect($this->outcome('perform', ['node_action' => 'create_node', 'node_id' => '#', 'text' => 'New']))->toBe([1, 'failed']);
    expect($this->items())->toBe($before, 'the inserted branch is rolled back');
    expect(self::withUnremovableBuffer(fn(): array => $this->outcome('items', [])))->toBe([1, 'failed']);
    $this->db->exec('RENAME TABLE host TO unreadable');
    expect([$this->outcome('items', []), $this->outcome('available', ['kind' => 'hosts'])])->toBe([[1, 'failed'], [1, 'failed']], 'a failed read is not an empty list');
});
