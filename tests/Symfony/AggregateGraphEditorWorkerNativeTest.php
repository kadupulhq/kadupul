<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

require_once __DIR__ . '/NativeWorkerCandidate.php';
require_once __DIR__ . '/UnremovableWorkerBuffer.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Runs the unchanged bin/legacy-aggregate-graph-editor.php against cacti.sql: the
 * list, the editor, a save and each action, as aggregate_graphs.php did them. The
 * old page reported a refused item save and left whatever it had written; the
 * worker must report a refusal and keep every row.
 */
final class AggregateGraphEditorWorkerNativeTest extends TestCase
{
    use NativeWorkerCandidate;
    use UnremovableWorkerBuffer;

    private const array TABLES = [
        'graph_local' => 'id', 'graph_templates_graph' => 'id', 'graph_templates_item' => 'id', 'aggregate_graphs' => 'id',
        'aggregate_graphs_items' => 'aggregate_graph_id, local_graph_id', 'aggregate_graphs_graph_item' => 'aggregate_graph_id, graph_templates_item_id',
        'graph_tree_items' => 'id', 'reports_items' => 'id',
    ];

    public static function setUpBeforeClass(): void
    {
        self::prepareCandidate('aggregate-graph', 'bin/legacy-aggregate-graph-editor.php');
    }

    /**
     * Aggregate Graph 20 of Graph Template 1 has member 21; its template item 5 has no stored settings yet. 26 has
     * member 22, 27 follows Aggregate Template 40, 29 has neither a template nor a cached title, and 28 is hidden
     * from the account. 23 and 24 are graphs of Graph Template 1 without an aggregate; the account sees 23.
     */
    protected function setUp(): void
    {
        $this->createSchema('kadupul_aggregate_graph_');
        $this->db->exec("REPLACE INTO settings (name, value) VALUES ('auth_method', '1'), ('graph_auth_method', '1');
            INSERT INTO user_auth (id, username, password, realm, full_name, enabled, policy_graphs, policy_trees, policy_hosts, policy_graph_templates) VALUES (9, 'operator', '', 0, 'Operator', 'on', 2, 1, 2, 2);
            INSERT INTO user_auth_realm (user_id, realm_id) VALUES (9, 8), (9, 5);
            INSERT INTO user_auth_perms (user_id, item_id, type) VALUES (9, 20, 1), (9, 21, 1), (9, 22, 1), (9, 23, 1), (9, 26, 1), (9, 27, 1), (9, 29, 1), (9, 2, 2);
            INSERT INTO graph_templates (id, hash, name, multiple, test_source) VALUES (1, '11111111111111111111111111111111', 'Traffic', '', ''), (2, '22222222222222222222222222222222', 'Errors', '', '');
            INSERT INTO graph_local (id, graph_template_id, host_id, snmp_query_id, snmp_index) VALUES (20, 0, 0, 0, ''), (21, 1, 0, 0, ''), (22, 1, 0, 0, ''), (23, 1, 0, 0, ''), (24, 1, 0, 0, ''),
                (26, 0, 0, 0, ''), (27, 0, 0, 0, ''), (28, 0, 0, 0, ''), (29, 0, 0, 0, '');
            INSERT INTO graph_templates_graph (id, local_graph_id, graph_template_id, title, title_cache, height, width, base_value, image_format_id) VALUES
                (1, 0, 1, 'Traffic', '', 120, 500, 1000, 1), (20, 20, 0, 'Combined', 'Combined', 120, 500, 1000, 1), (21, 21, 1, 'Member', 'Member', 120, 500, 1000, 1),
                (22, 22, 1, 'Member', 'Other <b>', 200, 500, 1000, 1), (23, 23, 1, 'Candidate', 'Candidate', 90, 500, 1000, 1), (24, 24, 1, 'Secret', 'Secret', 90, 500, 1000, 1),
                (26, 26, 0, 'Second', 'Second', 90, 500, 1000, 1), (27, 27, 0, 'Templated', 'Templated', 150, 600, 1000, 1), (28, 28, 0, 'Hidden', 'Hidden', 120, 500, 1000, 1), (29, 29, 0, '', '', 120, 500, 1000, 1);
            INSERT INTO data_template_rrd (id, hash, local_data_id) VALUES (101, 'a', 201), (102, 'b', 202);
            INSERT INTO graph_templates_item (id, hash, local_graph_id, graph_template_id, local_graph_template_item_id, task_item_id, graph_type_id, consolidation_function_id, text_format, sequence) VALUES
                (5, '', 0, 1, 0, 0, 4, 1, 'In', 1), (15, '', 21, 1, 5, 101, 4, 1, 'In', 1), (16, '', 22, 1, 5, 102, 4, 1, 'In', 1), (17, '', 24, 1, 5, 102, 4, 1, 'In', 1), (25, '', 20, 0, 0, 101, 4, 1, 'In', 1), (26, '', 26, 0, 0, 102, 4, 1, 'In', 1);
            INSERT INTO aggregate_graph_templates (id, name, graph_template_id, gprint_prefix, gprint_format, graph_type, total, total_type, total_prefix, order_type, user_id) VALUES (40, 'Sum <t>', 1, 'All', 'on', 8, 2, 2, 'Total', 4, 9), (41, 'Unused', 2, '', '', 0, 1, 1, '', 1, 9);
            INSERT INTO aggregate_graph_templates_graph (aggregate_template_id, t_height, height) VALUES (40, 'on', 333);
            INSERT INTO aggregate_graph_templates_item (aggregate_template_id, graph_templates_item_id, sequence, color_template, item_skip, item_total) VALUES (40, 5, 1, 0, '', 'on');
            INSERT INTO aggregate_graphs (id, aggregate_template_id, template_propogation, local_graph_id, title_format, graph_template_id, gprint_prefix, graph_type, total, total_type, total_prefix, order_type, user_id) VALUES
                (30, 0, '', 20, 'Combined', 1, '', 0, 1, 0, '', 1, 9), (31, 0, '', 26, 'Second', 1, '', 0, 1, 1, '', 1, 9), (32, 40, 'on', 27, 'Templated', 1, '', 0, 1, 1, '', 1, 9),
                (33, 40, '', 28, 'Hidden', 1, '', 0, 1, 1, '', 1, 9), (34, 0, '', 29, 'Legacy 100%', 0, '', 0, 1, 1, '', 1, 9);
            INSERT INTO aggregate_graphs_items (aggregate_graph_id, local_graph_id, sequence) VALUES (30, 21, 1), (31, 22, 1), (32, 21, 1), (32, 22, 2), (32, 24, 3)");
    }

    /** @return iterable<string, array{string, string}> the refusing trigger and the worker's answer */
    public static function refusedWrites(): iterable
    {
        // The old page's aggregate_items_save_failed case.
        yield 'the item replacement' => ['BEFORE INSERT ON aggregate_graphs_graph_item', 'regeneration_failed'];
        yield 'the graph header' => ['BEFORE UPDATE ON graph_templates_graph', 'failed'];
        yield 'the items of the graph' => ['BEFORE DELETE ON graph_templates_item', 'regeneration_failed'];
    }

    #[DataProvider('refusedWrites')]
    public function testARefusedWriteIsReportedAndKeepsEveryRow(string $refused, string $expected): void
    {
        $payload = $this->payload();
        $this->db->exec("CREATE TRIGGER refuse_write $refused FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused'");
        $before = $this->state();
        [$status, $answer] = $this->worker('save', $payload);

        self::assertSame([1, $expected, []], [$status, $answer['status'], $answer['result']], json_encode($answer, JSON_THROW_ON_ERROR));
        self::assertSame($before, $this->state());
    }

    public function testTheSameSaveWritesTheItemsWhenNothingRefusesIt(): void
    {
        // The control for the refusals above.
        [$status, $answer] = $this->worker('save', $this->payload());

        self::assertSame([0, 'ok'], [$status, $answer['status']], json_encode($answer, JSON_THROW_ON_ERROR));
        $state = $this->state();
        self::assertSame(['5', 'on'], [$state['aggregate_graphs_graph_item'][0]['graph_templates_item_id'], $state['aggregate_graphs_graph_item'][0]['item_skip']]);
        self::assertSame('Renamed', $state['aggregate_graphs'][0]['title_format']);
    }

    public function testTheListShowsTheAggregatesTheAccountMaySee(): void
    {
        $page = $this->accepted('list', []);
        self::assertSame([
            ['id' => 20, 'title' => 'Combined', 'template' => '', 'size' => '120x500', 'members' => 1],
            ['id' => 26, 'title' => 'Second', 'template' => '', 'size' => '90x500', 'members' => 1],
            ['id' => 27, 'title' => 'Templated', 'template' => 'Sum <t>', 'size' => '150x600', 'members' => 3],
        ], array_values(array_filter($page['records'], static fn(array $row): bool => $row['id'] !== 29)));
        self::assertContains(['id' => 29, 'title' => 'Legacy 100%', 'template' => '', 'size' => '120x500', 'members' => 0], $page['records'], 'a graph without a cached title');
        self::assertSame([false, [['id' => 40, 'name' => 'Sum <t>']]], [$page['has_next'], $page['templates']], 'only templates in use');

        $ids = fn(array $filters): array => array_column($this->accepted('list', $filters)['records'], 'id');
        foreach ([
            'a title' => [['filter' => 'com'], [20]],
            'a title format' => [['filter' => 'legacy'], [29]],
            'a percent sign' => [['filter' => '0%'], [29]],
            'no template' => [['template_id' => 0, 'sort_column' => 'id'], [20, 26, 29]],
            'a template' => [['template_id' => 40], [27]],
            'by size' => [['sort_column' => 'height', 'sort_direction' => 'DESC'], [27, 20, 29, 26]],
            'by template' => [['sort_column' => 'name', 'sort_direction' => 'DESC'], [27, 20, 26, 29]],
            'the second page' => [['sort_column' => 'local_graph_id', 'rows' => 2, 'page' => 2], [27, 29]],
        ] as $case => [$filters, $expected]) {
            self::assertSame($expected, $ids($filters), $case);
        }
        self::assertTrue($this->accepted('list', ['rows' => 1, 'page' => 2])['has_next']);
    }

    public function testAnAggregateOpensWithItsSettingsAndTheItemsOfItsTemplate(): void
    {
        $this->db->exec("INSERT INTO graph_templates_item (id, hash, local_graph_id, graph_template_id, graph_type_id, consolidation_function_id, text_format, value, hard_return, color_id, sequence) VALUES
                (51, '', 0, 1, 2, 1, '', '95:bits:', '', 0, 2), (52, '', 0, 1, 2, 1, '', '95', '', 0, 3), (53, '', 0, 1, 3, 1, '', '12:00', '', 0, 4), (54, '', 0, 1, 1, 1, '', '', '', 0, 5),
                (55, '', 0, 1, 1, 1, 'Note', '', 'on', 0, 6), (56, '', 0, 1, 30, 3, 'Fail', '0.1', '', 1, 7), (57, '', 0, 1, 40, 1, 'left', '', '', 0, 8), (58, '', 0, 1, 10, 1, 'x', '', '', 0, 9);
            INSERT INTO aggregate_graphs_graph_item (aggregate_graph_id, graph_templates_item_id, sequence, color_template, t_graph_type_id, graph_type_id, item_skip, item_total) VALUES (30, 5, 1, 7, 'on', 7, '', 'on'), (30, 52, 3, 0, '', 0, '', 'on');
            INSERT INTO color_templates (color_template_id, name) VALUES (7, 'Blues');
            INSERT INTO snmp_query (id, hash, xml_path, name, description, graph_template_id, data_input_id) VALUES (50, 'a', '<path_cacti>/resource/snmp_queries/interface.xml', 'Interfaces', '', 0, 2);
            INSERT INTO snmp_query_graph (id, hash, snmp_query_id, name, graph_template_id) VALUES (50, 'a', 50, 'In', 1)");
        $color = $this->column('SELECT hex FROM colors WHERE id = 1')[0];
        $found = $this->accepted('find', ['tab' => 'details'], 20);
        self::assertSame([20, 30, 'Combined', 'Combined', 0, '', false, ['id' => 1, 'name' => 'Traffic'], 1, 1], [
            $found['local_graph_id'], $found['aggregate_graph_id'], $found['title'], $found['title_format'], $found['aggregate_template_id'], $found['aggregate_template_name'],
            $found['template_propagation'], $found['graph_template'], $found['total_members'], $found['default_rra_id'],
        ]);
        self::assertStringStartsWith('|host_description|, |query_ifIndex|', $found['helpers']);
        self::assertStringNotContainsString('ifInOctets', $found['helpers'], 'an output column has no value to insert');
        // The titles, and which items aggregation always skips, as draw_aggregate_graph_items_list() showed them.
        self::assertSame([
            [5, 'In', 'AREA', false, false, true, 7], [51, 'HRULE: 95:bits:', 'HRULE', false, true, false, 0], [52, 'HRULE: 95', 'HRULE', true, true, false, 0],
            [53, 'VRULE: 12:00', 'VRULE', true, true, false, 0], [54, 'COMMENT: ', 'COMMENT', true, true, false, 0], [55, 'COMMENT: Note', 'COMMENT', false, true, false, 0],
            [56, '(): Fail', 'TICK', false, true, false, 0], [57, 'TEXTALIGN: ', 'TEXTALIGN', false, true, false, 0], [58, '', 'LEGEND', false, true, false, 0],
        ], array_map(static fn(array $item): array => [$item['id'], $item['title'], $item['type'], $item['forced'], $item['skip'], $item['total'], $item['color_template']], $found['items']));
        self::assertSame([['', false, 'AVERAGE'], ['', true, 'AVERAGE'], [$color, false, 'MAX']], array_map(static fn(int $at): array => [$found['items'][$at]['color'], $found['items'][$at]['hard_return'], $found['items'][$at]['consolidation']], [0, 5, 6]));
        self::assertContains(['id' => 7, 'name' => 'Blues'], $found['color_templates']);
        $fields = array_column($found['fields'], 'value', 'name');
        self::assertSame(['120', '500', true], [$fields['height'], $fields['width'], $fields['slope_mode']]);
        self::assertArrayNotHasKey('title', $fields);

        // A templated aggregate shows the settings and items of its template.
        $found = $this->accepted('find', [], 27);
        self::assertSame(['Sum <t>', true, 'All', true, 'Total', ['graph_type' => 8, 'total' => 2, 'total_type' => 2, 'order_type' => 4], true], [
            $found['aggregate_template_name'], $found['template_propagation'], $found['gprint_prefix'], $found['gprint_format'], $found['total_prefix'], $found['settings'], $found['items'][0]['total'],
        ]);
        // One without any template has no items, and its title comes from the format.
        $this->db->exec("INSERT INTO settings_user (user_id, name, value) VALUES (9, 'default_rra_id', '0')");
        $found = $this->accepted('find', [], 29);
        self::assertSame(['Legacy 100%', null, [], '|host_description|', 1], [$found['title_format'], $found['graph_template'], $found['items'], $found['helpers'], $found['default_rra_id']]);

        $missing = ['message' => 'Aggregate Graph not found.'];
        foreach (['no id' => 0, 'an unknown graph' => 999, 'a graph that is not an aggregate' => 21] as $case => $id) {
            $this->refused('not_found', 'find', [], $case, $id, $missing);
        }
        $this->db->exec('DELETE FROM graph_local WHERE id = 20');
        $this->refused('not_found', 'find', [], 'a graph that was removed', 20, $missing);
        $this->refused('denied', 'find', [], 'a graph the account may not see', 28, ['unauthenticated' => false]);
    }

    public function testTheItemsTabListsTheMembersAndTheGraphsThatCanJoin(): void
    {
        $ids = function (array $filters, int $id): array {
            $found = $this->accepted('find', ['tab' => 'items', 'item_filters' => $filters], $id);

            return [array_column($found['member_rows'], 'id'), $found['member_has_next']];
        };
        self::assertSame([
            ['id' => 21, 'title' => 'Member', 'size' => '120x500', 'included' => true],
            ['id' => 22, 'title' => 'Other <b>', 'size' => '200x500', 'included' => true],
        ], $this->accepted('find', ['tab' => 'items'], 27)['member_rows'], 'the account may not see member 24');
        $candidates = $this->accepted('find', ['tab' => 'items', 'item_filters' => ['matching' => false]], 20)['member_rows'];
        self::assertSame([23 => false, 21 => true, 22 => false], array_column($candidates, 'included', 'id'));
        foreach ([
            'an expression' => [['rfilter' => '^mem.*r$'], 27, [21]],
            'an escaped apostrophe' => [['rfilter' => "b\\'r"], 27, []],
            'an escaped slash' => [['rfilter' => 'a\/b'], 27, []],
            'a dot' => [['rfilter' => 'Mem.er'], 27, [21]],
            'an escaped dot, whose backslash the query has to keep' => [['rfilter' => 'Mem\.er'], 27, []],
            'a pipe, which db_qstr_rlike() drops' => [['rfilter' => 'mem|ber'], 27, [21]],
            'by id' => [['sort_column' => 'id', 'sort_direction' => 'DESC'], 27, [22, 21]],
            'by size' => [['sort_column' => 'size', 'matching' => false], 20, [23, 21, 22]],
            'by membership' => [['sort_column' => 'included', 'sort_direction' => 'DESC', 'matching' => false], 20, [21, 22, 23]],
            'the second page' => [['rows' => 1, 'page' => 2], 27, [22]],
        ] as $case => [$filters, $id, $expected]) {
            self::assertSame([$expected, false], $ids($filters, $id), $case);
        }
        self::assertSame([[21], true], $ids(['rows' => 1], 27));

        // validate_is_regex() refuses all but the last, and the old page then emptied the search. The
        // last is an expression only until db_qstr_rlike() drops its brace, which made that page fail.
        foreach (['foo (', '*', "x' OR '1'='1", 'a;b', str_repeat('a', 51), 'a*{*'] as $search) {
            $this->refused('invalid', 'find', ['tab' => 'items', 'item_filters' => ['rfilter' => $search]], $search, 20, ['message' => 'Invalid list filters.', 'parameters' => [], 'field' => null]);
        }
    }

    public function testThePreviewShowsTheCommandAndWhatRrdtoolSays(): void
    {
        $this->db->exec('UPDATE graph_templates_item SET graph_type_id = 1, task_item_id = 0, text_format = "In & <out>" WHERE id = 25');
        $tool = self::$candidate . '/rrdtool-fixture';
        file_put_contents($tool, "#!/bin/sh\ncat > /dev/null\necho 'ERROR: fixture refuses this graph'\n");
        chmod($tool, 0700);
        $this->db->prepare("REPLACE INTO settings (name, value) VALUES ('path_rrdtool', ?)")->execute([$tool]);

        $debug = ['tab' => 'preview', 'debug' => true];
        $found = $this->accepted('find', $debug, 20);
        self::assertStringStartsWith($tool . ' graph ', $found['debug_command']);
        self::assertStringContainsString('COMMENT', $found['debug_command']);
        self::assertStringContainsString('In & <out>', $found['debug_command'], 'text, which the page escapes');
        self::assertMatchesRegularExpression('/\nRRDtool Command lengths = [0-9]+ characters\.\z/', $found['debug_command']);
        self::assertStringNotContainsString('<pre>', $found['debug_command']);
        self::assertSame('ERROR: fixture refuses this graph', $found['debug_output']);
        // A collector has no RRD files to draw, so it only shows the command.
        self::assertSame('Not Checked', $this->accepted('find', $debug, 20, '2')['debug_output']);
        // The member graph is a line of a data source that was never polled.
        $this->db->exec("INSERT INTO data_local (id, data_template_id, host_id) VALUES (202, 0, 0);
            INSERT INTO data_template_data (local_data_id, name, name_cache, data_source_path, active) VALUES (202, 'Data', 'Data', '<path_rra>/missing.rrd', 'on')");
        $found = $this->accepted('find', $debug, 26);
        self::assertStringEndsWith('/missing.rrd', $found['debug_command']);
        self::assertSame([$found['debug_command'], 'ERROR: RRD file does not exist: '], [$found['debug_output'], substr($found['debug_output'], 0, 32)]);
        $found = $this->accepted('find', ['tab' => 'preview'], 20);
        self::assertSame([null, null], [$found['debug_command'], $found['debug_output']]);
    }

    public function testGraphsArePlacedOnABranchOfAnAllowedTree(): void
    {
        $this->db->exec("INSERT INTO graph_tree (id, name, sort_type, user_id) VALUES (2, 'Denied', 1, 1), (3, 'Main', 1, 9);
            INSERT INTO graph_tree_items (id, parent, position, graph_tree_id, title, host_id, site_id, local_graph_id) VALUES (10, 0, 1, 3, 'Core', 0, 0, 0), (11, 10, 1, 3, 'Links', 0, 0, 0), (12, 0, 2, 3, '', 0, 0, 20), (13, 0, 1, 2, 'Other', 0, 0, 0)");
        $selection = $this->accepted('select', ['operation' => 'place-on-tree', 'ids' => [26, 20, 26]]);
        self::assertSame([[20, 'Combined'], [26, 'Second']], array_map(static fn(array $graph): array => [$graph['id'], $graph['title']], $selection['graphs']));
        $trees = array_column($selection['trees'], 'branches', 'id');
        self::assertArrayNotHasKey(2, $trees);
        self::assertSame([['id' => 0, 'label' => '[Root]'], ['id' => 10, 'label' => '- Core'], ['id' => 11, 'label' => '- - Links']], $trees[3]);

        $placed = fn(): array => $this->column('SELECT CONCAT(parent, ":", local_graph_id) FROM graph_tree_items WHERE local_graph_id > 0 ORDER BY parent, id');
        $this->accepted('apply', $this->confirmed('place-on-tree', [20, 26], ['tree_id' => 3, 'tree_item_id' => 11]));
        self::assertSame(['0:20', '11:20', '11:26'], $placed());
        // Graph 20 is at the root already; the old page placed the others and left it alone.
        $this->accepted('apply', $this->confirmed('place-on-tree', [20, 26, 27], ['tree_id' => 3, 'tree_item_id' => 0]));
        self::assertSame(['0:20', '0:26', '0:27', '11:20', '11:26'], $placed());
    }

    /**
     * The tree editor locks a tree and then its items. A placement that read the
     * items first would block the editor's write while it waits for the tree.
     */
    public function testAPlacementWaitsForTheTreeBeforeItLocksTheItems(): void
    {
        $this->db->exec("INSERT INTO graph_tree (id, name, sort_type, user_id) VALUES (3, 'Main', 1, 9);
            INSERT INTO graph_tree_items (id, parent, position, graph_tree_id, title, host_id, site_id, local_graph_id) VALUES (10, 0, 1, 3, 'Core', 0, 0, 0)");
        $payload = $this->confirmed('place-on-tree', [26], ['tree_id' => 3, 'tree_item_id' => 10]);
        $worker = new ApplicationWorker(self::$candidate, 'bin/legacy-aggregate-graph-editor.php');
        $process = $worker->process(
            json_encode(['actor' => 9, 'action' => 'apply', 'id' => 0, 'nonce' => str_repeat('a', 32), 'payload' => $payload], JSON_THROW_ON_ERROR),
            ['KADUPUL_NATIVE_WORKER_TEST_SCHEMA' => $this->schema, 'KADUPUL_NATIVE_WORKER_TEST_POLLER' => '1']
        );
        $waiting = self::$administrator?->prepare("SELECT COUNT(*) FROM information_schema.processlist WHERE db = ? AND command <> 'Sleep' AND info LIKE '%FROM graph_tree WHERE%FOR UPDATE%'");
        self::assertInstanceOf(\PDOStatement::class, $waiting);

        $this->db->exec('SET innodb_lock_wait_timeout = 5');
        $this->db->beginTransaction();
        $this->db->query('SELECT id FROM graph_tree WHERE id = 3 FOR UPDATE')->fetchAll();
        $process->start();
        $seen = 0;
        for ($try = 0; $try < 300 && $seen === 0 && $process->isRunning(); $try++) {
            usleep(100_000);
            $waiting->execute([$this->schema]);
            $seen = (int) $waiting->fetchColumn();
        }
        $this->db->exec("INSERT INTO graph_tree_items (id, parent, position, graph_tree_id, title, host_id, site_id, local_graph_id) VALUES (11, 10, 1, 3, 'Links', 0, 0, 0)");
        $this->db->commit();
        $process->wait();
        $worker->admit($process->getErrorOutput());

        self::assertSame(1, $seen, 'The placement never waited for the tree: ' . $process->getOutput());
        self::assertStringContainsString('"status":"ok"', $process->getOutput());
        self::assertSame(['10:Links:0', '10::26'], $this->column('SELECT CONCAT(parent, ":", title, ":", local_graph_id) FROM graph_tree_items WHERE parent = 10 ORDER BY id'));
    }

    public function testASaveStoresTheTitleTheSettingsAndTheGraphParameters(): void
    {
        $payload = $this->payload();
        $payload['settings'] = array_replace($payload['settings'], [
            'gprint_prefix' => '|host_description|', 'gprint_format' => true, 'graph_type' => 8, 'total' => 2, 'total_type' => 1, 'total_prefix' => 'Total', 'items' => [5 => ['color_template' => 0, 'skip' => false, 'total' => true]],
            'parameters' => ['height' => ['override' => true, 'value' => '240'], 'width' => ['override' => true, 'value' => '640'], 'vertical_label' => ['override' => true, 'value' => 'a & <b>'],
                'slope_mode' => ['override' => true, 'value' => true], 'auto_scale' => ['override' => true, 'value' => false], 'right_axis_label' => ['override' => false]],
        ]);
        self::assertSame(['id' => 20, 'changed' => true], $this->accepted('save', $payload, 20));
        self::assertSame(['Renamed', '240', '640', 'a &amp; &lt;b&gt;', 'on', ''], $this->db->query('SELECT title_cache, height, width, vertical_label, slope_mode, auto_scale FROM graph_templates_graph WHERE local_graph_id = 20')->fetch(\PDO::FETCH_NUM));
        self::assertSame(['Renamed', '|host_description|', 'on', '8', '2', 'Total'], $this->db->query('SELECT title_format, gprint_prefix, gprint_format, graph_type, total, total_prefix FROM aggregate_graphs WHERE id = 30')->fetch(\PDO::FETCH_NUM));
        self::assertGreaterThan(1, count($this->column('SELECT id FROM graph_templates_item WHERE local_graph_id = 20')), 'the member item and its total');
        // The same settings again do not regenerate the graph.
        $payload['revision'] = $this->accepted('find', [], 20)['revision'];
        $before = $this->state();
        $this->db->exec("CREATE TRIGGER unchanged BEFORE DELETE ON graph_templates_item FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'regenerated'");
        $this->accepted('save', $payload, 20);
        self::assertSame($before, $this->state());
    }

    public function testATemplatedAggregateFollowsItsTemplateUntilItIsDetached(): void
    {
        $payload = $this->payload();
        $payload['revision'] = $this->accepted('find', [], 27)['revision'];
        $payload['settings']['template_propagation'] = true;
        $payload['settings']['total_type'] = 1;
        $this->accepted('save', $payload, 27);
        $stored = 'SELECT aggregate_template_id, template_propogation, title_format, (SELECT height FROM graph_templates_graph WHERE local_graph_id = 27) FROM aggregate_graphs WHERE id = 32';
        self::assertSame(['40', 'on', 'Renamed', '333'], $this->db->query($stored)->fetch(\PDO::FETCH_NUM), 'the height is the one of the template');
        self::assertSame([], $this->column('SELECT sequence FROM aggregate_graphs_graph_item WHERE aggregate_graph_id = 32'), 'the items of the form are ignored');

        // An older aggregate names only its Aggregate Template, which gives the Graph Template.
        $this->db->exec('UPDATE aggregate_graphs SET graph_template_id = 0 WHERE id = 32');
        $payload['revision'] = $this->accepted('find', [], 27)['revision'];
        $payload['settings']['template_propagation'] = false;
        $this->accepted('save', $payload, 27);
        self::assertSame(['0', ''], array_slice($this->db->query($stored)->fetch(\PDO::FETCH_NUM), 0, 2));
        self::assertSame(['5'], $this->column('SELECT graph_templates_item_id FROM aggregate_graphs_graph_item WHERE aggregate_graph_id = 32'));
    }

    public function testARefusedSaveNamesTheFieldAndStoresNothing(): void
    {
        $payload = $this->payload();
        $settings = static fn(array $change): array => ['settings' => array_replace($payload['settings'], $change)] + $payload;
        $parameter = static fn(string $name, string|bool $value): array => $settings(['parameters' => [$name => ['override' => true, 'value' => $value]]]);
        $choose = 'Choose one of the offered values.';
        foreach ([
            'no settings' => [['revision' => $payload['revision']], 'Enter single-line text.', 'title_format'],
            'an empty title' => [$settings(['title_format' => ' ']), 'Enter a value.', 'title_format'],
            'a graph type that is not offered' => [$settings(['graph_type' => 99]), $choose, 'graph_type'],
            'an unknown parameter' => [$parameter('nonsense', 'x'), 'Invalid command.', 'nonsense'],
            'text for a checkbox' => [$parameter('slope_mode', 'on'), 'Invalid command.', 'slope_mode'],
            'a value too long once escaped' => [$parameter('vertical_label', str_repeat('<', 51)), 'Enter at most %count% characters.', 'vertical_label'],
            'a number out of range' => [$parameter('height', '8388608'), 'Enter a whole number from %min% to %max%.', 'height'],
            'an image format that is not offered' => [$parameter('image_format_id', '99'), $choose, 'image_format_id'],
            'a value outside its grammar' => [$parameter('tab_width', 'wide'), 'Enter a valid value.', 'tab_width'],
            'an item of another template' => [$settings(['items' => [999 => ['color_template' => 0, 'skip' => true, 'total' => false]]]), 'Invalid command.', 'items'],
        ] as $case => [$command, $message, $field]) {
            $before = $this->state();
            [$status, $answer] = $this->worker('save', $command);
            self::assertSame([1, 'invalid', $message, $field], [$status, $answer['status'], $answer['result']['message'], $answer['result']['field']], $case);
            self::assertSame($before, $this->state(), $case);
        }
        $this->refused('conflict', 'save', ['revision' => str_repeat('0', 64)] + $payload, 'a stale revision', 20);
        $this->refused('conflict', 'save', ['revision' => null] + $payload, 'no revision', 20);
        $this->refused('not_found', 'save', $payload, 'no id');
        // sql_save() returns false, rather than throwing, for a table without the column.
        $this->db->exec('ALTER TABLE aggregate_graphs DROP COLUMN gprint_format');
        $payload = $this->payload();
        $payload['settings']['graph_type'] = 8;
        $this->refused('regeneration_failed', 'save', $payload, 'settings that cannot be stored', 20);
    }

    public function testAggregatesAreCombinedConvertedAndDeleted(): void
    {
        $this->accepted('apply', $this->confirmed('combine', [26, 20], ['aggregate_name' => ' Both ']));
        [$id, $graph] = $this->db->query("SELECT id, local_graph_id FROM aggregate_graphs WHERE title_format = 'Both'")->fetch(\PDO::FETCH_NUM);
        self::assertSame(['21', '22'], $this->column("SELECT local_graph_id FROM aggregate_graphs_items WHERE aggregate_graph_id = $id ORDER BY local_graph_id"));
        self::assertSame(['Both'], $this->column("SELECT title_cache FROM graph_templates_graph WHERE local_graph_id = $graph"));

        $this->accepted('apply', $this->confirmed('convert-to-normal', [20]));
        self::assertSame(['1'], $this->column('SELECT graph_template_id FROM graph_local WHERE id = 20'), 'the graph stays, with the Graph Template of its members');
        self::assertSame([], $this->column('SELECT id FROM aggregate_graphs WHERE local_graph_id = 20 UNION SELECT aggregate_graph_id FROM aggregate_graphs_items WHERE aggregate_graph_id = 30'));

        $this->accepted('apply', $this->confirmed('delete', [26, 27]));
        self::assertSame([], $this->column('SELECT id FROM graph_local WHERE id IN (26, 27) UNION SELECT local_graph_id FROM aggregate_graphs WHERE local_graph_id IN (26, 27) UNION SELECT local_graph_id FROM aggregate_graphs_items WHERE aggregate_graph_id IN (31, 32)'));
        self::assertSame(['20', '21', '22', '28', '29', $graph], $this->column('SELECT id FROM graph_local WHERE id NOT IN (23, 24) ORDER BY id'));
    }

    public function testAnAggregateIsMigratedToATemplateOfItsGraphTemplate(): void
    {
        $offer = function (array $ids): array {
            $selection = $this->accepted('select', ['operation' => 'migrate-template', 'ids' => $ids]);

            return [$selection['migration_notice'], $selection['aggregate_templates']];
        };
        self::assertSame([null, [['id' => 40, 'name' => 'Sum <t>']]], $offer([20]));
        self::assertSame(['The selected Aggregate Graphs do not appear to have any matching Aggregate Templates.', []], $offer([29]));
        $this->accepted('apply', $this->confirmed('migrate-template', [20], ['aggregate_template_id' => 40]));
        self::assertContains('on', $this->column('SELECT template_propogation FROM aggregate_graphs WHERE local_graph_id = 20 AND aggregate_template_id = 40'));

        $this->db->exec('UPDATE graph_templates_item SET graph_template_id = 2 WHERE id = 16');
        self::assertSame(['The selected Aggregate Graphs represent elements from more than one Graph Template.', []], $offer([20, 26]));
        $share = 'Select Aggregate Graphs that share one Graph Template.';
        foreach ([[[20], [], 'Choose an Aggregate Template.', 'aggregate_template_id'], [[20], ['aggregate_template_id' => 41], 'Choose one of the offered Aggregate Templates.', 'aggregate_template_id'], [[20, 26], ['aggregate_template_id' => 40], $share, null]] as [$ids, $options, $message, $field]) {
            $this->refused('invalid', 'apply', $this->confirmed('migrate-template', $ids, $options), $message, 0, ['message' => $message, 'parameters' => [], 'field' => $field]);
        }
        $this->db->exec('DELETE FROM aggregate_graph_templates');
        self::assertSame(['There are currently no Aggregate Templates defined for the selected Legacy Aggregates.', []], $offer([20]));
    }

    public function testMembersJoinAndLeaveAnAggregate(): void
    {
        $members = fn(): array => $this->column('SELECT local_graph_id FROM aggregate_graphs_items WHERE aggregate_graph_id = 30 ORDER BY sequence');
        $items = fn(): array => $this->column('SELECT task_item_id FROM graph_templates_item WHERE local_graph_id = 20 ORDER BY sequence');
        $this->accepted('apply', $this->confirmed('associate', [22], [], 20), 20);
        self::assertSame([['21', '22'], ['101', '102']], [$members(), $items()]);
        $this->accepted('apply', $this->confirmed('disassociate', [21], [], 20), 20);
        self::assertSame([['22'], ['102']], [$members(), $items()]);
        // An aggregate without members cannot be drawn, so the last one stays.
        $this->refused('regeneration_failed', 'apply', $this->confirmed('disassociate', [22], [], 20), 'the last member', 20);
    }

    public function testGraphsAreAddedOnceToAReportOfTheAccount(): void
    {
        $this->db->exec("INSERT INTO reports (id, user_id, name, from_name, from_email, email, bcc) VALUES (7, 9, 'Weekly', '', '', '', ''), (8, 1, 'Foreign', '', '', '', '')");
        self::assertSame([['id' => 7, 'name' => 'Weekly']], $this->accepted('select', ['operation' => 'add-to-report', 'ids' => [20]])['reports']);
        $options = ['report_id' => 7, 'timespan' => 7, 'align' => 2];
        foreach (['a report of another account' => ['report_id' => 8], 'a timespan that is not offered' => ['timespan' => 99], 'an alignment that is not offered' => ['align' => 9], 'no report' => ['report_id' => null]] as $case => $change) {
            $this->refused('invalid', 'apply', $this->confirmed('add-to-report', [20], array_replace($options, $change)), $case, 0, ['message' => 'Choose a valid report, timespan and alignment.', 'parameters' => [], 'field' => null]);
        }
        // The report goes to another account after the first graph is added.
        $this->db->exec('CREATE TRIGGER hand_over AFTER INSERT ON reports_items FOR EACH ROW UPDATE reports SET user_id = 1 WHERE id = NEW.report_id');
        $this->refused('failed', 'apply', $this->confirmed('add-to-report', [20, 26], $options), 'a report that was handed over');
        $this->db->exec('DROP TRIGGER hand_over');
        for ($i = 0; $i < 2; $i++) {
            $this->accepted('apply', $this->confirmed('add-to-report', [20, 26], $options));
            self::assertSame(['20:7:2:1', '26:7:2:2'], $this->column('SELECT CONCAT(local_graph_id, ":", timespan, ":", align, ":", sequence) FROM reports_items WHERE report_id = 7 ORDER BY sequence'));
        }
    }

    public function testASelectionThatIsNotAllowedOrNotCurrentChangesNothing(): void
    {
        $revision = str_repeat('a', 64);
        foreach ([
            'an unknown command' => ['invalid', 'unknown', []],
            'an unknown operation' => ['invalid', 'select', ['operation' => 'truncate', 'ids' => [20]]],
            'no graphs' => ['invalid', 'select', ['operation' => 'delete', 'ids' => []]],
            'an id below 1' => ['invalid', 'select', ['operation' => 'delete', 'ids' => [0]]],
            'more than 100 graphs' => ['invalid', 'select', ['operation' => 'delete', 'ids' => range(1, 101)]],
            'a graph that is gone' => ['not_found', 'select', ['operation' => 'delete', 'ids' => [20, 999]]],
            'a graph that is not an aggregate' => ['not_found', 'select', ['operation' => 'delete', 'ids' => [21]]],
            'a graph the account may not see' => ['denied', 'select', ['operation' => 'delete', 'ids' => [20, 28]]],
            'members without an aggregate' => ['invalid', 'select', ['operation' => 'associate', 'ids' => [22]]],
            'an unknown action' => ['invalid', 'apply', ['operation' => 'truncate', 'revisions' => [20 => $revision]]],
            'a malformed graph id' => ['invalid', 'apply', ['operation' => 'delete', 'revisions' => ['20x' => $revision]]],
            'a malformed revision' => ['invalid', 'apply', ['operation' => 'delete', 'revisions' => [20 => 'x']]],
            'a stale revision' => ['conflict', 'apply', ['operation' => 'delete', 'revisions' => [20 => $revision]]],
            'graphs to join no aggregate' => ['invalid', 'apply', $this->confirmed('associate', [22], [], 20)],
            'members to leave no aggregate' => ['invalid', 'apply', $this->confirmed('disassociate', [21], [], 20)],
            'a combination without a name' => ['invalid', 'apply', $this->confirmed('combine', [20], ['aggregate_name' => ' '])],
            'a name that is too long' => ['invalid', 'apply', $this->confirmed('combine', [20], ['aggregate_name' => str_repeat('n', 129)])],
            'a tree the account may not see' => ['denied', 'apply', $this->confirmed('place-on-tree', [20], ['tree_id' => 2, 'tree_item_id' => 0])],
        ] as $case => [$expected, $action, $payload]) {
            $this->refused($expected, $action, $payload, $case);
        }
        $this->refused('denied', 'select', ['operation' => 'associate', 'ids' => [24]], 'a member the account may not see', 20);
        $this->refused('denied', 'select', ['operation' => 'associate', 'ids' => [22]], 'an aggregate the account may not see', 28);
        $delete = $this->confirmed('delete', [20]);
        [$status, $answer] = $this->worker('apply', $delete, 0, '2');
        self::assertSame([1, 'failed'], [$status, $answer['status']], 'a collector does not write');
        [$status, $answer] = $this->withUnremovableBuffer(fn(): array => $this->worker('find', []));
        self::assertSame([1, 'failed', []], [$status, $answer['status'], $answer['result']]);
        $this->db->exec('DELETE FROM user_auth_realm WHERE user_id = 9 AND realm_id = 5');
        $this->refused('denied', 'apply', $delete, 'an account without the realm');
    }

    /** @return iterable<string, array{string, string, string, list<int>, array<string, mixed>, int}> what is refused, the answer and the action */
    public static function refusedActions(): iterable
    {
        yield 'deleted graphs' => ['BEFORE DELETE ON graph_local', 'failed', 'delete', [20], [], 0];
        yield 'a converted graph' => ['BEFORE UPDATE ON graph_local', 'failed', 'convert-to-normal', [20], [], 0];
        yield 'a migrated graph' => ['BEFORE INSERT ON aggregate_graphs', 'regeneration_failed', 'migrate-template', [20], ['aggregate_template_id' => 40], 0];
        yield 'a combined graph' => ['BEFORE INSERT ON aggregate_graphs', 'regeneration_failed', 'combine', [20, 26], ['aggregate_name' => 'Both'], 0];
        yield 'a member that joins' => ['BEFORE INSERT ON graph_templates_item', 'regeneration_failed', 'associate', [22], [], 20];
        yield 'a placed graph' => ['BEFORE INSERT ON graph_tree_items', 'failed', 'place-on-tree', [20], ['tree_id' => 1, 'tree_item_id' => 0], 0];
    }

    /**
     * @param list<int> $ids
     * @param array<string, mixed> $options
     */
    #[DataProvider('refusedActions')]
    public function testARefusedWriteUndoesTheWholeAction(string $refused, string $expected, string $operation, array $ids, array $options, int $id): void
    {
        $payload = $this->confirmed($operation, $ids, $options, $id);
        $this->db->exec("CREATE TRIGGER refuse_write $refused FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused'");
        $this->refused($expected, 'apply', $payload, $refused, $id);
        $this->db->exec('DROP TRIGGER refuse_write');
        $this->accepted('apply', $payload, $id);
    }

    public function testAGraphThatCannotBeStoredOnATreeIsReported(): void
    {
        $payload = $this->confirmed('place-on-tree', [20, 26], ['tree_id' => 1, 'tree_item_id' => 0]);
        // sql_save() returns false, rather than throwing, for a table without the column.
        $this->db->exec('ALTER TABLE graph_tree_items DROP COLUMN host_grouping_type');
        $this->refused('failed', 'apply', $payload, 'a graph that cannot be stored');
    }

    /** @return array<string, mixed> a new title and new settings for template item 5 */
    private function payload(): array
    {
        [, $answer] = $this->worker('find', []);
        self::assertSame('ok', $answer['status'], json_encode($answer, JSON_THROW_ON_ERROR));

        return ['revision' => $answer['result']['revision'], 'settings' => [
            'title_format' => 'Renamed', 'template_propagation' => false, 'graph_template_id' => 1, 'aggregate_template_id' => 0,
            'gprint_prefix' => '', 'gprint_format' => false, 'graph_type' => 0, 'total' => 1, 'total_type' => 0, 'total_prefix' => '',
            'order_type' => 1, 'parameters' => [], 'items' => [5 => ['color_template' => 0, 'skip' => true, 'total' => false]],
        ]];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{int, array<string, mixed>}
     */
    private function worker(string $action, array $payload, int $id = 20, string $poller = '1'): array
    {
        return $this->runWorker('bin/legacy-aggregate-graph-editor.php', 'KADUPUL_AGGREGATE_GRAPH_RESULT', 9, $action, $payload, $id, $poller);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed> what an accepted command answers
     */
    private function accepted(string $action, array $payload, int $id = 0, string $poller = '1'): array
    {
        [$status, $answer] = $this->worker($action, $payload, $id, $poller);
        self::assertSame([0, 'ok'], [$status, $answer['status']], json_encode([$action, $payload, $answer], JSON_THROW_ON_ERROR));

        return $answer['result'];
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed>|null $result
     */
    private function refused(string $expected, string $action, array $payload, string $case, int $id = 0, ?array $result = null): void
    {
        $before = $this->state();
        [$status, $answer] = $this->worker($action, $payload, $id);
        self::assertSame([1, $expected], [$status, $answer['status']], $case . ': ' . json_encode($answer, JSON_THROW_ON_ERROR));
        if ($result !== null) {
            self::assertSame($result, $answer['result'], $case);
        }
        self::assertSame($before, $this->state(), $case);
    }

    /**
     * Confirms an action as the page does, with the revisions its confirmation showed.
     *
     * @param list<int> $ids
     * @param array<string, mixed> $options
     * @return array<string, mixed> the payload to apply
     */
    private function confirmed(string $operation, array $ids, array $options = [], int $id = 0): array
    {
        return ['operation' => $operation, 'options' => $options, 'revisions' => array_column($this->accepted('select', ['operation' => $operation, 'ids' => $ids], $id)['graphs'], 'revision', 'id')];
    }

    private function column(string $sql): array
    {
        return $this->db->query($sql)->fetchAll(\PDO::FETCH_COLUMN);
    }

    /** @return array<string, list<array<string, ?string>>> */
    private function state(): array
    {
        $state = [];
        foreach (self::TABLES as $table => $order) {
            $state[$table] = $this->db->query("SELECT * FROM $table ORDER BY $order")->fetchAll(\PDO::FETCH_ASSOC);
        }

        return $state;
    }
}
