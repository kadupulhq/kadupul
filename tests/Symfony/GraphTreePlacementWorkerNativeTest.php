<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

require_once __DIR__ . '/NativeWorkerCandidate.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Runs the unchanged graph and aggregate graph workers against cacti.sql for
 * their "place on tree" action, and the tree rules that place a graph. Both
 * editors must offer the same trees, refuse the same places and leave no graph
 * behind when one of them could not be stored. A plugin of the copy calls the
 * tree library itself, which the editors do only after their own checks.
 */
final class GraphTreePlacementWorkerNativeTest extends TestCase
{
    use NativeWorkerCandidate;

    public static function setUpBeforeClass(): void
    {
        self::prepareCandidate('tree-placement', 'bin/legacy-graph-editor.php');
        if (self::$candidate !== '') {
            mkdir(self::$candidate . '/plugins/treeprobe', 0700, true);
            file_put_contents(self::$candidate . '/plugins/treeprobe/setup.php', <<<'PHP'
                <?php
                function treeprobe_bottom(array $action): array
                {
                    global $config;

                    include_once($config['library_path'] . '/reports.php');
                    foreach (db_fetch_assoc('SELECT * FROM probe_calls ORDER BY id') as $call) {
                        ob_start();
                        $result = $call['name'](...json_decode($call['arguments'], true));
                        db_execute_prepared('UPDATE probe_calls SET output = ?, result = ? WHERE id = ?', [ob_get_clean(), json_encode($result), $call['id']]);
                    }

                    return $action;
                }
                PHP);
        }
    }

    /**
     * Graphs 101 and 102 are ordinary graphs of device 12, and 103 and 104 are
     * aggregate graphs. Account 9 locked tree 4, account 1 locked tree 5, and
     * tree 6 may not be seen by account 9. Branches 20 to 22 never reach a root.
     */
    protected function setUp(): void
    {
        $this->createSchema('kadupul_graph_editor_');
        $this->db->exec("REPLACE INTO settings (name, value) VALUES ('auth_method', '1'), ('graph_auth_method', '1');
            INSERT INTO user_auth (id, username, password, realm, full_name, enabled) VALUES (9, 'operator', '', 0, 'Operator', 'on');
            INSERT INTO user_auth_realm (user_id, realm_id) VALUES (9, 8), (9, 5);
            INSERT INTO user_auth_perms (user_id, item_id, type) VALUES (9, 6, 2);
            INSERT INTO host (id, description, hostname) VALUES (12, 'Core', 'core.invalid');
            INSERT INTO graph_local (id, host_id, graph_template_id, snmp_query_id, snmp_index) VALUES (101, 12, 0, 0, ''), (102, 12, 0, 0, ''), (103, 0, 0, 0, ''), (104, 0, 0, 0, '');
            INSERT INTO graph_templates_graph (local_graph_id, graph_template_id, title, title_cache) VALUES (101, 0, 'b', 'b'), (102, 0, 'a', 'a'), (103, 0, 'b', 'b'), (104, 0, 'a', 'a');
            INSERT INTO aggregate_graphs (id, aggregate_template_id, local_graph_id, title_format, graph_template_id, gprint_prefix, graph_type, total, total_type, total_prefix, order_type, user_id) VALUES
                (30, 0, 103, 'b', 0, '', 0, 1, 0, '', 1, 9), (31, 0, 104, 'a', 0, '', 0, 1, 0, '', 1, 9);
            DELETE FROM graph_tree_items;
            DELETE FROM graph_tree;
            INSERT INTO graph_tree (id, name, sort_type, sequence, user_id, locked, modified_by) VALUES (3, 'Main', 2, 1, 1, 0, 1), (4, 'Mine', 1, 2, 9, 1, 9), (5, 'Theirs', 1, 3, 1, 1, 1), (6, 'Hidden', 1, 4, 1, 0, 1);
            INSERT INTO graph_tree_items (id, parent, position, graph_tree_id, title, host_id) VALUES
                (10, 0, 1, 3, 'North', 0), (11, 10, 1, 3, 'Racks', 0), (12, 0, 2, 3, '', 12), (13, 0, 3, 3, ' ', 0), (40, 0, 1, 4, 'Elsewhere', 0), (50, 0, 1, 5, 'Theirs', 0),
                (20, 21, 1, 3, 'Ring a', 0), (21, 20, 1, 3, 'Ring b', 0), (22, 22, 1, 3, 'Holds itself', 0)");
    }

    /** @return iterable<string, array{'graph'|'aggregate', list<int>, string, string}> the editor, two graphs of it, and the status and message for an unusable branch */
    public static function editors(): iterable
    {
        yield 'graphs' => ['graph', [101, 102], 'rejected', 'The selected destination branch does not belong to the chosen Tree.'];
        yield 'aggregate graphs' => ['aggregate', [103, 104], 'invalid', 'Choose one of the offered destination branches.'];
    }

    /** @param list<int> $graphs */
    #[DataProvider('editors')]
    public function testGraphsArePlacedOnceInABranchThatTheEditorOffers(string $editor, array $graphs, string $refused, string $refusal): void
    {
        [$trees, $branches, $revisions] = $this->offered($editor, $graphs);
        self::assertSame([3 => 'Main', 4 => 'Mine'], $trees, 'not a tree that another account edits or that is hidden');
        self::assertSame($editor === 'graph' ? [0 => '[Root]', 10 => 'North', 11 => 'North / Racks'] : [0 => '[Root]', 10 => '- North', 11 => '- - Racks'], $branches);

        self::assertSame([0, 'ok'], array_slice($this->place($editor, $revisions, 3, 11), 0, 2));
        self::assertSame([(string) $graphs[1] => '1', (string) $graphs[0] => '2'], $this->placed(11), 'sorted by title, as the tree asks');
        $before = $this->items();
        self::assertSame([0, 'ok'], array_slice($this->place($editor, $revisions, 3, 11), 0, 2));
        self::assertSame($before, $this->items(), 'graphs that are there already');
        self::assertSame([0, 'ok'], array_slice($this->place($editor, $revisions, 4, 0), 0, 2));
        self::assertSame([(string) $graphs[0] => '2', (string) $graphs[1] => '3'], $this->placed(0), 'at the end of the root, in the order given');

        $before = $this->items();
        foreach ([
            'below the root' => [3, -1, 'tree_item_id'], 'a branch of another tree' => [3, 40, 'tree_item_id'], 'a device' => [3, 12, 'tree_item_id'],
            'a branch without a title' => [3, 13, 'tree_item_id'], 'a tree that another account edits' => [5, 50, 'tree_id'],
        ] as $case => [$tree, $branch, $field]) {
            [$status, $answer, $result] = $this->place($editor, $revisions, $tree, $branch);
            self::assertSame([1, $refused], [$status, $answer], $case);
            self::assertSame([$field === 'tree_id' ? 'Another user has locked this tree. Unlock it before placing graphs.' : $refusal, $field], [$result['message'], $result['field']], $case);
        }
        foreach (['a hidden tree' => 6, 'a missing tree' => 99, 'no tree' => 0] as $case => $tree) {
            self::assertSame([1, 'denied'], array_slice($this->place($editor, $revisions, $tree, 0), 0, 2), $case);
        }
        self::assertSame($before, $this->items());

        // The first graph is stored and the second refused, so neither may stay.
        $this->db->exec("CREATE TRIGGER refuse_write BEFORE INSERT ON graph_tree_items FOR EACH ROW BEGIN IF NEW.local_graph_id = $graphs[1] THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused'; END IF; END");
        self::assertSame([1, 'failed'], array_slice($this->place($editor, $revisions, 3, 10), 0, 2));
        self::assertSame($before, $this->items());
        // A column that an incomplete upgrade did not add makes the save answer false, without a database error.
        $this->db->exec('DROP TRIGGER refuse_write; ALTER TABLE graph_tree_items DROP COLUMN host_grouping_type');
        $before = $this->items();
        self::assertSame([1, 'failed'], array_slice($this->place($editor, $revisions, 3, 10), 0, 2));
        self::assertSame($before, $this->items());
    }

    public function testATreeRuleThatFailsDoesNotStopTheNextOne(): void
    {
        // Rules 1 to 3 add a branch below one that is gone, the item there, and the item to a device. Rules 4 and 5 have a header without a title. Rule 6 is complete, for graphs and for devices.
        $this->db->exec("DELETE FROM automation_tree_rules;
            DELETE FROM automation_tree_rule_items;
            DELETE FROM automation_match_rule_items");
        foreach ([2 => 0, 3 => 10] as $type => $rule) {
            $this->db->exec("INSERT INTO automation_tree_rules (id, name, tree_id, tree_item_id, leaf_type, host_grouping_type, enabled) VALUES
                    ($rule + 1, 'Lost branch', 3, 99, $type, 1, 'on'), ($rule + 2, 'Lost place', 3, 98, $type, 1, 'on'), ($rule + 3, 'Device', 3, 12, $type, 1, 'on'),
                    ($rule + 4, 'Empty', 3, 10, $type, 1, 'on'), ($rule + 5, 'Blank', 3, 10, $type, 1, 'on'), ($rule + 6, 'Whole', 3, 10, $type, 1, 'on'), ($rule + 7, 'Off', 4, 0, $type, 1, '');
                INSERT INTO automation_tree_rule_items (rule_id, sequence, field, sort_type, search_pattern) VALUES ($rule + 1, 1, '0', 1, 'Never'), ($rule + 4, 1, '0', 1, ''), ($rule + 5, 1, '0', 1, '  '), ($rule + 6, 1, '0', 1, 'Rule $type');
                INSERT INTO automation_match_rule_items (rule_id, rule_type, sequence, operation, field, operator, pattern)
                    SELECT id, 3, 1, 0, 'h.description', 1, 'Core' FROM automation_tree_rules WHERE leaf_type = $type");
        }

        $before = $this->items();
        self::assertSame([1, 'failed'], array_slice($this->apply('graph', 'apply-automation', $this->offered('graph', [101])[2], []), 0, 2));
        self::assertSame($before, $this->items(), 'the page places all graphs or none');
        // The poller goes on with the next rule.
        self::assertSame([['', 'false'], ['', 'false']], $this->called([['automation_execute_graph_create_tree', 101], ['automation_execute_device_create_tree', 12]]), 'a failed rule is reported');

        $added = array_values(array_filter($this->items(), static fn(array $item): bool => (int) $item['id'] > 50));
        self::assertSame(
            [['10', 'Rule 2', '0', '0'], [$added[0]['id'], '', '101', '0'], ['10', 'Rule 3', '0', '0'], [$added[2]['id'], '', '0', '12']],
            array_map(static fn(array $item): array => [$item['parent'], $item['title'], $item['local_graph_id'], $item['host_id']], $added)
        );
    }

    public function testAPluginCannotBreakATree(): void
    {
        $before = $this->items();
        $log = self::$candidate . '/log/cacti.log';
        file_put_contents($log, '');

        $answers = $this->called([
            ['api_tree_copy_node', 3, 'thost:12', 'tbranch:12', 0], ['api_tree_copy_node', 3, 'tbranch:11', '#', 0], ['api_tree_copy_node', 3, 'tsite:99', '#', 0],
            ['api_tree_create_node', 3, 'tbranch:12', 0, 'New'], ['api_tree_move_node', 3, 'tbranch:11', 'tbranch:12', 0], ['api_tree_move_node', 3, 'tbranch:10', 'tbranch:11', 0],
            ['api_tree_rename_node', 3, 'tbranch:10', " \t"], ['api_tree_rename_node', 3, 'tbranch:12_thost:12', 'Device'],
            ['api_tree_delete_node', 3, 'tbranch:99'], ['api_tree_delete_node', 3, 'tbranch:40'], ['api_tree_sort_branch', 99, 3],
            ['api_tree_item_save', 99, 3, 1, 0, 'Missing', 0, 0, 0, 1, 0, false], ['api_tree_item_save', 40, 3, 1, 0, 'Of another tree', 0, 0, 0, 1, 0, false],
            ['api_tree_item_save', 10, 3, 1, 11, 'Below itself', 0, 0, 0, 1, 0, false],
        ]);

        self::assertSame($before, $this->items());
        self::assertSame([
            ['', 'null'], ['', 'null'], ['', 'null'], ['', 'false'], ['', 'null'], ['', 'null'],
            ['{"id":"tbranch:10","result":"false"}', 'null'], ['{"id":"tbranch:12_thost:12","result":"true"}', 'null'],
            ['', 'null'], ['', 'null'], ['', 'null'], ['', 'false'], ['', 'false'], ['', 'false'],
        ], $answers);
        preg_match_all('/ERROR: (.+), Function \w+/', (string) file_get_contents($log), $reasons);
        self::assertSame([
            "Copy node destination BranchID:'12' is not a header branch", 'Copy node requires a site, host, or graph', "Copy node SiteID:'99' does not exist",
            "Parent BranchID:'12' is not a header branch in TreeID:'3'", "Destination Parent BranchID:'12' is not a header branch",
            "Cannot move BranchID:'10' under itself or a descendant", "Empty branch title for NodeID: 'tbranch:10'",
        ], $reasons[1]);
    }

    public function testAPluginGetsNoNodeThatWasNotSaved(): void
    {
        $this->db->exec('ALTER TABLE graph_tree_items DROP COLUMN host_grouping_type');
        $before = $this->items();

        self::assertSame([['', 'false'], ['', 'null']], $this->called([['api_tree_create_node', 3, '#', 0, 'New'], ['api_tree_copy_node', 3, 'thost:12', 'tbranch:10', 0]]));
        self::assertSame($before, $this->items());
    }

    public function testAPluginCanChangeAnItemAndStartAtABranchThatHoldsItself(): void
    {
        $this->db->exec("INSERT INTO graph_tree_items (id, parent, position, graph_tree_id, title, local_graph_id, site_id) VALUES
            (14, 10, 7, 3, 'Alpha & <b>', 0, 0), (15, 0, 4, 3, 'Site', 0, 1), (23, 21, 8, 3, 'Inside the ring', 0, 0)");

        $form = ['config' => ['no_form_tag' => true], 'fields' => ['tree_item_id' => ['method' => 'drop_tree', 'friendly_name' => 'Branch', 'description' => '', 'tree_id' => 3, 'value' => 11]]];
        [$saved, $sorted, $options, $page] = $this->called([
            ['api_tree_item_save', 11, 3, 1, 10, 'Zeta', 0, 0, 0, 1, 3, false], ['api_tree_sort_recursive', 20, 3],
            ['grow_dropdown_tree', 3, 20], ['draw_edit_form', $form],
        ]);

        self::assertSame(['', '"11"'], $saved);
        self::assertSame([['14', '1', 'Alpha & <b>', '0'], ['11', '2', 'Zeta', '3']], $this->db->query('SELECT id, position, title, sort_children_type FROM graph_tree_items WHERE parent = 10 ORDER BY position')->fetchAll(\PDO::FETCH_NUM));
        self::assertSame(['', 'null'], $sorted);
        self::assertSame(['20' => '1', '23' => '2'], $this->db->query('SELECT id, position FROM graph_tree_items WHERE parent = 21 ORDER BY position')->fetchAll(\PDO::FETCH_KEY_PAIR));
        self::assertSame("<option value='21'>- Ring b</option><option value='20'>-- Ring a</option><option value='23'>-- Inside the ring</option>", $options[0]);
        self::assertSame(1, preg_match('~<select.+</select>~s', $page[0], $select));
        self::assertSame("<select name='tree_item_id' id='tree_item_id'>\n<option value='0'>[root]</option>\n<option value='10'>- North</option>"
            . "<option value='14'>-- Alpha &amp; &lt;b&gt;</option><option value='11' selected>-- Zeta</option></select>", $select[0]);
    }

    public function testAReportOfBranchesThatHoldEachOtherShowsBothAndEnds(): void
    {
        $this->db->exec("INSERT INTO graph_tree_items (parent, position, graph_tree_id, title, local_graph_id) VALUES (20, 2, 3, '', 101), (21, 2, 3, '', 102);
            INSERT INTO reports (id, user_id, name, cformat, format_file, font_size, alignment, graph_linked, intrvl, `count`, `offset`, mailtime, subject, from_name, from_email, email, bcc, attachment_type, graph_height, graph_width, graph_columns, thumbnails, lastsent, enabled)
                VALUES (1, 9, 'Ring', '', '', 16, 1, '', 1, 1, 0, 0, '', '', '', '', '', 1, 150, 300, 1, '', 0, 'on');
            INSERT INTO reports_items (report_id, item_type, tree_id, branch_id, tree_cascade, graph_name_regexp, timespan, align, item_text, font_size, sequence) VALUES (1, 3, 3, 20, 'on', '', 7, 1, '', 10, 1)");

        [[, $report]] = $this->called([['reports_generate_html', 1, 1]]);

        preg_match_all('/local_graph_id=(\d+)/', (string) json_decode($report, true), $graphs);
        // A branch repeats its graphs for each branch below it, as it always did.
        self::assertSame(['101', '102'], array_values(array_unique($graphs[1])));
    }

    /**
     * Lets the plugin call functions of the application, in this order, after a change of Graph 101.
     *
     * @param list<list<mixed>> $calls each a function and its arguments
     * @return list<array{string, string}> what each one printed and returned
     */
    private function called(array $calls): array
    {
        $this->db->exec("CREATE TABLE probe_calls (id int AUTO_INCREMENT PRIMARY KEY, name varchar(64) NOT NULL, arguments text NOT NULL, output text, result text) CHARSET utf8mb4;
            INSERT INTO plugin_config (directory, name, status, author, webpage, version) VALUES ('treeprobe', 'Tree probe', 1, 'Fixture', '', '1.0');
            INSERT INTO plugin_hooks (name, hook, file, `function`, status) VALUES ('treeprobe', 'graphs_action_bottom', 'setup.php', 'treeprobe_bottom', 1)");
        $insert = $this->db->prepare('INSERT INTO probe_calls (name, arguments) VALUES (?, ?)');
        foreach ($calls as $call) {
            $insert->execute([array_shift($call), json_encode($call, JSON_THROW_ON_ERROR)]);
        }
        self::assertSame([0, 'ok'], array_slice($this->apply('graph', 'reapply-names', $this->offered('graph', [101])[2], []), 0, 2));

        return $this->db->query('SELECT output, result FROM probe_calls ORDER BY id')->fetchAll(\PDO::FETCH_NUM);
    }

    /**
     * What the editor offers for the graphs.
     *
     * @param list<int> $graphs
     * @return array{array<int, string>, array<int, string>, array<int, string>} the trees, the branches of tree 3 and the revisions
     */
    private function offered(string $editor, array $graphs): array
    {
        [$status, $answer] = $this->worker($editor, 'select', ['operation' => 'place-on-tree', 'ids' => $graphs, 'tree_id' => 3]);
        self::assertSame([0, 'ok'], [$status, $answer['status']], json_encode($answer, JSON_THROW_ON_ERROR));
        $result = $answer['result'];
        $revisions = array_column($result[$editor === 'graph' ? 'items' : 'graphs'], 'revision', 'id');
        if ($editor === 'graph') {
            return [$result['trees'], $result['branches'], $revisions];
        }

        return [array_column($result['trees'], 'name', 'id'), array_column($result['trees'][0]['branches'], 'label', 'id'), $revisions];
    }

    /**
     * @param array<int, string> $revisions
     * @return array{int, string, array<string, mixed>}
     */
    private function place(string $editor, array $revisions, int $tree, int $branch): array
    {
        return $this->apply($editor, 'place-on-tree', $revisions, ['tree_id' => $tree, 'tree_item_id' => $branch]);
    }

    /**
     * @param array<int, string> $revisions
     * @param array<string, int> $options
     * @return array{int, string, array<string, mixed>}
     */
    private function apply(string $editor, string $operation, array $revisions, array $options): array
    {
        [$status, $answer] = $this->worker($editor, 'apply', ['operation' => $operation, 'revisions' => $revisions, 'options' => $options]);

        return [$status, $answer['status'], $answer['result']];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{int, array<string, mixed>}
     */
    private function worker(string $editor, string $action, array $payload): array
    {
        return $editor === 'graph'
            ? $this->runWorker('bin/legacy-graph-editor.php', 'KADUPUL_GRAPH_EDITOR_RESULT', 9, $action, $payload)
            : $this->runWorker('bin/legacy-aggregate-graph-editor.php', 'KADUPUL_AGGREGATE_GRAPH_RESULT', 9, $action, $payload);
    }

    /** @return array<string, string> the position of each graph of a branch, in their order */
    private function placed(int $parent): array
    {
        return $this->db->query("SELECT local_graph_id, position FROM graph_tree_items WHERE parent = $parent AND local_graph_id > 0 ORDER BY position, id")->fetchAll(\PDO::FETCH_KEY_PAIR);
    }

    /** @return list<array<string, ?string>> */
    private function items(): array
    {
        return $this->db->query('SELECT * FROM graph_tree_items ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
    }
}
