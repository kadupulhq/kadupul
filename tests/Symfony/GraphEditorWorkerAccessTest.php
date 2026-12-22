<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

require_once __DIR__ . '/SqliteWorkerCandidate.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Runs the unchanged bin/legacy-graph-editor.php for what a user may reach and
 * store through the Graph editor: which trees and branches take Graphs, which
 * Graphs may be opened or changed, which template input columns are written, and
 * what an aggregate Graph that could not be created leaves behind.
 */
final class GraphEditorWorkerAccessTest extends TestCase
{
    use SqliteWorkerCandidate;

    private const string STAND_INS = <<<'PHP'

        $graph_item_types = [4 => 'LINE1'];
        $consolidation_functions = [1 => 'AVERAGE'];
        function is_graph_allowed(mixed $id): bool { return fixture_is_allowed('graph', $id); }
        function get_allowed_management_graph_ids_sql(): string { return "SELECT id FROM graph_local WHERE id NOT IN (SELECT id FROM refused WHERE kind = 'graph')"; }
        function get_allowed_management_device_ids_sql(): string { return "SELECT id FROM host WHERE id NOT IN (SELECT id FROM refused WHERE kind = 'device')"; }
        function auth_perm_cache_check_reset(mixed $id): void {}
        function get_graph_title(int $id): string { return "Graph $id"; }
        function update_graph_title_cache(int $id): void {}
        function input_validate_input_number(mixed $value): void {}
        function form_input_validate(mixed $value, mixed ...$rules): mixed { return $value; }
        function is_error_message(): bool { return false; }
        function raise_message(mixed ...$message): void {}
        function api_tree_sort_branch(mixed ...$branch): void {}
        function aggregate_get_data_sources(array &$graphs, array &$sources, string &$template): bool { $template = '4'; return true; }
        // The Graph that was being built is in the transaction when creation is refused.
        function api_aggregate_create_from_request(array $graphs, int &$created): bool
        {
            $created = sql_save(['id' => 0, 'host_id' => 0, 'graph_template_id' => 0], 'graph_local');

            return read_config_option('fixture_aggregate') === 'created';
        }
        // The listeners run after the commit, so what they record stays.
        function snmpagent_graphs_action_bottom(array $action): void { db_execute_prepared("INSERT INTO listeners VALUES ('snmp', ?, ?)", [$action[0], implode(',', $action[1])]); }
        function api_plugin_hook_function(string $hook, array $action): array { db_execute_prepared('INSERT INTO listeners VALUES (?, ?, ?)', [$hook, $action[0], implode(',', $action[1])]); return $action; }
        PHP;

    // User 9 may use the console and Graphs, tree 1 but not tree 2, and neither Graph 13 nor the device of Graph 14.
    private const string SCHEMA = <<<'SQL'
        CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT);
        INSERT INTO settings VALUES ('auth_method', '1'), ('grds_creation_method', '1');
        CREATE TABLE user_auth (id INTEGER, username TEXT, enabled TEXT, locked TEXT, must_change_password TEXT, password_change TEXT, policy_trees INTEGER, reset_perms INTEGER);
        INSERT INTO user_auth VALUES (9, 'operator', 'on', '', '', '', 2, 0);
        CREATE TABLE user_auth_realm (user_id INTEGER, realm_id INTEGER);
        INSERT INTO user_auth_realm VALUES (9, 8), (9, 5);
        CREATE TABLE user_auth_perms (user_id INTEGER, item_id INTEGER, type INTEGER);
        INSERT INTO user_auth_perms VALUES (9, 1, 2);
        CREATE TABLE user_auth_group (id INTEGER, enabled TEXT, policy_trees INTEGER);
        CREATE TABLE user_auth_group_members (group_id INTEGER, user_id INTEGER);
        CREATE TABLE refused (kind TEXT, id INTEGER);
        INSERT INTO refused VALUES ('graph', 13), ('device', 8);
        CREATE TABLE host (id INTEGER PRIMARY KEY, description TEXT, hostname TEXT);
        INSERT INTO host VALUES (7, 'Allowed device', 'allowed.invalid'), (8, 'Refused device', 'refused.invalid');
        CREATE TABLE graph_tree (id INTEGER PRIMARY KEY, name TEXT, locked INTEGER DEFAULT 0, modified_by INTEGER DEFAULT 0);
        INSERT INTO graph_tree (id, name) VALUES (1, 'Allowed'), (2, 'Refused');
        CREATE TABLE graph_tree_items (id INTEGER PRIMARY KEY, graph_tree_id INTEGER, parent INTEGER, position INTEGER, title TEXT, local_graph_id INTEGER DEFAULT 0,
            host_id INTEGER DEFAULT 0, site_id INTEGER DEFAULT 0, host_grouping_type INTEGER DEFAULT 1, sort_children_type INTEGER DEFAULT 1);
        INSERT INTO graph_tree_items (id, graph_tree_id, parent, position, title) VALUES (10, 1, 0, 1, 'Allowed branch'), (20, 2, 0, 1, 'Refused branch');
        CREATE TABLE graph_local (id INTEGER PRIMARY KEY, graph_template_id INTEGER, host_id INTEGER, snmp_query_id INTEGER DEFAULT 0, snmp_query_graph_id INTEGER DEFAULT 0, snmp_index TEXT DEFAULT '');
        INSERT INTO graph_local (id, graph_template_id, host_id) VALUES (11, 4, 7), (12, 4, 7), (13, 4, 7), (14, 4, 8);
        CREATE TABLE graph_templates (id INTEGER PRIMARY KEY, name TEXT);
        INSERT INTO graph_templates VALUES (4, 'Traffic'), (5, 'Errors');
        CREATE TABLE graph_template_input (id INTEGER PRIMARY KEY, graph_template_id INTEGER, column_name TEXT);
        INSERT INTO graph_template_input VALUES (3, 4, 'text_format'), (6, 4, 'color_id');
        CREATE TABLE graph_template_input_defs (graph_template_input_id INTEGER, graph_template_item_id INTEGER);
        INSERT INTO graph_template_input_defs VALUES (3, 40), (6, 40);
        CREATE TABLE graph_templates_item (id INTEGER PRIMARY KEY, local_graph_id INTEGER, local_graph_template_item_id INTEGER, graph_template_id INTEGER, sequence INTEGER, text_format TEXT, color_id INTEGER, task_item_id INTEGER DEFAULT 0,
            graph_type_id INTEGER DEFAULT 4, consolidation_function_id INTEGER DEFAULT 1, value TEXT DEFAULT '', hard_return TEXT DEFAULT '');
        CREATE TABLE colors (id INTEGER PRIMARY KEY, hex TEXT);
        INSERT INTO graph_templates_item (id, local_graph_id, local_graph_template_item_id, graph_template_id, sequence, text_format, color_id)
        VALUES (111, 11, 40, 4, 1, 'Before', 1), (112, 12, 40, 4, 1, 'Before', 1), (113, 13, 40, 4, 1, 'Before', 1), (114, 14, 40, 4, 1, 'Before', 1);
        CREATE TABLE listeners (listener TEXT, code TEXT, graphs TEXT);
        SQL;

    private const array COLUMNS = [
        'title', 'vertical_label', 'image_format_id', 'height', 'width', 'slope_mode', 'auto_scale', 'auto_scale_opts', 'auto_scale_log', 'scale_log_units',
        'auto_scale_rigid', 'auto_padding', 'base_value', 'unit_value', 'unit_exponent_value', 'upper_limit', 'lower_limit', 'alt_y_grid', 'right_axis',
        'right_axis_label', 'right_axis_format', 'right_axis_formatter', 'left_axis_formatter', 'no_gridfit', 'unit_length', 'tab_width', 'dynamic_labels',
        'force_rules_legend', 'legend_position', 'legend_direction',
    ];

    public static function setUpBeforeClass(): void
    {
        self::prepareSqliteCandidate(
            'legacy-graph-editor.php',
            [
                'api_tree' => ['api_tree_node_access', 'api_tree_is_header_branch', 'api_tree_item_save', 'api_tree_item_save_locked'],
                'graphs' => ['graph_edit_graph_is_allowed', 'get_current_graph_template'],
                'graph_template_input' => ['graph_template_input_column', 'graph_template_input_value_is_allowed', 'graph_template_input_storage_value'],
            ] + array_fill_keys(['api_aggregate', 'api_automation', 'api_data_source', 'api_device', 'api_graph', 'graph_data_removal', 'data_query',
                'graph_item_editor', 'html_tree', 'poller', 'reports', 'rrd', 'template', 'utility'], []),
            ['lib/auth.php' => ['auth_resource_id', 'auth_check_perms', 'is_tree_allowed', 'get_allowed_management_selection']],
            self::STAND_INS,
        );
    }

    protected function setUp(): void
    {
        $this->createSqliteDatabase(self::SCHEMA . "\nCREATE TABLE graph_templates_graph (id INTEGER PRIMARY KEY, local_graph_template_graph_id INTEGER, local_graph_id INTEGER, graph_template_id INTEGER, "
            . implode(' TEXT, ', self::COLUMNS) . " TEXT);
            INSERT INTO graph_templates_graph (id, local_graph_template_graph_id, local_graph_id, graph_template_id, title, height, width, base_value)
            SELECT id + 200, 0, id, 4, 'Before', '120', '500', '1000' FROM graph_local;");
    }

    public function testGraphsArePlacedUnderABranchOfATreeTheUserMayUse(): void
    {
        [$status, $answer] = $this->place(1, 10);

        self::assertSame([0, 'ok', ['applied' => 2]], [$status, $answer['status'], $answer['result']]);
        self::assertSame(
            [['graph_tree_id' => '1', 'parent' => '10', 'local_graph_id' => '11'], ['graph_tree_id' => '1', 'parent' => '10', 'local_graph_id' => '12']],
            $this->rows('SELECT graph_tree_id, parent, local_graph_id FROM graph_tree_items WHERE local_graph_id > 0 ORDER BY id'),
        );
        self::assertSame(
            [['listener' => 'snmp', 'code' => 'tr_1', 'graphs' => '11,12'], ['listener' => 'graphs_action_bottom', 'code' => 'tr_1', 'graphs' => '11,12']],
            $this->rows('SELECT * FROM listeners'),
        );
    }

    /** @return iterable<string, array{int, int, string, array<string, mixed>}> tree, branch, status, result */
    public static function refusedPlacements(): iterable
    {
        $foreign = ['message' => 'The selected destination branch does not belong to the chosen Tree.', 'field' => 'tree_item_id', 'parameters' => []];
        yield 'a tree the user may not use' => [2, 20, 'denied', []];
        yield 'the root of that tree' => [2, 0, 'denied', []];
        yield 'no tree' => [0, 0, 'denied', []];
        yield 'a branch of another tree' => [1, 20, 'rejected', $foreign];
        yield 'a branch that does not exist' => [1, 99, 'rejected', $foreign];
    }

    /** @param array<string, mixed> $result */
    #[DataProvider('refusedPlacements')]
    public function testARefusedPlacementPlacesNothing(int $tree, int $branch, string $refusal, array $result): void
    {
        $before = $this->state();
        [$status, $answer] = $this->place($tree, $branch);

        self::assertSame([1, $refusal, $result], [$status, $answer['status'], $answer['result']]);
        self::assertSame($before, $this->state());
    }

    public function testOnlyTreesTheUserMayUseAreOffered(): void
    {
        [, $answer] = $this->worker('select', ['operation' => 'place-on-tree', 'ids' => [11], 'tree_id' => 0]);
        self::assertSame('ok', $answer['status']);
        self::assertSame([1 => 'Allowed'], $answer['result']['trees']);
        self::assertSame(['[Root]', 'Allowed branch'], array_values($answer['result']['branches']));

        [, $answer] = $this->worker('select', ['operation' => 'place-on-tree', 'ids' => [11], 'tree_id' => 2]);
        self::assertSame(['denied', []], [$answer['status'], $answer['result']]);
    }

    /** @return iterable<string, array{string, int, array<string, mixed>, string}> action, Graph, payload, status */
    public static function unreachableGraphs(): iterable
    {
        $settings = ['template_spec' => '4', 'host_id' => 7, 'graph_fields' => ['title' => 'After']];
        foreach ([13 => 'denied', 14 => 'denied', 99 => 'not_found'] as $graph => $status) {
            $name = [13 => 'a refused Graph', 14 => 'a Graph of a refused device', 99 => 'a missing Graph'][$graph];
            yield "open $name" => ['find', $graph, [], $status];
            yield "save $name" => ['save', $graph, ['settings' => $settings], $status];
            yield "open an item of $name" => ['find_item', $graph, ['item_id' => $graph + 100], $status];
            yield "save an item of $name" => ['save_item', $graph, ['item_id' => $graph + 100, 'item' => ['text_format' => 'After']], $status];
            yield "review an action on $name" => ['select', 0, ['operation' => 'place-on-tree', 'ids' => [11, $graph]], $status];
            yield "act on $name" => ['apply', 0, ['operation' => 'place-on-tree', 'options' => ['tree_id' => 1], 'revisions' => [11 => null, $graph => '']], $status];
        }
        foreach ([13 => 'a refused Graph', 14 => 'a Graph of a refused device'] as $graph => $name) {
            yield "move an item of $name" => ['move_item', $graph, ['item_id' => $graph + 100, 'direction' => 'up'], 'denied'];
            yield "remove an item of $name" => ['remove_item', $graph, ['item_id' => $graph + 100], 'denied'];
        }
    }

    /** @param array<string, mixed> $payload */
    #[DataProvider('unreachableGraphs')]
    public function testAGraphOutsideTheUsersScopeIsNeitherShownNorChanged(string $action, int $graph, array $payload, string $refusal): void
    {
        // A correct revision, so the scope is what refuses the request.
        if (isset($payload['revisions'])) {
            $payload['revisions'] = [11 => $this->revision(11)] + array_fill_keys(array_keys($payload['revisions']), $this->revision(14));
        } elseif ($graph > 0) {
            $payload['revision'] = $graph === 99 ? '' : $this->revision($graph);
        }
        $before = $this->state();
        [$status, $answer] = $this->worker($action, $payload, $graph);

        self::assertSame([1, $refusal], [$status, $answer['status']]);
        self::assertSame($refusal === 'denied' ? [] : ['message'], array_keys($answer['result']));
        self::assertSame($before, $this->state());
    }

    /** @return iterable<string, array{int, string, int}> Graph, chosen template, device */
    public static function savesOfATemplate(): iterable
    {
        yield 'the same template' => [11, '4', 7];
        yield 'a change to the template' => [11, '5', 7];
        yield 'a new Graph' => [0, '4', 7];
    }

    #[DataProvider('savesOfATemplate')]
    public function testATemplateWithAnUnknownInputColumnStoresNothing(int $graph, string $template, int $device): void
    {
        foreach (['text_format, unapproved()', 'local_graph_id', 'TEXT_FORMAT', ''] as $column) {
            $this->db->exec('DELETE FROM graph_template_input WHERE id = 8');
            $this->db->prepare('INSERT INTO graph_template_input VALUES (8, ?, ?)')->execute([$template, $column]);
            $before = $this->state();
            [$status, $answer] = $this->save($graph, $template, $device, []);

            self::assertSame([1, 'rejected', 'Graph Template contains an unsupported input definition.'], [$status, $answer['status'], $answer['result']['message'] ?? null], $column);
            self::assertSame($before, $this->state());
        }
    }

    public function testAnInputValueIsStoredAsTypedOnTheItemsOfTheGraph(): void
    {
        [$status, $answer] = $this->save(11, '4', 7, [3 => "safe' quoted", 6 => '5']);

        self::assertSame([0, 'ok', true], [$status, $answer['status'], $answer['result']['changed'] ?? null], json_encode($answer, JSON_THROW_ON_ERROR));
        self::assertSame(
            [['id' => '111', 'text_format' => "safe' quoted", 'color_id' => '5'], ['id' => '112', 'text_format' => 'Before', 'color_id' => '1']],
            $this->rows('SELECT id, text_format, color_id FROM graph_templates_item WHERE id < 113 ORDER BY id'),
        );
    }

    public function testAnInputValueItsColumnRefusesStoresNothing(): void
    {
        $before = $this->state();
        [$status, $answer] = $this->save(11, '4', 7, [3 => 'After', 6 => '5 OR 1=1']);

        self::assertSame([1, 'rejected'], [$status, $answer['status']]);
        self::assertSame(['message' => 'A Graph Item Input contains an invalid value.', 'field' => 'inp_6', 'parameters' => []], $answer['result']);
        self::assertSame($before, $this->state());
    }

    /** @return iterable<string, array{int}> */
    public static function refusedDevices(): iterable
    {
        yield 'refused' => [8];
        yield 'missing' => [99];
        yield 'negative' => [-1];
    }

    #[DataProvider('refusedDevices')]
    public function testAGraphIsNotSavedForADeviceTheUserMayNotUse(int $device): void
    {
        foreach ([0, 11] as $graph) {
            $before = $this->state();
            [$status, $answer] = $this->save($graph, '4', $device, []);

            self::assertSame([1, 'denied', []], [$status, $answer['status'], $answer['result']]);
            self::assertSame($before, $this->state());
        }
    }

    public function testAnAggregateGraphThatCouldNotBeCreatedLeavesNothingBehind(): void
    {
        $before = $this->state();
        [$status, $answer] = $this->aggregate();

        self::assertSame([1, 'failed', ['error' => 'RuntimeException']], [$status, $answer['status'], $answer['result']]);
        self::assertSame($before, $this->state());

        // The control: the same request, with creation confirmed.
        $this->db->exec("INSERT INTO settings VALUES ('fixture_aggregate', 'created')");
        [$status, $answer] = $this->aggregate();

        self::assertSame([0, 'ok', ['applied' => 2, 'aggregate_graph_id' => 15]], [$status, $answer['status'], $answer['result']]);
        self::assertSame([['id' => '15']], $this->rows('SELECT id FROM graph_local WHERE id > 14'));
    }

    /** @return array{int, array<string, mixed>} */
    private function aggregate(): array
    {
        return $this->worker('apply', ['operation' => 'create-aggregate', 'revisions' => [11 => $this->revision(11), 12 => $this->revision(12)], 'options' => ['title_format' => 'Aggregate']]);
    }

    /** @return array{int, array<string, mixed>} */
    private function place(int $tree, int $branch): array
    {
        return $this->worker('apply', ['operation' => 'place-on-tree', 'revisions' => [11 => $this->revision(11), 12 => $this->revision(12)], 'options' => ['tree_id' => $tree, 'tree_item_id' => $branch]]);
    }

    /**
     * @param array<int, string> $inputs
     * @return array{int, array<string, mixed>}
     */
    private function save(int $graph, string $template, int $device, array $inputs): array
    {
        $settings = ['template_spec' => $template, 'host_id' => $device, 'graph_fields' => ['title' => 'After'], 'input_values' => $inputs];

        return $this->worker('save', ['settings' => $settings, 'revision' => $graph === 0 ? '' : $this->revision($graph)], $graph);
    }

    /** What the editor was given for the Graph, computed as the worker does. */
    private function revision(int $graph): string
    {
        return \Kadupul\Graphing\Domain\GraphEdit::revision([
            'local' => array_map(strval(...), $this->rows("SELECT id, graph_template_id, host_id, snmp_query_id, snmp_query_graph_id, snmp_index FROM graph_local WHERE id = $graph")[0]),
            'graph' => array_map(strval(...), $this->rows("SELECT * FROM graph_templates_graph WHERE local_graph_id = $graph")[0]),
            'items' => array_map(static fn(array $row): array => array_map(strval(...), $row), $this->rows("SELECT * FROM graph_templates_item WHERE local_graph_id = $graph ORDER BY sequence, id")),
        ]);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{int, array<string, mixed>}
     */
    private function worker(string $action, array $payload, int $id = 0): array
    {
        return $this->runWorker('bin/legacy-graph-editor.php', 'KADUPUL_GRAPH_EDITOR_RESULT', 9, $action, $payload, $id);
    }

    /** @return array<string, list<array<string, ?string>>> */
    private function state(): array
    {
        $state = [];
        foreach (['graph_local', 'graph_templates_graph', 'graph_templates_item', 'graph_tree_items', 'listeners'] as $table) {
            $state[$table] = $this->rows("SELECT * FROM $table ORDER BY 1");
        }

        return $state;
    }
}
