<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

require_once __DIR__ . '/NativeWorkerCandidate.php';
require_once __DIR__ . '/UnremovableWorkerBuffer.php';

use Kadupul\Graphing\Domain\GraphTemplateInputColumn;
use PHPUnit\Framework\TestCase;

/**
 * Runs the unchanged bin/legacy-graph-editor.php for what the old graphs.php and
 * graphs_items.php did: the list, the editor, its items and each bulk action.
 *
 * The device cases are those of the removed GraphSaveDependentCallerNativeTest,
 * which ran the old graphs.php: a move carries the Graph's data sources and poller
 * items with it, and a move that may not touch every one of them changes nothing.
 *
 * The old form also posted host_id_prev, and two cases forged it. The payload has
 * no such field: the worker reads the stored device. Those cases send it anyway
 * and expect it to make no difference.
 */
abstract class GraphEditorDeviceWorkerNativeFixture extends TestCase
{
    use NativeWorkerCandidate;

    use UnremovableWorkerBuffer;

    protected const array TABLES = [
        'graph_local' => 'id', 'graph_templates_graph' => 'id', 'graph_templates_item' => 'id', 'data_local' => 'id',
        'data_template_data' => 'id', 'data_template_rrd' => 'id', 'poller_item' => 'local_data_id, rrd_name', 'probe_hooks' => 'code, graphs',
    ];

    public static function setUpBeforeClass(): void
    {
        self::prepareCandidate('graph-editor', 'bin/legacy-graph-editor.php');
        if (self::$candidate !== '') {
            // A plugin of the copy alone, which records the bulk action hook and
            // answers the hooks of the list, once a test registers them.
            mkdir(self::$candidate . '/plugins/graphprobe', 0700, true);
            file_put_contents(self::$candidate . '/plugins/graphprobe/setup.php', <<<'PHP'
                <?php
                function graphprobe_bottom(array $action): array
                {
                    db_execute_prepared('INSERT INTO probe_hooks (code, graphs) VALUES (?, ?)', [$action[0], implode(',', $action[1])]);

                    return $action;
                }

                function graphprobe_where(string $where): string
                {
                    return $where . " AND s.name = 'Site three' AND gtg.title_cache = 'Memory'";
                }

                function graphprobe_details(array $details): array
                {
                    return ['name' => 'Described by a plugin'] + $details;
                }

                function graphprobe_choices(): void
                {
                    $_SESSION['sess_user_id'] = 9;
                    foreach ([12, 13] as $device) {
                        $choices = graphWorkerTaskItemChoices(current($GLOBALS['database_sessions']), $device, -1, 0);
                        db_execute_prepared('INSERT INTO probe_hooks (code, graphs) VALUES (?, ?)', ["device $device", implode(',', array_column($choices, 'id'))]);
                    }
                }

                function graphprobe_graph(array $graph): array
                {
                    return ['title_cache' => 'Plugin title of ' . $graph['local_graph_id']] + $graph;
                }
                PHP);
        }
    }

    protected function setUp(): void
    {
        $this->createSchema('kadupul_graph_editor_');
        // User 9 may use the console and Graphs, sees device 12 and Graph 101, and not device 13.
        // Graph 101 of device 12 draws data source 301, which device 12 owns and polls.
        $this->db->exec("CREATE TABLE probe_hooks (code VARCHAR(20) NOT NULL, graphs VARCHAR(200) NOT NULL);
            INSERT INTO plugin_config (directory, name, status, author, webpage, version) VALUES ('graphprobe', 'Graph probe', 1, 'Fixture', '', '1.0');
            INSERT INTO plugin_hooks (name, hook, file, `function`, status) VALUES ('graphprobe', 'graphs_action_bottom', 'setup.php', 'graphprobe_bottom', 1);
            REPLACE INTO settings (name, value) VALUES ('auth_method', '1'), ('graph_auth_method', '3');
            INSERT INTO user_auth (id, username, password, realm, full_name, enabled, policy_graphs, policy_hosts, policy_graph_templates) VALUES (9, 'operator', '', 0, 'Operator', 'on', 2, 2, 2);
            INSERT INTO user_auth_realm (user_id, realm_id) VALUES (9, 8), (9, 5);
            INSERT INTO user_auth_perms (user_id, type, item_id) VALUES (9, 3, 12), (9, 1, 101), (9, 1, 102);
            INSERT INTO host (id, description, hostname) VALUES (12, 'Allowed device', 'allowed.invalid'), (13, 'Denied device', 'denied.invalid');");
        $this->graph(101, 301, 401, 501);
    }

    /** A Graph of device 12 with one item of its own data source. */
    protected function graph(int $graph, int $data, int $rrd, int $item): void
    {
        $this->db->exec("INSERT INTO graph_local (id, host_id, graph_template_id, snmp_query_id, snmp_index) VALUES ($graph, 12, 0, 0, '');
            INSERT INTO graph_templates_graph (id, local_graph_id, graph_template_id, title, title_cache, height, width, base_value, image_format_id) VALUES ($graph + 100, $graph, 0, 'Before', 'Before', 100, 300, 1000, 1);
            INSERT INTO graph_templates_item (id, hash, local_graph_id, graph_template_id, task_item_id, graph_type_id, sequence) VALUES ($item, '', $graph, 0, $rrd, 4, 1);
            INSERT INTO data_local (id, host_id) VALUES ($data, 12);
            INSERT INTO data_template_data (local_data_id, name, name_cache) VALUES ($data, 'Source', 'Source');
            INSERT INTO data_template_rrd (id, hash, local_data_id, data_source_name) VALUES ($rrd, '', $data, 'value');
            INSERT INTO poller_item (local_data_id, host_id, rrd_name, rrd_path) VALUES ($data, 12, 'value', '/fixture/$data.rrd');");
    }

    /**
     * Besides Graph 101 without a template: 102 from a template, 103 from a data query, and
     * 104 without a device. 105 belongs to the denied device and 106 is an aggregate.
     */
    protected function catalog(): void
    {
        foreach ([102 => 'Memory', 103 => 'Traffic', 104 => '', 105 => 'Denied', 106 => 'Aggregate'] as $graph => $title) {
            $this->graph($graph, $graph + 200, $graph + 300, $graph + 400);
            $this->db->exec("UPDATE graph_templates_graph SET title = '$title', title_cache = '$title', height = $graph WHERE local_graph_id = $graph");
        }
        $this->db->exec("INSERT INTO sites (id, name) VALUES (3, 'Site three'), (4, 'Site four');
            UPDATE host SET site_id = 3 WHERE id = 12;
            INSERT INTO graph_templates (id, hash, name) VALUES (5, 'a5', 'Memory template'), (6, 'a6', 'Interface template');
            INSERT INTO snmp_query (id, hash, name) VALUES (7, 'b7', 'Interfaces');
            INSERT INTO snmp_query_graph (id, hash, snmp_query_id, name, graph_template_id) VALUES (71, 'c1', 7, 'In/Out Bits', 6);
            INSERT INTO graph_tree (id, name) VALUES (81, 'Allowed tree'), (82, 'Denied tree');
            INSERT INTO aggregate_graphs (id, aggregate_template_id, local_graph_id, title_format) VALUES (1, 0, 106, 'Aggregate');
            UPDATE graph_local SET graph_template_id = 5 WHERE id = 102;
            UPDATE graph_templates_graph SET graph_template_id = 5 WHERE local_graph_id = 102;
            UPDATE graph_local SET graph_template_id = 6, snmp_query_id = 7, snmp_query_graph_id = 71, snmp_index = '1' WHERE id = 103;
            UPDATE graph_templates_graph SET graph_template_id = 6 WHERE local_graph_id = 103;
            UPDATE graph_local SET host_id = 0 WHERE id = 104;
            UPDATE graph_local SET host_id = 13 WHERE id = 105;
            UPDATE user_auth SET policy_trees = 2 WHERE id = 9;
            INSERT INTO user_auth_perms (user_id, type, item_id) VALUES (9, 1, 103), (9, 1, 104), (9, 1, 106), (9, 2, 81), (9, 4, 5), (9, 4, 6)");
    }

    /**
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    protected function listing(array $filters = []): array
    {
        [$status, $answer] = $this->worker('list', $filters);
        self::assertSame([0, 'ok'], [$status, $answer['status']], json_encode([$filters, $answer], JSON_THROW_ON_ERROR));

        return $answer['result'];
    }

    /**
     * Graph 102 of device 12 comes from graph template 5, which leaves the title and the height to the graph and has
     * one input for every column of its LINE1 item 51. Item 52 is its legend. Graph template 6 is a second one.
     */
    protected function templated(): void
    {
        $this->graph(102, 302, 402, 502);
        $this->db->exec("INSERT INTO graph_templates (id, hash, name) VALUES (5, 'a5', 'Memory template'), (6, 'a6', 'Swap template');
            INSERT INTO graph_templates_graph (id, local_graph_id, graph_template_id, title, t_title, height, t_height, width, base_value, image_format_id) VALUES
                (50, 0, 5, 'Memory', 'on', 120, 'on', 500, 1000, 1), (60, 0, 6, 'Swap', '', 90, '', 400, 1024, 3);
            INSERT INTO data_template (id, hash, name) VALUES (8, 'f8', 'Memory source');
            INSERT INTO data_template_rrd (id, hash, local_data_id, data_template_id, data_source_name) VALUES (80, '', 0, 8, 'value');
            INSERT INTO graph_templates_item (id, hash, local_graph_id, graph_template_id, task_item_id, color_id, graph_type_id, consolidation_function_id, gprint_id, text_format, sequence) VALUES
                (51, '', 0, 5, 80, 9, 4, 1, 2, 'Used', 1), (52, '', 0, 5, 80, 0, 9, 4, 2, 'Current:', 2), (61, '', 0, 6, 80, 11, 7, 1, 2, 'Swapped', 1);
            UPDATE graph_local SET graph_template_id = 5 WHERE id = 102;
            UPDATE graph_templates_graph SET graph_template_id = 5, local_graph_template_graph_id = 50 WHERE local_graph_id = 102;
            UPDATE graph_templates_item SET graph_template_id = 5, local_graph_template_item_id = 51, color_id = 9, consolidation_function_id = 1, gprint_id = 2, text_format = 'Used' WHERE id = 502;
            INSERT INTO graph_templates_item (id, hash, local_graph_id, graph_template_id, local_graph_template_item_id, task_item_id, graph_type_id, consolidation_function_id, gprint_id, text_format, sequence) VALUES (512, '', 102, 5, 52, 402, 9, 4, 2, 'Current:', 2)");
        foreach (GraphTemplateInputColumn::cases() as $position => $column) {
            $input = 20 + $position;
            $this->db->exec("INSERT INTO graph_template_input (id, hash, graph_template_id, name, column_name) VALUES ($input, 'i$input', 5, 'Input {$column->value}', '{$column->value}');
                INSERT INTO graph_template_input_defs (graph_template_input_id, graph_template_item_id) VALUES ($input, 51)");
        }
    }

    /** @return array<string, mixed> an open editor */
    protected function editor(int $graph, array $payload = []): array
    {
        [$status, $answer] = $this->worker('find', $payload, $graph);
        self::assertSame([0, 'ok'], [$status, $answer['status']], json_encode($answer, JSON_THROW_ON_ERROR));

        return $answer['result'];
    }

    /** The input of graph template 5 that sets a column. */
    protected function input(string $column): int
    {
        return (int) $this->db->query("SELECT id FROM graph_template_input WHERE column_name = '$column'")->fetchColumn();
    }

    /**
     * @param array<string, mixed> $settings
     * @return array{string, array<string, mixed>} the status and result of a save by an editor opened now
     */
    protected function save(int $graph, array $settings): array
    {
        [, $answer] = $this->worker('save', ['settings' => $settings, 'revision' => $graph === 0 ? '' : $this->revision($graph)], $graph);

        return [$answer['status'], $answer['result']];
    }

    /** @return array<string, mixed> */
    protected function row(string $table, int $id): array
    {
        return $this->db->query("SELECT * FROM $table WHERE id = $id")->fetch(\PDO::FETCH_ASSOC);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{string, array<string, mixed>} the status and result of a command that the worker refuses
     */
    protected function refusal(string $action, array $payload, int $id = 0): array
    {
        [$status, $answer] = $this->worker($action, $payload, $id);
        self::assertSame(1, $status, json_encode([$action, $payload, $answer], JSON_THROW_ON_ERROR));

        return [$answer['status'], $answer['result']];
    }

    /** The Graph's revision, with the case applied around the read that the editor made. */
    protected function arrange(string $case): string
    {
        // The data query association is part of the revision; the other cases change
        // owners or permissions after the page has been read.
        $association = $case === 'SNMP Graph';
        $revision = $association ? '' : $this->revision(101);
        $change = match ($case) {
            'plain' => '',
            'foreign linked source' => 'UPDATE data_local SET host_id = 13 WHERE id = 301; UPDATE poller_item SET host_id = 13 WHERE local_data_id = 301',
            'foreign source record alone' => 'UPDATE data_local SET host_id = 13 WHERE id = 301',
            'foreign poller owner' => 'UPDATE poller_item SET host_id = 13 WHERE local_data_id = 301',
            'SNMP Graph' => 'UPDATE graph_local SET snmp_query_id = 7 WHERE id = 101',
            // Restrictive policy and no exception for the Graph.
            'Graph not permitted' => "REPLACE INTO settings (name, value) VALUES ('graph_auth_method', '2'); DELETE FROM user_auth_perms WHERE type = 1 AND item_id = 101",
            // The device alone makes the Graph visible, so it stops being visible once moved off it.
            'visible only through its device' => "REPLACE INTO settings (name, value) VALUES ('graph_auth_method', '1'); DELETE FROM user_auth_perms WHERE type = 1",
        };
        if ($change !== '') {
            $this->db->exec($change);
        }

        return $association ? $this->revision(101) : $revision;
    }

    /** @return iterable<string, array{string, int, ?int, bool}> case, destination, forged previous device, allowed */
    public static function saves(): iterable
    {
        yield 'foreign linked source' => ['foreign linked source', 0, null, false];
        yield 'foreign linked source, forged previous' => ['foreign linked source', 0, 0, false];
        yield 'foreign source record alone' => ['foreign source record alone', 0, null, false];
        yield 'foreign poller owner' => ['foreign poller owner', 0, null, false];
        yield 'admitted non-device move' => ['plain', 0, null, true];
        yield 'admitted forged previous still moves children' => ['plain', 0, 0, true];
        yield 'unchanged SNMP device' => ['SNMP Graph', 12, null, true];
        yield 'unchanged SNMP device, forged previous' => ['SNMP Graph', 12, 0, true];
        yield 'denied destination' => ['plain', 13, null, false];
        yield 'SNMP association preserved' => ['SNMP Graph', 0, null, false];
        // Passes the review before the save and fails the one repeated after it.
        yield 'refused on the second review' => ['visible only through its device', 0, null, false];
    }

    /** @return iterable<string, array{string, ?int, bool}> case, destination, allowed */
    public static function bulkChanges(): iterable
    {
        yield 'persisted Graph policy refused' => ['Graph not permitted', 0, false];
        yield 'admitted None' => ['plain', 0, true];
        yield 'admitted positive destination' => ['plain', 12, true];
        yield 'denied positive destination' => ['plain', 13, false];
        yield 'missing destination' => ['plain', null, false];
        yield 'foreign linked source' => ['foreign linked source', 0, false];
        yield 'foreign source record alone' => ['foreign source record alone', 0, false];
        yield 'foreign poller owner' => ['foreign poller owner', 0, false];
        yield 'SNMP association preserved' => ['SNMP Graph', 0, false];
    }

    protected function assertOwners(int $graph, int $graphDevice, int $sourceDevice, string $title): void
    {
        $data = $graph + 200;
        $row = $this->db->query("SELECT gl.host_id, gtg.title, gtg.title_cache, dl.host_id AS data_host, pi.host_id AS poller_host
            FROM graph_local gl INNER JOIN graph_templates_graph gtg ON gtg.local_graph_id = gl.id
            INNER JOIN data_local dl ON dl.id = $data INNER JOIN poller_item pi ON pi.local_data_id = dl.id
            WHERE gl.id = $graph")->fetch(\PDO::FETCH_ASSOC);
        self::assertSame([(string) $graphDevice, $title, $title, (string) $sourceDevice, (string) $sourceDevice], array_values($row));
    }

    /**
     * What the confirmation page of an action offers.
     *
     * @param list<int> $graphs
     * @return array<string, mixed>
     */
    protected function confirmation(string $operation, array $graphs, int $tree = 0): array
    {
        [$status, $answer] = $this->worker('select', ['operation' => $operation, 'ids' => $graphs, 'tree_id' => $tree]);
        self::assertSame([0, 'ok'], [$status, $answer['status']], $operation . json_encode($answer, JSON_THROW_ON_ERROR));

        return $answer['result'];
    }

    /**
     * Confirms an action on Graphs that nobody changed since the page was read.
     *
     * @param list<int> $graphs
     * @param array<string, mixed> $options
     * @return array{string, array<string, mixed>} the status and result
     */
    protected function apply(string $operation, array $graphs, array $options = []): array
    {
        $revisions = [];
        foreach ($graphs as $graph) {
            $revisions[$graph] = $this->revision($graph);
        }
        [$status, $answer] = $this->worker('apply', ['operation' => $operation, 'revisions' => $revisions, 'options' => $options]);
        self::assertSame($answer['status'] === 'ok' ? 0 : 1, $status);

        return [$answer['status'], $answer['result']];
    }

    /** @return list<string> "code:graphs" for every bulk action that the plugin was told about */
    protected function told(): array
    {
        return array_map(static fn(array $row): string => $row['code'] . ':' . $row['graphs'], $this->state()['probe_hooks']);
    }

    /** The revision the confirmation page is given, read while the Graph is still permitted. */
    protected function revision(int $graph): string
    {
        [, $answer] = $this->worker('select', ['operation' => 'change-device', 'ids' => [$graph]]);
        self::assertSame('ok', $answer['status'], json_encode($answer, JSON_THROW_ON_ERROR));

        return $answer['result']['items'][0]['revision'];
    }

    /**
     * @param array<int, string> $revisions
     * @return array{int, array<string, mixed>}
     */
    protected function changeDevice(array $revisions, ?int $destination): array
    {
        return $this->worker('apply', ['operation' => 'change-device', 'revisions' => $revisions, 'options' => $destination === null ? [] : ['host_id' => $destination]]);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{int, array<string, mixed>}
     */
    protected function worker(string $action, array $payload, int $id = 0): array
    {
        return $this->runWorker('bin/legacy-graph-editor.php', 'KADUPUL_GRAPH_EDITOR_RESULT', 9, $action, $payload, $id);
    }

    /** @return array<string, list<array<string, ?string>>> */
    protected function state(): array
    {
        $state = [];
        foreach (self::TABLES as $table => $order) {
            $state[$table] = $this->db->query("SELECT * FROM $table ORDER BY $order")->fetchAll(\PDO::FETCH_ASSOC);
        }

        return $state;
    }
}

pest()->extend(GraphEditorDeviceWorkerNativeFixture::class);

dataset('saves', GraphEditorDeviceWorkerNativeFixture::saves(...));

dataset('bulk changes', GraphEditorDeviceWorkerNativeFixture::bulkChanges(...));

test('the list shows the permitted graphs and their sources', function (): void {
    $this->catalog();
    $page = $this->listing();
    expect($page['records'])->toBe([
        ['id' => 104, 'title' => '#104', 'source_type' => 'Not Templated', 'source_name' => 'Not Templated', 'size' => '104x300'],
        ['id' => 101, 'title' => 'Before', 'source_type' => 'Not Templated', 'source_name' => 'Not Templated', 'size' => '100x300'],
        ['id' => 102, 'title' => 'Memory', 'source_type' => 'Graph Template', 'source_name' => 'Memory template', 'size' => '102x300'],
        ['id' => 103, 'title' => 'Traffic', 'source_type' => 'Data Query', 'source_name' => 'In/Out Bits', 'size' => '103x300'],
    ]);
    expect([$page['has_next'], $page['can_create'], $page['header']])->toBe([false, false, 'Graph Management [ All Devices ]']);
    expect($page['trees'])->toBe([['id' => 81, 'name' => 'Allowed tree']]);
    expect(array_column($page['templates'], 'name', 'id'))->toBe(['dq_71' => 'Interface template [In/Out Bits]', 'cg_5' => 'Memory template']);
    self::assertStringNotContainsString('Denied', json_encode($page, JSON_THROW_ON_ERROR));

    $this->db->exec("REPLACE INTO settings (name, value) VALUES ('grds_creation_method', '1')");
    expect($this->listing(['host_id' => 0])['can_create'])->toBeTrue();
    $this->db->exec('DELETE FROM user_auth_perms WHERE type = 2');
    expect($this->listing()['trees'])->toBe([], 'no permitted tree');
});

test('each filter and sort selects what the old list did', function (): void {
    $this->catalog();
    foreach ([
        'device' => [['host_id' => 12], [101, 102, 103], 'Graph Management [ Allowed device ]'],
        'no device' => [['host_id' => 0], [104], 'Graph Management [ Non Device Based ]'],
        'denied device' => [['host_id' => 13], [], 'Graph Management [ All Devices ]'],
        'site' => [['site_id' => 3], [101, 102, 103], null],
        'another site' => [['site_id' => 4], [], null],
        'no site' => [['site_id' => 0], [104], null],
        'no template' => [['template_id' => '0'], [104, 101], null],
        'template' => [['template_id' => 'cg_5'], [102], null],
        'template by its bare id' => [['template_id' => '6'], [103], null],
        'data query graph type' => [['template_id' => 'dq_71'], [103], null],
        'source without a template' => [['source' => 0], [104, 101], null],
        'source graph template' => [['source' => 1], [102], null],
        'source data query' => [['source' => 2], [103], null],
        'title' => [['rfilter' => '^Mem'], [102], null],
        'template name' => [['rfilter' => 'Interface'], [103], null],
        'graph id' => [['rfilter' => '101'], [101], null],
        'custom list, without the denied one' => [['local_graph_ids' => '103,105,101'], [101, 103], 'Graph Management [ Custom Graphs List Applied - Clear to Reset ]'],
        'custom list of nothing valid' => [['local_graph_ids' => 'x'], [], null],
        'by id, descending' => [['sort_column' => 'local_graph_id', 'sort_direction' => 'DESC'], [104, 103, 102, 101], null],
        'by size' => [['sort_column' => 'height'], [101, 102, 103, 104], null],
        'by source type' => [['sort_column' => 'graph_source'], [101, 104, 103, 102], null],
        'by source name' => [['sort_column' => 'source_name', 'sort_direction' => 'DESC', 'host_id' => 12], [102, 103, 101], null],
    ] as $case => [$filters, $expected, $header]) {
        $page = $this->listing($filters);
        expect(array_column($page['records'], 'id'))->toBe($expected, $case);
        if ($header !== null) {
            expect($page['header'])->toBe($header, $case);
        }
    }
    $first = $this->listing(['rows' => 3, 'page' => 1]);
    $second = $this->listing(['rows' => 3, 'page' => 2]);
    expect([array_column($first['records'], 'id'), $first['has_next']])->toBe([[104, 101, 102], true]);
    expect([array_column($second['records'], 'id'), $second['has_next']])->toBe([[103], false]);
});

test('plugins narrow the list and name the graphs of their own', function (): void {
    $this->catalog();
    $this->db->exec("DELETE FROM snmp_query_graph;
        DELETE FROM graph_templates;
        UPDATE graph_local SET snmp_query_graph_id = 0 WHERE id = 103;");
    // A template or graph type that is gone is named so, not shown as a graph that never had one.
    expect(array_column($this->listing(['host_id' => 12])['records'], 'source_name', 'id'))->toBe([101 => 'Not Templated', 102 => 'Not Found', 103 => 'Damaged Graph']);
    $this->db->exec("INSERT INTO plugin_hooks (name, hook, file, `function`, status) VALUES ('graphprobe', 'customize_template_details', 'setup.php', 'graphprobe_details', 1),
        ('graphprobe', 'customize_graph', 'setup.php', 'graphprobe_graph', 1)");
    $named = $this->listing(['host_id' => 12])['records'];
    expect(array_column($named, 'source_name', 'id'))->toBe([101 => 'Described by a plugin', 102 => 'Not Found', 103 => 'Damaged Graph']);
    expect(array_column($named, 'title', 'id'))->toBe([101 => 'Plugin title of 101', 102 => 'Memory', 103 => 'Traffic']);
    $this->db->exec("INSERT INTO plugin_hooks (name, hook, file, `function`, status) VALUES ('graphprobe', 'graphs_sql_where', 'setup.php', 'graphprobe_where', 1)");
    expect(array_column($this->listing()['records'], 'id'))->toBe([102]);
});

test('orphaned graphs are those whose data source is gone', function (): void {
    $this->catalog();
    // 101 draws an orphaned data source, 104 one that no longer exists, and 103 lost its index.
    // 102 draws the total of its data sources, which is a CDEF without a data source of its own.
    $this->db->exec("UPDATE data_local SET orphan = 1 WHERE id = 301;
        DELETE FROM data_template_rrd WHERE id = 404;
        UPDATE graph_local SET snmp_index = '' WHERE id = 103;
        INSERT INTO cdef (id, hash, name) VALUES (900, 'd1', 'Total'), (901, 'd2', 'Total bytes');
        INSERT INTO cdef_items (id, hash, cdef_id, sequence, type, value) VALUES (9001, 'e1', 900, 1, 4, 'ALL_DATA_SOURCES_NODUPS'), (9002, 'e2', 901, 1, 6, 'ALL_DATA_SOURCES_NODUPS,8,*');
        UPDATE graph_templates_item SET task_item_id = 0, cdef_id = 900 WHERE local_graph_id = 102");
    foreach ([
        'every orphan' => [[], [104, 101, 103]],
        'without a template' => [['template_id' => '0'], [104, 101]],
        'of a data query' => [['template_id' => 'dq_71'], [103]],
        'by title' => [['rfilter' => 'Traffic'], [103]],
        'of a device' => [['host_id' => 12], [101, 103]],
        'of a site' => [['site_id' => 3], [101, 103]],
        'of no site' => [['site_id' => 0], [104]],
        'of a denied device' => [['host_id' => 13], []],
        'in a custom list' => [['local_graph_ids' => '101,102'], [101]],
    ] as $case => [$filters, $expected]) {
        expect(array_column($this->listing(['orphans' => true] + $filters)['records'], 'id'))->toBe($expected, $case);
    }
    $this->db->exec('UPDATE graph_templates_item SET cdef_id = 901 WHERE local_graph_id = 102');
    self::assertNotContains(102, array_column($this->listing(['orphans' => true])['records'], 'id'));
});

test('every action refuses a missing a denied and a changed graph', function (): void {
    $this->catalog();
    $stale = str_repeat('0', 64);
    $settings = ['template_spec' => '0', 'host_id' => 0, 'graph_fields' => ['title' => 'After']];
    $before = $this->state();
    foreach ([
        'open' => ['find', [], false],
        'save' => ['save', ['settings' => $settings, 'revision' => $stale], true],
        'open an item' => ['find_item', ['item_id' => 501], false],
        'save an item' => ['save_item', ['item_id' => 501, 'item' => ['text_format' => 'After'], 'revision' => $stale], true],
        'move an item' => ['move_item', ['item_id' => 501, 'direction' => 'up', 'revision' => $stale], true],
        'remove an item' => ['remove_item', ['item_id' => 501, 'revision' => $stale], true],
    ] as $case => [$action, $payload, $revised]) {
        expect($this->refusal($action, $payload, 999))->toBe(['not_found', ['message' => 'Graph not found.']], $case);
        expect($this->refusal($action, $payload, 105))->toBe(['denied', []], $case);
        if ($revised) {
            expect($this->refusal($action, $payload, 101))->toBe(['conflict', ['message' => 'Graph changed.']], $case);
        }
    }
    $apply = static fn(int $graph): array => ['operation' => 'reapply-names', 'revisions' => [$graph => $stale]];
    expect($this->refusal('apply', $apply(999)))->toBe(['not_found', ['message' => 'One or more selected Graphs no longer exist.']]);
    expect($this->refusal('apply', $apply(105)))->toBe(['denied', []]);
    expect($this->refusal('apply', $apply(101)))->toBe(['conflict', ['message' => 'One or more selected Graphs changed.']]);
    expect($this->state())->toBe($before);

    // A Graph without its own row is in no list and opens nowhere.
    $this->db->exec('DELETE FROM graph_templates_graph WHERE local_graph_id = 101');
    expect($this->refusal('find', [], 101))->toBe(['denied', []]);
});

test('a change made meanwhile refuses the save and the whole selection', function (): void {
    $this->catalog();
    $revisions = [102 => $this->revision(102), 101 => $this->revision(101)];
    $this->db->exec("UPDATE graph_templates_graph SET title = 'Renamed meanwhile' WHERE local_graph_id = 101");
    $before = $this->state();
    $settings = ['template_spec' => '0', 'host_id' => 12, 'graph_fields' => ['title' => 'After']];
    expect($this->refusal('save', ['settings' => $settings, 'revision' => $revisions[101]], 101))->toBe(['conflict', ['message' => 'Graph changed.']]);
    // Graph 102 did not change and comes first, but the selection is changed as a whole or not at all.
    [$status, $answer] = $this->changeDevice($revisions, 0);
    expect([$status, $answer['status'], $answer['result']])->toBe([1, 'conflict', ['message' => 'One or more selected Graphs changed.']]);
    expect($this->state())->toBe($before);
    [$status, $answer] = $this->changeDevice([102 => $revisions[102]], 0);
    expect([$status, $answer['status']])->toBe([0, 'ok'], json_encode($answer, JSON_THROW_ON_ERROR));
});

test('the editor offers what the template leaves to the graph', function (): void {
    $this->templated();
    $this->db->exec("UPDATE graph_templates_item SET alpha = '80' WHERE id = 502;
        INSERT INTO graph_template_input (id, hash, graph_template_id, name, column_name) VALUES (90, 'i90', 5, 'Unsupported', 'hash'), (91, 'i91', 5, 'Without an item', 'color_id');
        INSERT INTO graph_template_input_defs (graph_template_input_id, graph_template_item_id) VALUES (90, 51)");
    $editor = $this->editor(102);
    expect([$editor['title'], $editor['graph_template_id'], $editor['template_spec'], $editor['graph_template_name'], $editor['host_id'], $editor['host_label']])->toBe(['Before', 5, '5', 'Memory template', 12, 'Allowed device (allowed.invalid)']);
    // A graph with a template and a device keeps both, as the hidden fields of the old form did.
    expect([$editor['can_change_template'], $editor['can_change_device'], $editor['multi_device'], $editor['untemplated']])->toBe([false, false, false, false]);
    expect(array_keys(array_filter($editor['editable_graph_fields'])))->toBe(['title', 'height']);
    expect([$editor['graph_values']['title'], $editor['graph_values']['height']])->toBe(['Before', '100']);
    expect([$editor['items'], $editor['related_data_sources'], $editor['debug_command']])->toBe([[], [['id' => 302, 'name' => 'Source']], null]);
    expect($editor['revision'])->toBe($this->revision(102));

    $inputs = array_column($editor['input_fields'], null, 'column_name');
    // The unsupported input and the one that names no item of the graph are left out.
    expect($editor['input_fields'])->toHaveCount(count(GraphTemplateInputColumn::cases()));
    expect(array_column($editor['input_fields'], 'kind', 'column_name'))->toBe([
        'alpha' => 'choice', 'cdef_id' => 'choice', 'color_id' => 'choice', 'consolidation_function_id' => 'choice', 'dash_offset' => 'text', 'dashes' => 'text', 'gprint_id' => 'choice', 'graph_type_id' => 'choice',
        'hard_return' => 'checkbox', 'line_width' => 'text', 'sequence' => 'text', 'shift' => 'checkbox', 'task_item_id' => 'choice', 'text_format' => 'text', 'textalign' => 'choice', 'value' => 'text', 'vdef_id' => 'choice',
    ]);
    expect([$inputs['color_id']['value'], $inputs['task_item_id']['value'], $inputs['graph_type_id']['value'], $inputs['text_format']['value']])->toBe(['9', '402', '4', 'Used']);
    expect(array_replace(['0' => '', '402' => '', '401' => ''], $inputs['task_item_id']['choices']))->toBe(['0' => 'None', '402' => 'Source (value)', '401' => 'Source (value)']);
    expect([$inputs['color_id']['choices']['0'], $inputs['color_id']['choices']['9'], $inputs['color_id']['choices']['5']])->toBe(['None', 'Red (#FF0000)', '#C0C0C0']);
    expect([$inputs['graph_type_id']['choices']['4'], $inputs['consolidation_function_id']['choices']['1'], $inputs['cdef_id']['choices']['0'], $inputs['gprint_id']['choices']['2']])->toBe(['LINE1', 'AVERAGE', 'None', 'Normal']);
    // A stored value that no list offers stays the selected one.
    expect([$inputs['alpha']['choices']['80'], $inputs['alpha']['choices']['FF'], $inputs['textalign']['choices']['']])->toBe(['#80', '100%', 'None']);
    self::assertStringNotContainsString('Denied', json_encode($editor, JSON_THROW_ON_ERROR));
});

test('a save stores the fields and the inputs of a templated graph', function (): void {
    $this->templated();
    $settings = ['template_spec' => '5', 'host_id' => 12, 'graph_fields' => ['title' => 'After |host_description|', 'height' => '150'], 'input_values' => [
        $this->input('color_id') => '', $this->input('text_format') => 'New text', $this->input('hard_return') => 'on', $this->input('alpha') => '7F',
        $this->input('task_item_id') => '401', $this->input('line_width') => '', 999 => 'of no input']];
    expect($this->save(102, $settings))->toBe(['ok', ['id' => 102, 'changed' => true, 'untemplated_step' => false, 'host_id' => 12]]);
    $graph = $this->row('graph_templates_graph', 202);
    expect([$graph['title'], $graph['title_cache'], $graph['height'], $graph['width'], $graph['graph_template_id'], $graph['local_graph_template_graph_id']])->toBe(['After |host_description|', 'After Allowed device', '150', '300', '5', '50']);
    $item = $this->row('graph_templates_item', 502);
    expect([$item['color_id'], $item['text_format'], $item['hard_return'], $item['alpha'], $item['task_item_id'], $item['line_width']])->toBe(['0', 'New text', 'on', '7F', '401', '0.00']);
    // The inputs name item 51, so the graph's copy of item 52 keeps its values.
    $legend = $this->row('graph_templates_item', 512);
    expect([$legend['text_format'], $legend['alpha'], $legend['task_item_id']])->toBe(['Current:', 'FF', '402']);
    expect((int) $this->db->query("SELECT value FROM settings WHERE name = 'time_last_change_graph'")->fetchColumn())->toBeGreaterThan(0);
    // The same form again stores the same values.
    expect($this->save(102, $settings))->toBe(['ok', ['id' => 102, 'changed' => false, 'untemplated_step' => false, 'host_id' => 12]]);
    // A field that is not sent keeps its value.
    $label = str_repeat('界', 100);
    expect($this->save(102, ['input_values' => [$this->input('line_width') => '1,25', $this->input('text_format') => $label]] + $settings)[0])->toBe('ok');
    $item = $this->row('graph_templates_item', 502);
    expect([$item['line_width'], $item['text_format'], $item['alpha'], $item['task_item_id']])->toBe(['1.25', $label, '7F', '401']);
});

test('a graph with a template opens locked unless the user or the installation unlocks it', function (): void {
    $this->templated();
    expect([$this->editor(102)['locked'], $this->editor(102, ['locked' => false])['locked'], $this->editor(102, ['locked' => null])['locked']])->toBe([true, false, true]);
    $this->db->exec("REPLACE INTO settings (name, value) VALUES ('graphs_auto_unlock', 'on')");
    expect([$this->editor(102)['locked'], $this->editor(102, ['locked' => true])['locked']])->toBe([false, true]);
    // A graph without a template has nothing to lock.
    expect($this->editor(101, ['locked' => true])['locked'])->toBeFalse();
});

test('the debug view shows the command and what rrdtool says to it', function (): void {
    // Stands in for RRDtool: it refuses a graph with this title and draws every other one.
    $rrdtool = self::$candidate . '/plugins/graphprobe/rrdtool';
    file_put_contents($rrdtool, "#!/bin/sh\ncase \"$(cat)\" in *Refused*) echo 'ERROR: Fixture <refusal>';; *) printf '\\211PNG fixture';; esac\n");
    chmod($rrdtool, 0700);
    $source = realpath(self::$candidate) . '/rra/debug_301.rrd';
    $this->db->exec("REPLACE INTO settings (name, value) VALUES ('path_rrdtool', '$rrdtool'); UPDATE data_template_data SET data_source_path = '<path_rra>/debug_301.rrd' WHERE local_data_id = 301");

    expect([($plain = $this->editor(101))['debug_command'], $plain['debug_output']])->toBe([null, null]);
    // Without a file of its data source the graph is not drawn, and both answers say why.
    $missing = $this->editor(101, ['debug' => true]);
    expect([$missing['debug_output'], $missing['debug_output']])->toBe([$missing['debug_command'], 'ERROR: RRD file does not exist: ' . $source]);

    file_put_contents($source, 'fixture');
    try {
        $drawn = $this->editor(101, ['debug' => true]);
        self::assertStringStartsWith($rrdtool . ' graph ', $drawn['debug_command']);
        self::assertMatchesRegularExpression('~\nRRDtool Command lengths = [0-9]+ characters\.\z~', $drawn['debug_command']);
        self::assertStringNotContainsString('<', str_replace('<path_rra>', '', $drawn['debug_command']));
        expect($drawn['debug_output'])->toBe('OK');

        $this->db->exec("UPDATE graph_templates_graph SET title = 'Refused', title_cache = 'Refused' WHERE local_graph_id = 101");
        expect($this->editor(101, ['debug' => true])['debug_output'])->toBe('ERROR: Fixture <refusal>');
    } finally {
        unlink($source);
    }
});

test('an answer that cannot be separated from other output is no success', function (): void {
    expect(self::withUnremovableBuffer(fn(): array => $this->refusal('find', [], 101)))->toBe(['failed', []]);
});

test('a command the worker does not know changes nothing', function (): void {
    $before = $this->state();
    expect($this->refusal('rename', ['revision' => $this->revision(101)], 101)[1]['message'] ?? null)->toBe('Invalid command.');
    expect($this->refusal('find', [], 4294967296)[1]['message'] ?? null)->toBe('Invalid command.');
    expect($this->state())->toBe($before);
});

test('a template whose data input is not whitelisted makes no graph', function (): void {
    $this->templated();
    $before = $this->state();
    $config = self::$candidate . '/include/config.php';
    $original = (string) file_get_contents($config);
    // A whitelist that is configured and missing permits no data input at all.
    file_put_contents($config, "\n\$input_whitelist = __DIR__ . '/no-such-whitelist.json';\n", FILE_APPEND);
    try {
        [$status, $result] = $this->save(0, ['template_spec' => '5', 'host_id' => 12]);
    } finally {
        file_put_contents($config, $original);
    }
    expect([$status, $result['message'] ?? null])->toBe(['rejected', 'Unable to create Graph from the selected Graph Template.']);
    expect($this->state())->toBe($before);
});

test('a refused save stores nothing', function (): void {
    $this->templated();
    $before = $this->state();
    $settings = ['template_spec' => '5', 'host_id' => 12];
    foreach ([
        'no title' => [['graph_fields' => ['title' => ' ']], 'g_title'],
        'a height of zero' => [['graph_fields' => ['height' => '0']], 'g_height'],
        'a width that is no number' => [['graph_fields' => ['width' => '5x']], 'g_width'],
        'a base value beyond its column' => [['graph_fields' => ['base_value' => '10000000']], 'g_base_value'],
        'an upper limit that is no number' => [['graph_fields' => ['upper_limit' => 'high']], 'g_upper_limit'],
        'a lower limit that is no number' => [['graph_fields' => ['lower_limit' => '1-2']], 'g_lower_limit'],
        'an exponent with a fraction' => [['graph_fields' => ['unit_exponent_value' => '1.5']], 'g_unit_exponent_value'],
        'half a right axis' => [['graph_fields' => ['right_axis' => '5']], 'g_right_axis'],
        'a negative right axis format' => [['graph_fields' => ['right_axis_format' => '-1']], 'g_right_axis_format'],
        'a unit length that is no number' => [['graph_fields' => ['unit_length' => 'x']], 'g_unit_length'],
        'a tab width that is no number' => [['graph_fields' => ['tab_width' => 'x']], 'g_tab_width'],
        'a template that does not exist' => [['template_spec' => '99'], 'template_spec'],
        'a malformed template' => [['template_spec' => '5_'], 'template_spec'],
        'an invalid input value' => [['input_values' => [$this->input('color_id') => 'red']], 'inp_' . $this->input('color_id')],
        'an invalid input value after a valid one' => [['input_values' => [$this->input('alpha') => '7F', $this->input('line_width') => '999.9']], 'inp_' . $this->input('line_width')],
        'an input value that is no text' => [['input_values' => [$this->input('alpha') => ['FF']]], 'inp_' . $this->input('alpha')],
    ] as $case => [$change, $field]) {
        [$status, $result] = $this->save(102, $change + $settings);
        expect([$status, $result['field'] ?? null])->toBe(['rejected', $field], $case);
    }
    expect($this->refusal('save', ['revision' => ''], 102))->toBe(['rejected', ['message' => 'Invalid Graph request.', 'field' => null, 'parameters' => []]]);
    expect($this->save(102, ['template_spec' => '5']))->toBe(['denied', []], 'no device');
    expect($this->save(102, ['template_spec' => '5', 'host_id' => 13]))->toBe(['denied', []], 'a denied device');
    expect($this->save(102, ['template_spec' => '5', 'host_id' => 99]))->toBe(['denied', []], 'a missing device');
    $this->db->exec("UPDATE graph_template_input SET column_name = 'hash' WHERE column_name = 'value'");
    [$status, $result] = $this->save(102, $settings);
    expect([$status, $result['message']])->toBe(['rejected', 'Graph Template contains an unsupported input definition.']);
    expect($this->state())->toBe($before);
});

test('a save applies another template or another graph type of the same template', function (): void {
    $this->templated();
    $this->db->exec('UPDATE graph_local SET host_id = 0 WHERE id = 102; UPDATE data_local SET host_id = 0 WHERE id = 302');
    $editor = $this->editor(102);
    expect([$editor['can_change_template'], $editor['can_change_device'], $editor['templates']])->toBe([true, true, ['5' => 'Memory template', '6' => 'Swap template']]);
    expect($this->save(102, ['template_spec' => '6', 'host_id' => 0])[0])->toBe('ok');
    // The template's own values replace those of the graph, and its item draws the graph's data source.
    $graph = $this->row('graph_templates_graph', 202);
    expect([$graph['graph_template_id'], $graph['local_graph_template_graph_id'], $graph['title'], $graph['height'], $graph['width'], $graph['base_value']])->toBe(['6', '60', 'Swap', '90', '400', '1024']);
    expect($this->row('graph_local', 102)['graph_template_id'])->toBe('6');
    expect($this->db->query('SELECT local_graph_template_item_id, text_format, task_item_id FROM graph_templates_item WHERE local_graph_id = 102')->fetchAll(\PDO::FETCH_NUM))->toBe([['61', 'Swapped', '402']]);

    // Graph types 71 and 72 of data query 7 share template 6. The type is an input of the data source.
    $this->db->exec("INSERT INTO snmp_query (id, hash, name) VALUES (7, 'b7', 'Interfaces');
        INSERT INTO snmp_query_graph (id, hash, snmp_query_id, name, graph_template_id) VALUES (71, 'c1', 7, 'In/Out Bits', 6), (72, 'c2', 7, 'In/Out Errors', 6);
        INSERT INTO snmp_query_graph_rrd (snmp_query_graph_id, data_template_id, data_template_rrd_id, snmp_field_name) VALUES (71, 8, 80, 'ifInOctets'), (72, 8, 80, 'ifInOctets');
        INSERT INTO data_input (id, hash, name, type_id) VALUES (90, 'd90', 'Query input', 3);
        INSERT INTO data_input_fields (id, hash, data_input_id, name, data_name, input_output, type_code, sequence) VALUES (901, 'e1', 90, 'Type', 'index_type', 'in', 'index_type', 1), (902, 'e2', 90, 'Value', 'index_value', 'in', 'index_value', 2), (903, 'e3', 90, 'Output', 'output_type', 'in', 'output_type', 3);
        UPDATE data_template_data SET data_input_id = 90 WHERE local_data_id = 302;
        INSERT INTO data_input_data (data_input_field_id, data_template_data_id, value) SELECT 901, id, 'ifDescr' FROM data_template_data WHERE local_data_id = 302;
        INSERT INTO data_input_data (data_input_field_id, data_template_data_id, value) SELECT 902, id, 'eth0' FROM data_template_data WHERE local_data_id = 302;
        INSERT INTO data_input_data (data_input_field_id, data_template_data_id, value) SELECT 903, id, '71' FROM data_template_data WHERE local_data_id = 302;
        INSERT INTO host_snmp_cache (host_id, snmp_query_id, field_name, field_value, snmp_index, oid) VALUES (0, 7, 'ifDescr', 'eth0', '4', '');
        UPDATE graph_local SET snmp_query_id = 7, snmp_query_graph_id = 71, snmp_index = '3' WHERE id = 102");
    $editor = $this->editor(102);
    expect([$editor['template_spec'], $editor['templates']])->toBe(['6_71', ['6_71' => 'In/Out Bits', '6_72' => 'In/Out Errors']]);
    expect($this->save(102, ['template_spec' => '6_72', 'host_id' => 0])[0])->toBe('ok');
    expect($this->editor(102)['template_spec'])->toBe('6_72');
    expect(array_values(array_intersect_key($this->row('graph_local', 102), ['snmp_query_id' => 1, 'snmp_query_graph_id' => 1, 'snmp_index' => 1])))->toBe(['7', '72', '4']);
});

test('a new graph comes from a template or is described in a second step', function (): void {
    $this->templated();
    // Template 6 belongs to a data query, whose graphs are made on the New Graphs page.
    $this->db->exec("INSERT INTO snmp_query_graph (id, hash, snmp_query_id, name, graph_template_id) VALUES (71, 'c1', 7, 'In/Out Bits', 6);
        INSERT INTO data_template_data (id, local_data_id, data_template_id, name, active, rrd_step) VALUES (800, 0, 8, '|host_description| - Memory', 'on', 300)");
    $first = $this->editor(0, ['host_id' => 12]);
    expect([$first['templates'], $first['host_id'], $first['host_label'], $first['untemplated'], $first['graph_values']])->toBe([['0' => 'None', '5' => 'Memory template'], 12, 'Allowed device (allowed.invalid)', false, []]);
    $second = $this->editor(0, ['host_id' => 0, 'untemplated' => true]);
    expect([$second['untemplated'], $second['host_label'], $second['graph_values']['height'], $second['graph_values']['width'], $second['graph_values']['base_value'], $second['graph_values']['slope_mode'], $second['graph_values']['title']])->toBe([true, 'None', '120', '500', '1000', 'on', '']);
    expect(array_keys(array_filter($second['editable_graph_fields'])))->toBe(array_keys($second['graph_values']));
    expect($this->refusal('find', ['host_id' => 13]))->toBe(['denied', []]);

    $before = $this->state();
    expect($this->save(0, ['template_spec' => '0', 'host_id' => 12]))->toBe(['ok', ['id' => 0, 'changed' => false, 'untemplated_step' => true, 'host_id' => 12]]);
    expect($this->save(0, ['template_spec' => '5', 'host_id' => 13]))->toBe(['denied', []]);
    $own = ['template_spec' => '0', 'host_id' => 12, 'untemplated' => true, 'graph_fields' => ['title' => 'Own |host_description|', 'height' => '200', 'auto_scale' => 'on']];
    expect([($refused = $this->save(0, ['graph_fields' => []] + $own))[0], $refused[1]['field']])->toBe(['rejected', 'g_title']);
    // A Graph that is stored without an id of its own is no Graph.
    $this->db->exec('ALTER TABLE graph_local MODIFY id mediumint(8) unsigned NOT NULL DEFAULT 0');
    expect($this->save(0, $own)[0])->toBe('failed');
    $this->db->exec('ALTER TABLE graph_local MODIFY id mediumint(8) unsigned NOT NULL AUTO_INCREMENT');
    expect($this->state())->toBe($before);

    [$status, $result] = $this->save(0, $own);
    expect($status)->toBe('ok');
    $graph = $this->db->query("SELECT * FROM graph_templates_graph WHERE local_graph_id = {$result['id']}")->fetch(\PDO::FETCH_ASSOC);
    // An unticked box is not posted, so only the ticked one is stored.
    expect([$graph['title'], $graph['title_cache'], $graph['height'], $graph['width'], $graph['auto_scale'], $graph['slope_mode'], $graph['graph_template_id']])->toBe(['Own |host_description|', 'Own Allowed device', '200', '500', 'on', '', '0']);
    expect([$this->row('graph_local', $result['id'])['host_id'], $this->row('graph_local', $result['id'])['graph_template_id']])->toBe(['12', '0']);

    [$status, $result] = $this->save(0, ['template_spec' => '5', 'host_id' => 12]);
    expect([$status, $result['changed'] ?? null, $result['host_id'] ?? null])->toBe(['ok', true, 12], json_encode($result, JSON_THROW_ON_ERROR));
    expect([$this->row('graph_local', $result['id'])['host_id'], $this->row('graph_local', $result['id'])['graph_template_id']])->toBe(['12', '5']);
    // Its items draw the data source that was made with it.
    $source = $this->db->query('SELECT dtr.id, dtd.name_cache, dl.host_id FROM data_template_rrd AS dtr INNER JOIN data_local AS dl ON dl.id = dtr.local_data_id INNER JOIN data_template_data AS dtd ON dtd.local_data_id = dl.id WHERE dl.id > 302')->fetchAll(\PDO::FETCH_NUM);
    expect($source)->toHaveCount(1);
    expect([$source[0][1], $source[0][2]])->toBe(['Allowed device - Memory', '12']);
    expect($this->db->query("SELECT local_graph_template_item_id, task_item_id FROM graph_templates_item WHERE local_graph_id = {$result['id']} ORDER BY sequence")->fetchAll(\PDO::FETCH_NUM))->toBe([['51', $source[0][0]], ['52', $source[0][0]]]);
});

test('an item is added changed moved and removed', function (): void {
    $item = fn(string $action, array $payload, int $graph = 101): array => $this->worker($action, $payload + ['revision' => $this->revision($graph)], $graph)[1];
    $items = fn(): array => $this->db->query('SELECT id, sequence, graph_type_id, consolidation_function_id, text_format, hard_return, task_item_id, color_id, alpha, line_width FROM graph_templates_item WHERE local_graph_id = 101 ORDER BY sequence')->fetchAll(\PDO::FETCH_NUM);
    $order = fn(): array => $this->db->query('SELECT text_format FROM graph_templates_item WHERE local_graph_id = 101 ORDER BY sequence')->fetchAll(\PDO::FETCH_COLUMN);

    $line = $item('save_item', ['item_id' => 0, 'item' => ['task_item_id' => 401, 'graph_type_id' => 5, 'color_id' => 9, 'alpha' => '7F', 'text_format' => 'Used', 'shift' => 'on', 'value' => '-3600']]);
    expect($line['status'])->toBe('ok', json_encode($line, JSON_THROW_ON_ERROR));
    $id = $line['result']['item_ids'][0];
    expect(array_map(static fn(array $row): array => array_map(strval(...), $row), $items()))->toBe([['501', '1', '4', '0', '', '', '401', '0', 'FF', '0.00'], [(string) $id, '2', '5', '1', 'Used', '', '401', '9', '7F', '1.00']]);
    expect(array_values(array_intersect_key($this->row('graph_templates_item', $id), ['shift' => 1, 'value' => 1])))->toBe(['on', '-3600']);

    // A legend is four lines, of which the last ends the line of the legend.
    $legend = $item('save_item', ['item_id' => 0, 'item' => ['task_item_id' => 401, 'graph_type_id' => 15, 'gprint_id' => 2]])['result']['item_ids'];
    expect(array_map(static fn(array $row): array => array_slice($row, 1, 5), array_slice($items(), 2)))->toBe([['3', '9', '4', 'Cur:', ''], ['4', '9', '1', 'Avg:', ''], ['5', '9', '2', 'Min:', ''], ['6', '9', '3', 'Max:', 'on']]);

    expect($item('save_item', ['item_id' => $id, 'item' => ['task_item_id' => 0, 'graph_type_id' => 4, 'text_format' => 'Changed', 'hard_return' => 'on']])['result'])->toBe(['item_ids' => [$id]]);
    $changed = $this->row('graph_templates_item', $id);
    expect([$changed['sequence'], $changed['graph_type_id'], $changed['text_format'], $changed['hard_return'], $changed['task_item_id'], $changed['shift'], $changed['color_id']])->toBe(['2', '4', 'Changed', 'on', '0', '', '0']);

    // A line moves with its legend, a legend line alone.
    $this->db->exec("UPDATE graph_templates_item SET text_format = 'First' WHERE id = 501");
    expect($item('move_item', ['item_id' => $id, 'direction' => 'up'])['result'])->toBe(['moved' => $id]);
    expect($order())->toBe(['Changed', 'Cur:', 'Avg:', 'Min:', 'Max:', 'First']);
    expect($item('move_item', ['item_id' => $id, 'direction' => 'down'])['status'])->toBe('ok');
    expect($order())->toBe(['First', 'Changed', 'Cur:', 'Avg:', 'Min:', 'Max:']);
    expect($item('move_item', ['item_id' => $legend[0], 'direction' => 'down'])['status'])->toBe('ok');
    expect($item('move_item', ['item_id' => $legend[3], 'direction' => 'up'])['status'])->toBe('ok');
    expect($order())->toBe(['First', 'Changed', 'Avg:', 'Cur:', 'Max:', 'Min:']);

    expect($item('remove_item', ['item_id' => $legend[2]])['result'])->toBe(['removed' => $legend[2]]);
    expect($order())->toBe(['First', 'Changed', 'Avg:', 'Cur:', 'Max:']);

    $this->graph(102, 302, 402, 592);
    $this->db->exec("INSERT INTO data_local (id, host_id) VALUES (313, 13); INSERT INTO data_template_rrd (id, hash, local_data_id, data_source_name) VALUES (413, '', 313, 'value')");
    $before = $this->state();
    foreach (['save_item' => ['item' => []], 'move_item' => ['direction' => 'up'], 'remove_item' => [], 'find_item' => []] as $action => $payload) {
        expect([($answer = $item($action, ['item_id' => 592] + $payload))['status'], $answer['result']['message']])->toBe(['not_found', 'Graph item not found.'], $action);
    }
    expect([($answer = $item('move_item', ['item_id' => $id, 'direction' => 'left']))['status'], $answer['result']['message']])->toBe(['rejected', 'Invalid move direction.']);
    foreach (['of a denied device' => 413, 'that is gone' => 999] as $case => $source) {
        expect($item('save_item', ['item_id' => $id, 'item' => ['task_item_id' => $source]])['status'])->toBe('denied', 'a data source ' . $case);
    }
    foreach (['alpha' => 'red', 'dashes' => 'a', 'dash_offset' => '-', 'color_id' => 'red', 'line_width' => 'x'] as $field => $value) {
        expect([($answer = $item('save_item', ['item_id' => $id, 'item' => [$field => $value]]))['status'], $answer['result']['field']])->toBe(['rejected', $field]);
    }
    // Shifted data needs a number of seconds.
    expect([($answer = $item('save_item', ['item_id' => $id, 'item' => ['shift' => 'on', 'value' => 'soon']]))['status'], $answer['result']['field']])->toBe(['rejected', 'value']);
    $this->db->exec('ALTER TABLE graph_templates_item MODIFY id int(12) unsigned NOT NULL DEFAULT 0');
    expect($item('save_item', ['item_id' => 0, 'item' => ['text_format' => 'Without an id']])['status'])->toBe('rejected');
    expect($this->state())->toBe($before);
});

test('an item offers the permitted data sources of the chosen device and template', function (): void {
    $this->templated();
    $this->graph(103, 303, 403, 503);
    $this->graph(104, 304, 404, 504);
    $this->db->exec("UPDATE data_template_data SET name_cache = CONCAT('Source ', local_data_id) WHERE local_data_id > 0; UPDATE data_template_data SET data_template_id = 8 WHERE local_data_id = 302;
        UPDATE data_local SET host_id = 0 WHERE id = 303; UPDATE data_local SET host_id = 13 WHERE id = 304");
    $page = fn(array $payload, int $graph = 101): array => (function (array $run): array {
        expect([$run[0], $run[1]['status']])->toBe([0, 'ok'], json_encode($run[1], JSON_THROW_ON_ERROR));

        return $run[1]['result'];
    })($this->worker('find_item', $payload, $graph));

    // The device of the graph is preselected; the current data source is offered whatever the filter says.
    $new = $page([]);
    expect([$new['host_filter'], $new['data_template_filter'], $new['task_items'], $new['values']])->toBe([12, -1, ['0' => 'None', '401' => 'Source 301 (value)', '402' => 'Source 302 (value)'], []]);
    expect($new['devices'])->toBe(['-1' => 'Any', '0' => 'None', '12' => 'Allowed device (allowed.invalid)']);
    expect($new['data_templates'])->toBe(['-1' => 'Any', '0' => 'None', '8' => 'Memory source']);
    expect([$new['graph_types'][4], $new['graph_types'][15], $new['consolidation_functions'][1], $new['cdefs'][0]])->toBe(['LINE1', 'LEGEND_CAMM', 'AVERAGE', 'None']);
    expect([$new['colors'][0], $new['vdefs'][0]])->toBe(['None', 'None']);
    self::assertContains('Normal', $new['gprints']);
    $edited = $page(['item_id' => 501, 'host_filter' => 0]);
    expect([$edited['task_items'], $edited['values']['task_item_id'], $edited['values']['graph_type_id']])->toBe([['0' => 'None', '403' => 'Source 303 (value)', '401' => 'Source 301 (value)'], '401', '4']);
    expect($edited['revision'])->toBe($this->revision(101));
    // A filter on a denied device shows every permitted one instead.
    expect([($any = $page(['host_filter' => 13]))['host_filter'], array_map(strval(...), array_keys($any['task_items']))])->toBe([-1, ['0', '401', '402', '403']]);

    $offered = fn(array $filter): array => array_column($this->worker('item_data_sources', $filter)[1]['result']['options'], 'id');
    expect([
        $offered([]), $offered(['host_filter' => 0]), $offered(['data_template_filter' => 8]), $offered(['data_template_filter' => 0]),
        $offered(['data_template_filter' => 8, 'current_task_item_id' => 401]),
    ])->toBe([[0, 401, 402, 403], [0, 403], [0, 402], [0, 401, 403], [0, 402, 401]]);
    // The current data source is not named when its device is denied.
    expect($offered(['data_template_filter' => 8, 'current_task_item_id' => 404]))->toBe([0, 402]);
    expect($this->refusal('item_data_sources', ['host_filter' => 13]))->toBe(['denied', []]);

    // The list itself names no data source of a denied device either, should a caller not have checked it.
    $this->db->exec("INSERT INTO plugin_hooks (name, hook, file, `function`, status) VALUES ('graphprobe', 'config_arrays', 'setup.php', 'graphprobe_choices', 1)");
    $page([]);
    expect($this->state()['probe_hooks'])->toBe([['code' => 'device 12', 'graphs' => '0,401,402'], ['code' => 'device 13', 'graphs' => '0']]);
});

test('a save moves the graph and its sources together or not at all', function (string $case, int $destination, ?int $forged, bool $allowed): void {
    $revision = $this->arrange($case);
    $before = $this->state();
    $settings = ['template_spec' => '0', 'host_id' => $destination, 'untemplated' => false, 'graph_fields' => ['title' => 'After'], 'input_values' => []];
    if ($forged !== null) {
        $settings['host_id_prev'] = $forged;
    }
    [$status, $answer] = $this->worker('save', ['settings' => $settings, 'revision' => $revision], 101);

    if (!$allowed) {
        expect([$status, $answer['status'], $answer['result']])->toBe([1, 'denied', []], json_encode($answer, JSON_THROW_ON_ERROR));
        expect($this->state())->toBe($before);

        return;
    }
    expect([$status, $answer['status']])->toBe([0, 'ok'], json_encode($answer, JSON_THROW_ON_ERROR));
    expect([$answer['result']['id'], $answer['result']['changed'], $answer['result']['host_id']])->toBe([101, true, $destination]);
    $this->assertOwners(101, $destination, $destination, 'After');
})->with('saves');

test('a foreign source refuses a device change before its values are read', function (): void {
    // The review is repeated when the device is stored. The first one answers ahead of the
    // values, as the old page did, so nothing is said about them to a user who may not move the Graph.
    $revision = $this->arrange('foreign linked source');
    $before = $this->state();
    $save = static fn(int $device): array => ['settings' => ['template_spec' => '0', 'host_id' => $device, 'graph_fields' => ['title' => ' ']], 'revision' => $revision];
    expect($this->refusal('save', $save(0), 101))->toBe(['denied', []]);
    [$status, $result] = $this->refusal('save', $save(12), 101);
    expect([$status, $result['field']])->toBe(['rejected', 'g_title'], 'the device it has');
    expect($this->state())->toBe($before);
});

test('a bulk device change keeps ownership or refuses', function (string $case, ?int $destination, bool $allowed): void {
    $revision = $this->arrange($case);
    $before = $this->state();
    [$status, $answer] = $this->changeDevice([101 => $revision], $destination);

    if (!$allowed) {
        expect([$status, $answer['status'], $answer['result']])->toBe([1, 'denied', []], json_encode($answer, JSON_THROW_ON_ERROR));
        expect($this->state())->toBe($before);

        return;
    }
    expect([$status, $answer['status'], $answer['result']])->toBe([0, 'ok', ['applied' => 1]], json_encode($answer, JSON_THROW_ON_ERROR));
    $this->assertOwners(101, $destination, $destination, 'Before');
    // Action code 5 is Change Device, as the old page told plugins.
    expect($this->state()['probe_hooks'])->toBe([['code' => '5', 'graphs' => '101']]);
})->with('bulk changes');

test('a batch with one refused graph changes nothing', function (): void {
    $this->graph(102, 302, 402, 502);
    $this->db->exec('UPDATE data_local SET host_id = 13 WHERE id = 302; UPDATE poller_item SET host_id = 13 WHERE local_data_id = 302');
    $revisions = [101 => $this->revision(101), 102 => $this->revision(102)];
    $before = $this->state();
    [$status, $answer] = $this->changeDevice($revisions, 0);

    expect([$status, $answer['status']])->toBe([1, 'denied'], json_encode($answer, JSON_THROW_ON_ERROR));
    expect($this->state())->toBe($before);
});

test('a batch that is refused after its first move is undone', function (): void {
    $this->graph(102, 302, 402, 502);
    $revisions = [101 => $this->revision(101), 102 => $this->revision(102)];
    $before = $this->state();
    // Moving the first Graph takes the data source of the second one to the denied device.
    $this->db->exec('CREATE TRIGGER move_source AFTER UPDATE ON graph_local FOR EACH ROW UPDATE data_local SET host_id = 13 WHERE id = 302');
    [$status, $answer] = $this->changeDevice($revisions, 0);

    expect([$status, $answer['status'], $answer['result']])->toBe([1, 'denied', []], json_encode($answer, JSON_THROW_ON_ERROR));
    expect($this->state())->toBe($before);
});

test('an allowed batch moves every graph', function (): void {
    // The control for the refusal above: the same two Graphs, neither foreign.
    $this->graph(102, 302, 402, 502);
    [$status, $answer] = $this->changeDevice([101 => $this->revision(101), 102 => $this->revision(102)], 0);

    expect([$status, $answer['status'], $answer['result']])->toBe([0, 'ok', ['applied' => 2]], json_encode($answer, JSON_THROW_ON_ERROR));
    $this->assertOwners(101, 0, 0, 'Before');
    $this->assertOwners(102, 0, 0, 'Before');
    expect($this->state()['probe_hooks'])->toBe([['code' => '5', 'graphs' => '101,102']]);
});

test('a failing plugin does not report a saved change as failed', function (): void {
    $revision = $this->revision(101);
    // The probe plugin's own statement now fails, after the change is committed.
    $this->db->exec('DROP TABLE probe_hooks');
    [$status, $answer] = $this->changeDevice([101 => $revision], 0);

    expect([$status, $answer['status'], $answer['result']])->toBe([0, 'ok', ['applied' => 1]], json_encode($answer, JSON_THROW_ON_ERROR));
    $this->assertOwners(101, 0, 0, 'Before');
    expect((string) file_get_contents(self::$candidate . '/log/cacti.log'))->toContain('The plugin listener failed after a Graph action was saved');
});

test('a selection is refused unless every graph in it can be changed', function (): void {
    $this->catalog();
    foreach (['delete', 'reapply-names'] as $operation) {
        $select = static fn(array $graphs): array => ['operation' => $operation, 'ids' => $graphs];
        expect($this->refusal('select', $select([]))[0])->toBe('rejected', $operation);
        expect($this->refusal('select', $select(range(1, 101)))[0])->toBe('rejected', $operation);
        expect($this->refusal('select', $select([101, 105])))->toBe(['denied', []], $operation);
    }
    // A Graph named twice is no selection, and a missing one is only told apart where no owner is asked for.
    expect($this->refusal('select', ['operation' => 'delete', 'ids' => [101, 101]])[0])->toBe('not_found');
    expect($this->refusal('select', ['operation' => 'reapply-names', 'ids' => [101, 999]]))->toBe(['not_found', ['message' => 'One or more selected Graphs no longer exist.']]);
    expect($this->refusal('apply', ['operation' => 'reapply-names', 'revisions' => []])[0])->toBe('rejected');
    expect([($unknown = $this->apply('explode', [101]))[0], $unknown[1]['message']])->toBe(['rejected', 'Unsupported Graph action.']);
    // When the permissions cannot be read nothing is shown.
    $this->db->exec('ALTER TABLE user_auth DROP COLUMN reset_perms');
    expect($this->refusal('select', ['operation' => 'reapply-names', 'ids' => [101]]))->toBe(['denied', []]);
});

test('graphs are deleted with or without their data sources', function (): void {
    $this->templated();
    $this->graph(103, 303, 403, 503);
    $this->graph(107, 307, 407, 507);
    // Graph 101 also draws the data source of 107, which therefore stays in use.
    $this->db->exec("INSERT INTO graph_templates_item (id, hash, local_graph_id, task_item_id, graph_type_id, sequence) VALUES (521, '', 101, 407, 4, 2);
        UPDATE data_template_data SET name_cache = CONCAT('Source ', local_data_id) WHERE local_data_id > 0;
        INSERT INTO user_auth_perms (user_id, type, item_id) VALUES (9, 1, 103), (9, 1, 107)");
    // Without the realm of the data sources the Graphs alone can be deleted, and no data source is named.
    expect([($page = $this->confirmation('delete', [101]))['delete_modes'], $page['referenced_data_sources']])->toBe([[], []]);
    $this->db->exec('INSERT INTO user_auth_realm (user_id, realm_id) VALUES (9, 3)');
    $page = $this->confirmation('delete', [101, 102]);
    expect([$page['delete_modes'], $page['default_delete_mode'], $page['referenced_data_sources']])->toBe([[1 => 'Leave referenced Data Sources untouched.', 2 => 'Delete Data Sources referenced only by these Graphs.'], 2, ['Source 301', 'Source 302', 'Source 307']]);
    $this->db->exec("REPLACE INTO settings (name, value) VALUES ('ds_preselected_delete', '')");
    expect($this->confirmation('delete', [101])['default_delete_mode'])->toBe(1);

    expect([($invalid = $this->apply('delete', [101], ['delete_type' => 3]))[0], $invalid[1]['field']])->toBe(['rejected', 'delete_type']);
    expect($this->apply('delete', [103], ['delete_type' => 1]))->toBe(['ok', ['applied' => 1]]);
    expect(array_column($this->state()['graph_local'], 'id'))->toBe(['101', '102', '107']);
    self::assertContains('303', array_column($this->state()['data_local'], 'id'));
    expect($this->apply('delete', [101, 102], ['delete_type' => 2]))->toBe(['ok', ['applied' => 2]]);
    $state = $this->state();
    expect([array_column($state['graph_local'], 'id'), array_column($state['data_local'], 'id')])->toBe([['107'], ['303', '307']]);
    expect(array_column(array_filter($state['graph_templates_item'], static fn(array $row): bool => $row['local_graph_id'] !== '0'), 'id'))->toBe(['507']);
    expect($this->told())->toBe(['1:101,102', '1:103']);

    // A Graph without a data source leaves nothing to choose.
    $this->db->exec('UPDATE graph_templates_item SET task_item_id = 0 WHERE id = 507');
    expect([($page = $this->confirmation('delete', [107]))['delete_modes'], $page['referenced_data_sources']])->toBe([[], []]);
});

/** The caches are MEMORY tables, which a server may refuse to change together with the removal itself. */
test('a statistics cache that cannot be cleared does not fail a saved removal', function (): void {
    $this->templated();
    $this->db->exec("INSERT INTO user_auth_realm (user_id, realm_id) VALUES (9, 3);
        INSERT INTO data_source_stats_hourly_cache (local_data_id, rrd_name, time, value) VALUES (301, 'traffic', NOW(), 1), (302, 'traffic', NOW(), 1);
        INSERT INTO data_source_stats_hourly_last (local_data_id, rrd_name, value, calculated) VALUES (301, 'traffic', 1, 1), (302, 'traffic', 1, 1)");
    $this->db->exec("CREATE TRIGGER probe_cache BEFORE DELETE ON data_source_stats_hourly_cache FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'private cache detail'");
    $cached = fn(string $table): array => array_map(intval(...), $this->db->query("SELECT local_data_id FROM data_source_stats_hourly_$table ORDER BY 1")->fetchAll(\PDO::FETCH_COLUMN));

    expect($this->apply('delete', [101], ['delete_type' => 2]))->toBe(['ok', ['applied' => 1]]);

    self::assertNotContains('301', array_column($this->state()['data_local'], 'id'));
    expect($this->told())->toBe(['1:101']);
    // The other cache is still cleared.
    expect([$cached('cache'), $cached('last')])->toBe([[301, 302], [302]]);
    expect((string) file_get_contents(self::$candidate . '/log/cacti.log'))->toContain('Data sources were removed, but their rows in data_source_stats_hourly_cache could not be cleared');
});

test('a removal that fails on a collector is undone here and logged', function (): void {
    $this->templated();
    // poller.dbdefault holds 20 characters. This collector has one of the tables that a removal clears, so the next one fails.
    $collector = 'gc_' . bin2hex(random_bytes(6));
    $this->db->exec("CREATE DATABASE `$collector`");
    try {
        $this->db->exec("CREATE TABLE `$collector`.data_input_data LIKE data_input_data;
            INSERT INTO user_auth_realm (user_id, realm_id) VALUES (9, 3); UPDATE host SET poller_id = 2 WHERE id = 12");
        $source = (int) $this->db->query('SELECT id FROM data_template_data WHERE local_data_id = 301')->fetchColumn();
        $this->db->exec("INSERT INTO `$collector`.data_input_data (data_input_field_id, data_template_data_id, value) VALUES (1, $source, 'kept')");
        preg_match('/host=([^;]+)/', self::$dsn, $host);
        preg_match('/port=([0-9]+)/', self::$dsn, $port);
        // 127.1 is this server under a name that is not taken for the primary itself.
        $this->db->prepare("INSERT INTO poller (id, name, hostname, dbhost, dbuser, dbpass, dbdefault, dbport, dbretries) VALUES (2, 'Remote', 'collector.invalid', ?, ?, ?, ?, ?, 1)")
            ->execute([in_array($host[1], ['127.0.0.1', 'localhost'], true) ? '127.1' : $host[1], getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root', getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: '', $collector, $port[1] ?? '3306']);
        $before = $this->state();

        expect($this->apply('delete', [101], ['delete_type' => 2])[0])->toBe('failed');

        expect($this->state())->toBe($before);
        expect((int) $this->db->query("SELECT COUNT(*) FROM `$collector`.data_input_data")->fetchColumn())->toBe(0);
        expect((string) file_get_contents(self::$candidate . '/log/cacti.log'))->toContain('Collector changes may be partial; reconcile collectors before retrying.');
    } finally {
        $this->db->exec("DROP DATABASE IF EXISTS `$collector`");
    }
});

test('a data source of another owner or too many graphs are not deleted', function (): void {
    $this->catalog();
    // Data source 301 is also drawn by a Graph of the denied device.
    $this->db->exec("INSERT INTO user_auth_realm (user_id, realm_id) VALUES (9, 3);
        INSERT INTO graph_templates_item (id, hash, local_graph_id, task_item_id, graph_type_id, sequence) VALUES (521, '', 105, 401, 4, 2)");
    $page = $this->confirmation('delete', [101]);
    expect([$page['delete_modes'], $page['referenced_data_sources']])->toBe([[], []]);
    $before = $this->state();
    expect($this->apply('delete', [101], ['delete_type' => 2]))->toBe(['denied', []]);
    expect($this->state())->toBe($before);

    // More Graphs than one removal can review draw the data source of Graph 102, and one aggregate has as many members.
    $many = range(200001, 210001);
    $this->db->exec("INSERT INTO graph_templates_item (hash, local_graph_id, task_item_id, graph_type_id, sequence) VALUES ('', " . implode(", 402, 4, 1), ('', ", $many) . ', 402, 4, 1)');
    $limit = ['rejected', ['message' => 'Select up to %count% rows at a time.', 'field' => null, 'parameters' => ['%count%' => 100]]];
    expect($this->apply('delete', [102], ['delete_type' => 2]))->toBe($limit);
    $this->db->exec('INSERT INTO aggregate_graphs_items (aggregate_graph_id, local_graph_id, sequence) VALUES (1, 102, 1), (1, ' . implode(', 1), (1, ', $many) . ', 1)');
    expect($this->refusal('select', ['operation' => 'delete', 'ids' => [102]]))->toBe($limit);
    expect(array_column($this->state()['graph_local'], 'id'))->toBe(['101', '102', '103', '104', '105', '106']);
});

test('a bulk template change applies the template or is refused', function (): void {
    $this->templated();
    expect($this->confirmation('change-template', [102])['templates'])->toBe(['5' => 'Memory template', '6' => 'Swap template']);
    $before = $this->state();
    // Template 7 has no graph of its own, as one whose import failed.
    $this->db->exec("INSERT INTO graph_templates (id, hash, name) VALUES (7, 'a7', 'Broken template')");
    foreach (['', '0', '6_', '99', '7'] as $spec) {
        expect([($refused = $this->apply('change-template', [102], ['template_spec' => $spec]))[0], $refused[1]['field']])->toBe(['rejected', 'template_spec'], $spec);
    }
    expect([($refused = $this->save(102, ['template_spec' => '7', 'host_id' => 12]))[0], $refused[1]['field']])->toBe(['rejected', 'template_spec']);
    expect($this->state())->toBe($before);

    expect($this->apply('change-template', [102], ['template_spec' => '6']))->toBe(['ok', ['applied' => 1]]);
    expect(array_column($this->state()['graph_local'], 'graph_template_id'))->toBe(['0', '6']);
    expect($this->db->query('SELECT text_format, task_item_id FROM graph_templates_item WHERE local_graph_id = 102')->fetchAll(\PDO::FETCH_NUM))->toBe([['Swapped', '402']]);
    expect($this->told())->toBe(['2:102']);
});

test('names are reapplied from the suggested values', function (): void {
    $this->catalog();
    $this->db->exec("INSERT INTO snmp_query_graph_sv (hash, snmp_query_graph_id, sequence, field_name, text) VALUES ('e1', 71, 1, 'title', '|host_description| - Suggested');
        UPDATE graph_templates_graph SET graph_template_id = 6 WHERE local_graph_id = 103");
    expect($this->apply('reapply-names', [101, 103]))->toBe(['ok', ['applied' => 2]]);
    expect($this->db->query('SELECT local_graph_id, title_cache FROM graph_templates_graph WHERE local_graph_id IN (101, 103) ORDER BY 1')->fetchAll(\PDO::FETCH_KEY_PAIR))->toBe(['101' => 'Before', '103' => 'Allowed device - Suggested']);
    expect($this->told())->toBe(['6:101,103']);
});

test('duplication and conversion need the advanced creation method', function (): void {
    $this->templated();
    $before = $this->state();
    expect([($refused = $this->apply('duplicate', [101], ['title_format' => 'Copy']))[0], $refused[1]['message']])->toBe(['rejected', 'Manual Graph duplication and template conversion are disabled.']);
    $this->db->exec("REPLACE INTO settings (name, value) VALUES ('grds_creation_method', '1')");
    expect([($refused = $this->apply('convert-to-template', [101], ['title_format' => ' ']))[0], $refused[1]['field']])->toBe(['rejected', 'title_format']);
    // A copy that is stored without an id of its own is no copy.
    $this->db->exec('ALTER TABLE graph_local MODIFY id mediumint(8) unsigned NOT NULL DEFAULT 0');
    expect($this->apply('duplicate', [101], ['title_format' => 'Copy'])[0])->toBe('failed');
    $this->db->exec('ALTER TABLE graph_local MODIFY id mediumint(8) unsigned NOT NULL AUTO_INCREMENT');
    expect($this->state())->toBe($before);

    expect($this->apply('duplicate', [102], ['title_format' => '<graph_title> (1)']))->toBe(['ok', ['applied' => 1]]);
    $copy = (int) $this->db->query('SELECT MAX(id) FROM graph_local')->fetchColumn();
    expect($this->db->query("SELECT title, title_cache, graph_template_id FROM graph_templates_graph WHERE local_graph_id = $copy")->fetchAll(\PDO::FETCH_NUM))->toBe([['Before (1)', 'Before (1)', '5']]);
    expect($this->db->query("SELECT local_graph_template_item_id, task_item_id, text_format FROM graph_templates_item WHERE local_graph_id = $copy ORDER BY sequence")->fetchAll(\PDO::FETCH_NUM))->toBe([['51', '402', 'Used'], ['52', '402', 'Current:']]);

    expect($this->apply('convert-to-template', [101], ['title_format' => '<graph_title> Template']))->toBe(['ok', ['applied' => 1]]);
    $template = (int) $this->db->query("SELECT id FROM graph_templates WHERE name = 'Before Template'")->fetchColumn();
    expect($this->db->query('SELECT graph_template_id, local_graph_id, task_item_id FROM graph_templates_item WHERE id = 501')->fetchAll(\PDO::FETCH_NUM))->toBe([[(string) $template, '0', '0']]);
    self::assertNotContains('101', array_column($this->state()['graph_local'], 'id'));
    expect($this->told())->toBe(['3:102', '4:101']);
});

test('graphs are added to a report of the user alone', function (): void {
    $this->graph(102, 302, 402, 502);
    expect([($none = $this->refusal('select', ['operation' => 'place-on-report', 'ids' => [101]]))[0], $none[1]['message']])->toBe(['rejected', 'Create a Report before adding Graphs to a Report.']);
    $this->db->exec("INSERT INTO reports (id, user_id, name, from_name, from_email, email, bcc) VALUES (31, 9, 'Weekly', '', '', '', ''), (32, 1, 'Of another user', '', '', '', '');
        INSERT INTO settings_user (user_id, name, value) VALUES (9, 'default_timespan', '5')");
    $page = $this->confirmation('place-on-report', [101]);
    // The timespan of the user's own graph pages is the preselected one.
    expect([$page['reports'], $page['default_timespan'], $page['timespans'][5], $page['timespans'][7], $page['alignments']])->toBe([[31 => 'Weekly'], 5, 'Last 6 Hours', 'Last Day', [1 => 'left', 2 => 'center', 3 => 'right']]);
    foreach ([32, 99] as $report) {
        expect($this->apply('place-on-report', [101], ['report_id' => $report, 'timespan' => 7, 'align' => 2]))->toBe(['denied', []]);
    }
    expect($this->apply('place-on-report', [101, 102], ['report_id' => 31, 'timespan' => 3, 'align' => 1]))->toBe(['ok', ['applied' => 2]]);
    expect($this->db->query('SELECT report_id, local_graph_id, host_id, timespan, align, sequence FROM reports_items ORDER BY id')->fetchAll(\PDO::FETCH_NUM))->toBe([['31', '101', '12', '3', '1', '1'], ['31', '102', '12', '3', '1', '2']]);
    expect($this->told())->toBe(['11:101,102']);

    // The report changes hands once the first Graph is on it, so neither Graph is added.
    $this->db->exec('DELETE FROM reports_items; CREATE TRIGGER hand_over AFTER INSERT ON reports_items FOR EACH ROW UPDATE reports SET user_id = 1 WHERE id = NEW.report_id');
    [$status, $result] = $this->apply('place-on-report', [101, 102], ['report_id' => 31, 'timespan' => 3, 'align' => 1]);
    expect([$status, $result['message'] ?? null])->toBe(['rejected', 'Unable to add Graphs to the selected Report.']);
    expect([$this->db->query('SELECT id FROM reports_items')->fetchAll(), $this->row('reports', 31)['user_id'], $this->told()])->toBe([[], '9', ['11:101,102']]);
});

test('graphs are placed on a branch of a permitted tree', function (): void {
    $this->db->exec('DELETE FROM graph_tree');
    expect([($none = $this->refusal('select', ['operation' => 'place-on-tree', 'ids' => [101]]))[0], $none[1]['message']])->toBe(['rejected', 'No accessible Graph Trees exist.']);
    $this->catalog();
    $this->db->exec("INSERT INTO graph_tree_items (id, parent, graph_tree_id, local_graph_id, title, host_id, position) VALUES (91, 0, 81, 0, 'Site', 0, 1), (92, 91, 81, 0, 'Rack', 0, 1), (93, 0, 81, 0, '', 12, 2), (94, 0, 82, 0, 'Elsewhere', 0, 1), (95, 91, 81, 0, '', 0, 2)");
    $page = $this->confirmation('place-on-tree', [101]);
    expect([$page['trees'], $page['branches']])->toBe([[81 => 'Allowed tree'], [0 => '[Root]', 91 => 'Site', 92 => 'Site / Rack']], 'neither a device nor an item without a title is a branch');
    expect($this->refusal('select', ['operation' => 'place-on-tree', 'ids' => [101], 'tree_id' => 82]))->toBe(['denied', []]);

    $place = fn(int $tree, int $branch, array $graphs = [101]): array => $this->apply('place-on-tree', $graphs, ['tree_id' => $tree, 'tree_item_id' => $branch]);
    expect([$place(0, 0), $place(82, 0)])->toBe([['denied', []], ['denied', []]]);
    expect([($refused = $place(81, 94))[0], $refused[1]['field']])->toBe(['rejected', 'tree_item_id']);
    expect([($device = $place(81, 93))[0], $device[1]['field']])->toBe(['rejected', 'tree_item_id'], 'a device is no branch');
    expect($place(81, 0))->toBe(['ok', ['applied' => 1]]);
    expect($place(81, 92, [101, 102]))->toBe(['ok', ['applied' => 2]]);
    // Placed once more a Graph stays there once.
    expect($place(81, 92))->toBe(['ok', ['applied' => 1]]);
    expect($this->db->query('SELECT local_graph_id, parent FROM graph_tree_items WHERE local_graph_id > 0 ORDER BY local_graph_id, parent')->fetchAll(\PDO::FETCH_NUM))->toBe([['101', '0'], ['101', '92'], ['102', '92']]);
    expect($this->told())->toBe(['tr_81:101', 'tr_81:101', 'tr_81:101,102']);
});

test('automation places the graphs that match a rule', function (): void {
    $this->catalog();
    $this->db->exec("DELETE FROM automation_tree_rules; DELETE FROM automation_tree_rule_items; DELETE FROM automation_match_rule_items;
        INSERT INTO automation_tree_rules (id, name, tree_id, tree_item_id, leaf_type, host_grouping_type, enabled) VALUES (41, 'Memory graphs', 81, 0, 2, 0, 'on');
        INSERT INTO automation_match_rule_items (rule_id, rule_type, sequence, operation, field, operator, pattern) VALUES (41, 3, 1, 0, 'gtg.title', 1, 'Memory')");
    expect($this->apply('apply-automation', [101, 102]))->toBe(['ok', ['applied' => 2]]);
    expect($this->db->query('SELECT graph_tree_id, local_graph_id FROM graph_tree_items WHERE local_graph_id > 0')->fetchAll(\PDO::FETCH_NUM))->toBe([['81', '102']]);
    expect($this->told())->toBe(['8:101,102']);
    // The rule names a tree that is gone, so its Graph is placed nowhere.
    $this->db->exec('DELETE FROM graph_tree_items WHERE local_graph_id > 0; UPDATE automation_tree_rules SET tree_id = 89');
    expect($this->apply('apply-automation', [102])[0])->toBe('failed');
});

test('an aggregate is created from graphs of one template', function (): void {
    $this->templated();
    $this->graph(103, 303, 403, 503);
    $this->db->exec("UPDATE graph_local SET graph_template_id = 6 WHERE id = 103; INSERT INTO user_auth_perms (user_id, type, item_id) VALUES (9, 1, 103);
        UPDATE graph_templates_graph SET title = '|host_description| - Memory' WHERE local_graph_id = 102");
    foreach (['Graphs without a template' => [101], 'Graphs of two templates' => [102, 103]] as $case => $graphs) {
        expect([($refused = $this->refusal('select', ['operation' => 'create-aggregate', 'ids' => $graphs]))[0], $refused[1]['message']])->toBe(['rejected', 'Selected Graphs do not share compatible Data Sources for aggregation.'], $case);
        expect($this->apply('create-aggregate', $graphs, ['title_format' => 'Sum'])[0])->toBe('rejected', $case);
    }
    $this->db->exec("INSERT INTO graph_templates_item (id, hash, local_graph_id, graph_template_id, local_graph_template_item_id, task_item_id, graph_type_id, consolidation_function_id, gprint_id, text_format, value, sequence) VALUES (53, '', 0, 5, 0, 0, 3, 1, 2, 'Noon', '12:00', 3), (513, '', 102, 5, 53, 0, 3, 1, 2, 'Noon', '12:00', 3)");
    $page = $this->confirmation('create-aggregate', [102]);
    expect($page['default_title_format'])->toBe('Aggregate - Memory');
    expect($page['aggregate']['choices'])->toBe([
        'graph_type' => [0 => 'Keep Graph Types', 50 => 'Keep Type and STACK', 8 => 'Convert to AREA/STACK Graph', 4 => 'Convert to LINE1 Graph', 5 => 'Convert to LINE2 Graph', 6 => 'Convert to LINE3 Graph',
            51 => 'Convert to LINE1/STACK Graph', 52 => 'Convert to LINE2/STACK Graph', 53 => 'Convert to LINE3/STACK Graph'],
        'total' => [1 => 'No Totals', 2 => 'Print All Legend Items', 3 => 'Print Totaling Legend Items Only'],
        'total_type' => [1 => 'Total Similar Data Sources', 2 => 'Total All Data Sources'],
        'order_type' => [1 => 'No Reordering', 2 => 'Data Source, Graph', 3 => 'Graph, Data Source', 4 => 'Base Graph Order'],
    ]);
    expect($page['aggregate']['defaults'])->toBe(['graph_type' => 8, 'total' => 1, 'total_type' => 1, 'order_type' => 1]);

    expect([($refused = $this->apply('create-aggregate', [102], ['title_format' => '']))[0], $refused[1]['field']])->toBe(['rejected', 'title_format']);
    [$status, $result] = $this->apply('create-aggregate', [102], ['title_format' => 'Sum', 'gprint_prefix' => 'P', 'gprint_format' => true, 'aggregate_graph_type' => 8, 'aggregate_total' => 2, 'aggregate_total_type' => 1, 'aggregate_total_prefix' => 'All', 'aggregate_order_type' => 3]);
    expect([$status, $result['applied']])->toBe(['ok', 1], json_encode($result, JSON_THROW_ON_ERROR));
    $aggregate = $this->db->query('SELECT * FROM aggregate_graphs WHERE local_graph_id = ' . $result['aggregate_graph_id'])->fetch(\PDO::FETCH_ASSOC);
    expect([$aggregate['title_format'], $aggregate['graph_template_id'], $aggregate['gprint_prefix'], $aggregate['graph_type'], $aggregate['total'], $aggregate['total_type'], $aggregate['total_prefix'], $aggregate['order_type'], $aggregate['user_id']])->toBe(['Sum', '5', 'P', '8', '2', '1', 'All', '3', '9']);
    // Every item of the template counts towards the total, except the vertical rule, which an aggregate always skips.
    expect($this->db->query('SELECT graph_templates_item_id, item_total, item_skip FROM aggregate_graphs_graph_item ORDER BY sequence')->fetchAll(\PDO::FETCH_NUM))->toBe([['51', 'on', ''], ['52', 'on', ''], ['53', '', 'on']]);
    // The lines of the member, an empty line, and the same lines once more as the total.
    expect($this->db->query("SELECT task_item_id, text_format FROM graph_templates_item WHERE local_graph_id = {$result['aggregate_graph_id']} ORDER BY sequence")->fetchAll(\PDO::FETCH_NUM))->toBe([['402', 'P'], ['402', 'Current:'], ['0', ''], ['80', ''], ['80', 'Current:']]);
    expect($this->told())->toBe([]);
});

test('an aggregate is created from an aggregate template', function (): void {
    $this->templated();
    expect([($none = $this->refusal('select', ['operation' => 'create-aggregate-from-template', 'ids' => [102]]))[0], $none[1]['message']])->toBe(['rejected', 'No Aggregate Templates exist for the selected Graph Template.']);
    $this->db->exec("INSERT INTO aggregate_graph_templates (id, name, graph_template_id, gprint_prefix, graph_type, total, total_type, total_prefix, order_type, user_id) VALUES (21, 'Memory total', 5, 'T', 4, 1, 1, '', 1, 1), (22, 'Swap total', 6, '', 4, 1, 1, '', 1, 1);
        INSERT INTO aggregate_graph_templates_item (aggregate_template_id, graph_templates_item_id, sequence, color_template) VALUES (21, 51, 1, 0), (21, 52, 2, 0);
        INSERT INTO aggregate_graph_templates_graph (aggregate_template_id) VALUES (21)");
    expect([($page = $this->confirmation('create-aggregate-from-template', [102]))['aggregate_templates'], $page['aggregate']])->toBe([[21 => 'Memory total'], []]);
    expect([($refused = $this->apply('create-aggregate-from-template', [102], ['title_format' => 'Sum']))[0], $refused[1]['field']])->toBe(['rejected', 'aggregate_template_id']);
    expect($this->apply('create-aggregate-from-template', [102], ['title_format' => 'Sum', 'aggregate_template_id' => 99])[0])->toBe('failed');
    [$status, $result] = $this->apply('create-aggregate-from-template', [102], ['title_format' => 'Sum', 'aggregate_template_id' => 21]);
    expect($status)->toBe('ok', json_encode($result, JSON_THROW_ON_ERROR));
    expect($this->db->query('SELECT aggregate_template_id, template_propogation, gprint_prefix FROM aggregate_graphs WHERE local_graph_id = ' . $result['aggregate_graph_id'])->fetchAll(\PDO::FETCH_NUM))->toBe([['21', 'on', 'T']]);
});
