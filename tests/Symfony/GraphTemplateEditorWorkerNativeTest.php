<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

require_once __DIR__ . '/NativeWorkerCandidate.php';
require_once __DIR__ . '/UnremovableWorkerBuffer.php';

use Kadupul\Graphing\Domain\GraphParameterField;
use Kadupul\Graphing\Domain\GraphTemplateEdit;
use Kadupul\Graphing\Domain\GraphTemplateEditorState;
use Kadupul\Graphing\Domain\GraphTemplateItemEdit;
use Kadupul\Graphing\Domain\GraphTemplateSelection;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Runs the unchanged bin/legacy-graph-template-editor.php, with the real include/global.php
 * bootstrap and lib/ code, against a schema loaded from cacti.sql. Every behavior that
 * the old graph_templates.php (characterized before it became a forwarder) wrote, and
 * that the worker keeps is asserted here again, on the same seed, through the worker.
 */
abstract class GraphTemplateEditorWorkerNativeFixture extends TestCase
{
    use NativeWorkerCandidate;

    use UnremovableWorkerBuffer;

    protected const array TABLES = [
        'graph_templates' => 'id', 'graph_templates_graph' => 'id', 'graph_templates_item' => 'id', 'graph_local' => 'id', 'graph_template_input' => 'id',
        'graph_template_input_defs' => 'graph_template_input_id, graph_template_item_id', 'snmp_query_graph' => 'id',
        'snmp_query_graph_rrd' => 'snmp_query_graph_id, data_template_id, data_template_rrd_id', 'snmp_query_graph_rrd_sv' => 'id', 'snmp_query_graph_sv' => 'id',
        'host_template_graph' => 'host_template_id, graph_template_id',
    ];

    /** @var array<string, list<array<string, string>>> */
    protected array $seeded = [];

    public static function setUpBeforeClass(): void
    {
        self::prepareCandidate('graph-template', 'bin/legacy-graph-template-editor.php');
    }

    protected function setUp(): void
    {
        $this->createSchema('kadupul_graph_template_');
        // User 9 holds the console and Graph Templates realms; 10 the console and another page's realm; 11 the Graph Templates realm alone.
        // Graph template 1 ("Traffic", two items, a graph item input, a data query graph and a device template link) is used by graphs 10 and 11,
        // graph template 2 ("Errors") by graph 12, and graph template 3 by none. Each graph starts with values of its own for the fields a template can push out.
        $this->db->exec("INSERT INTO user_auth (id, username, password, realm, full_name, enabled) VALUES (9, 'operator', '', 0, 'Operator', 'on');
            INSERT INTO user_auth_realm (user_id, realm_id) VALUES (9, 8), (9, 10);
            INSERT INTO user_auth (id, username, password, realm, full_name, enabled) VALUES (10, 'queries', '', 0, 'Queries', 'on');
            INSERT INTO user_auth_realm (user_id, realm_id) VALUES (10, 8), (10, 13);
            INSERT INTO user_auth (id, username, password, realm, full_name, enabled) VALUES (11, 'page_only', '', 0, 'Page only', 'on');
            INSERT INTO user_auth_realm (user_id, realm_id) VALUES (11, 10);
            INSERT INTO graph_templates (id, hash, name, multiple, test_source) VALUES (1, '11111111111111111111111111111111', 'Traffic', '', ''), (2, '22222222222222222222222222222222', 'Errors', 'on', ''), (3, '77777777777777777777777777777777', 'Spare', '', 'on');
            INSERT INTO graph_templates_graph (id, local_graph_template_graph_id, local_graph_id, graph_template_id, t_title, title, title_cache, t_height, height, t_width, width, t_vertical_label, vertical_label, image_format_id, base_value) VALUES
                (1, 0, 0, 1, '', 'Traffic', '', '', 120, '', 500, 'on', 'bits', 1, 1000),
                (2, 0, 0, 2, '', 'Errors', '', '', 120, '', 500, '', '', 1, 1000),
                (3, 0, 0, 3, '', 'Spare', '', '', 120, '', 500, '', '', 1, 1000),
                (10, 1, 10, 1, '', 'Old', 'Old', '', 100, '', 400, '', 'own', 1, 1000),
                (11, 1, 11, 1, '', 'Own', 'Own', '', 100, '', 400, '', 'own', 1, 1000),
                (12, 2, 12, 2, '', 'Err', 'Err', '', 100, '', 400, '', '', 1, 1000);
            INSERT INTO graph_local (id, graph_template_id, host_id, snmp_query_id, snmp_index) VALUES (10, 1, 0, 0, ''), (11, 1, 0, 0, ''), (12, 2, 0, 0, '');
            INSERT INTO graph_templates_item (id, hash, local_graph_id, graph_template_id, local_graph_template_item_id, task_item_id, color_id, alpha, graph_type_id, consolidation_function_id, text_format, sequence) VALUES
                (5, '', 0, 1, 0, 0, 1, 'FF', 4, 1, 'In', 1), (9, '', 0, 1, 0, 0, 2, 'FF', 4, 1, 'Out', 2), (7, '', 0, 2, 0, 0, 1, 'FF', 4, 1, 'Errors', 1),
                (11, '', 10, 1, 5, 101, 1, 'FF', 4, 1, 'In', 1), (12, '', 10, 1, 9, 102, 2, 'FF', 4, 1, 'Out', 2),
                (21, '', 11, 1, 5, 201, 1, 'FF', 4, 1, 'In', 1), (22, '', 11, 1, 9, 202, 2, 'FF', 4, 1, 'Out', 2),
                (31, '', 12, 2, 7, 301, 1, 'FF', 4, 1, 'Errors', 1);
            INSERT INTO data_template (id, hash, name) VALUES (1, '88888888888888888888888888888888', 'Interface');
            INSERT INTO data_template_rrd (id, hash, local_data_id, local_data_template_rrd_id, data_source_name) VALUES (101, '', 5, 1, 'traffic_in'), (102, '', 5, 2, 'traffic_out'), (201, '', 6, 1, 'traffic_in'), (202, '', 6, 2, 'traffic_out'), (301, '', 7, 3, 'errors');
            INSERT INTO graph_template_input (id, hash, graph_template_id, name, description, column_name) VALUES (1, '33333333333333333333333333333333', 1, 'Color', '', 'color_id'), (2, '44444444444444444444444444444444', 2, 'Other', '', 'color_id');
            INSERT INTO graph_template_input_defs (graph_template_input_id, graph_template_item_id) VALUES (1, 5), (1, 9), (2, 7);
            INSERT INTO snmp_query_graph (id, hash, snmp_query_id, name, graph_template_id) VALUES (1, '55555555555555555555555555555555', 1, 'Interface', 1), (2, '66666666666666666666666666666666', 1, 'Errors', 2);
            INSERT INTO snmp_query_graph_rrd (snmp_query_graph_id, data_template_id, data_template_rrd_id, snmp_field_name) VALUES (1, 1, 101, 'in'), (2, 1, 301, 'err');
            INSERT INTO snmp_query_graph_rrd_sv (id, hash, snmp_query_graph_id, data_template_id, sequence, field_name, text) VALUES (1, '', 1, 1, 1, 'name', 'a'), (2, '', 2, 1, 1, 'name', 'b');
            INSERT INTO snmp_query_graph_sv (id, hash, snmp_query_graph_id, sequence, field_name, text) VALUES (1, '', 1, 1, 'title', 'a'), (2, '', 2, 1, 'title', 'b');
            INSERT INTO host_template_graph (host_template_id, graph_template_id) VALUES (1, 1), (1, 2);");
        $this->seeded = $this->state();
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function refusedForms(): iterable
    {
        yield 'empty name' => [['name' => ' '], 'name'];
        yield 'image format not a number' => [['parameters' => ['image_format_id' => 'png']], 'image_format_id'];
        yield 'empty title that is not templated' => [['parameters' => ['title' => '']], 'title'];
        yield 'height not a number' => [['parameters' => ['height' => 'tall']], 'height'];
        yield 'width negative' => [['parameters' => ['width' => '-5']], 'width'];
        yield 'upper limit not a number' => [['parameters' => ['upper_limit' => 'high']], 'upper_limit'];
        yield 'lower limit not a number' => [['parameters' => ['lower_limit' => 'low']], 'lower_limit'];
        yield 'base value not a number' => [['parameters' => ['base_value' => 'k']], 'base_value'];
        yield 'unit exponent not an integer' => [['parameters' => ['unit_exponent_value' => '1.5']], 'unit_exponent_value'];
        yield 'right axis not a pair' => [['parameters' => ['right_axis' => '5']], 'right_axis'];
        yield 'right axis format not a number' => [['parameters' => ['right_axis_format' => 'x']], 'right_axis_format'];
        yield 'unit length not a number' => [['parameters' => ['unit_length' => 'x']], 'unit_length'];
        yield 'tab width not a number' => [['parameters' => ['tab_width' => 'x']], 'tab_width'];
    }

    /**
     * Graph template 4 ("Items") holds an area with its legend line (40, 41), a line with its legend line (42, 43) and a
     * comment (44), in that order; graph 20 uses it with a copy of each item. Input 3 names item 40 alone, and input 4
     * names items 40 and 42. The same seed as the old page's characterization in the removed GraphTemplateWriterDatabaseTest.
     */
    protected function seedItems(): void
    {
        $this->db->exec("INSERT INTO graph_templates (id, hash, name, multiple, test_source) VALUES (4, '99999999999999999999999999999999', 'Items', '', '');
            INSERT INTO graph_templates_graph (id, local_graph_template_graph_id, local_graph_id, graph_template_id, title) VALUES (4, 0, 0, 4, 'Items'), (20, 4, 20, 4, 'Items');
            INSERT INTO graph_local (id, graph_template_id, host_id, snmp_query_id, snmp_index) VALUES (20, 4, 0, 0, '');
            INSERT INTO graph_templates_item (id, hash, local_graph_id, graph_template_id, local_graph_template_item_id, task_item_id, color_id, alpha, graph_type_id, consolidation_function_id, text_format, hard_return, sequence) VALUES
                (40, '', 0, 4, 0, 0, 1, 'FF', 7, 1, 'Area', '', 1), (41, '', 0, 4, 0, 0, 1, 'FF', 9, 1, 'Current', '', 2),
                (42, '', 0, 4, 0, 0, 2, 'FF', 4, 1, 'Line', '', 3), (43, '', 0, 4, 0, 0, 2, 'FF', 9, 1, 'Average', 'on', 4), (44, '', 0, 4, 0, 0, 0, 'FF', 1, 1, 'Note', '', 5),
                (140, '', 20, 4, 40, 0, 1, 'FF', 7, 1, 'Area', '', 1), (141, '', 20, 4, 41, 0, 1, 'FF', 9, 1, 'Current', '', 2),
                (142, '', 20, 4, 42, 0, 2, 'FF', 4, 1, 'Line', '', 3), (143, '', 20, 4, 43, 0, 2, 'FF', 9, 1, 'Average', 'on', 4), (144, '', 20, 4, 44, 0, 0, 'FF', 1, 1, 'Note', '', 5);
            INSERT INTO graph_template_input (id, hash, graph_template_id, name, description, column_name) VALUES (3, '12121212121212121212121212121212', 4, 'Area color', '', 'color_id'), (4, '34343434343434343434343434343434', 4, 'Colors', '', 'color_id');
            INSERT INTO graph_template_input_defs (graph_template_input_id, graph_template_item_id) VALUES (3, 40), (4, 40), (4, 42)");
        $this->seeded = $this->state();
    }

    /** The revision of a template's items, as the editor reads it. */
    protected function itemsRevision(int $template): string
    {
        $answer = $this->worker(9, 'find', [], '1', $template)[1];
        self::assertSame('ok', $answer['status'], json_encode($answer, JSON_THROW_ON_ERROR));
        self::assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $answer['result']['items_revision']);

        return $answer['result']['items_revision'];
    }

    /** @return array{int, array<string, mixed>} */
    protected function item(string $action, mixed $item, ?string $revision = null, int $template = 4, int $actor = 9): array
    {
        return $this->worker($actor, $action, ['item' => $item, 'revision' => $revision ?? $this->itemsRevision($template)], '1', $template);
    }

    /** @return array<string, string> the sequence of every item of template 4, by id */
    protected function sequences(): array
    {
        return array_column($this->db->query('SELECT id, sequence FROM graph_templates_item WHERE graph_template_id = 4 ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC), 'sequence', 'id');
    }

    /** @return iterable<string, array{string, string, array<int, string>}> the cases the removed GraphTemplateWriterDatabaseTest characterized in the old page */
    public static function itemMoves(): iterable
    {
        $swapped = ['40' => '3', '41' => '4', '42' => '1', '43' => '2', '44' => '5', '140' => '3', '141' => '4', '142' => '1', '143' => '2', '144' => '5'];
        $unchanged = ['40' => '1', '41' => '2', '42' => '3', '43' => '4', '44' => '5', '140' => '1', '141' => '2', '142' => '3', '143' => '4', '144' => '5'];
        yield 'a group down past the next group' => ['item_move_down', '40', $swapped];
        yield 'a group up past the previous group' => ['item_move_up', '42', $swapped];
        yield 'the first group up' => ['item_move_up', '40', $unchanged];
        yield 'the last group down' => ['item_move_down', '42', $unchanged];
        yield 'a legend line up' => ['item_move_up', '41', ['40' => '2', '41' => '1', '42' => '3', '43' => '4', '44' => '5', '140' => '2', '141' => '1', '142' => '3', '143' => '4', '144' => '5']];
        yield 'a comment up' => ['item_move_up', '44', ['40' => '1', '41' => '2', '42' => '3', '43' => '5', '44' => '4', '140' => '1', '141' => '2', '142' => '3', '143' => '5', '144' => '4']];
        yield 'the last item down' => ['item_move_down', '44', $unchanged];
        yield 'the first item up' => ['item_move_up', '40', $unchanged];
    }

    /** The template data sources an item can name: two of data template 1, "Interface", and one of data template 2, "Collisions". */
    protected function seedDataSources(): void
    {
        $this->db->exec("INSERT INTO data_template (id, hash, name) VALUES (2, '89898989898989898989898989898989', 'Collisions');
            INSERT INTO data_template_rrd (id, hash, local_data_id, local_data_template_rrd_id, data_template_id, data_source_name) VALUES
                (401, '', 0, 0, 1, 'traffic_in'), (402, '', 0, 0, 1, 'traffic_out'), (403, '', 0, 0, 2, 'collisions')");
        $this->seeded = $this->state();
    }

    /** @return array<string, mixed> what an open item form shows */
    protected function itemForm(int $item, ?int $filter = null, int $template = 1): array
    {
        [$status, $answer] = $this->worker(9, 'item_find', ['item' => $item] + ($filter === null ? [] : ['data_template_id' => $filter]), '1', $template);
        self::assertSame([0, 'ok'], [$status, $answer['status']], json_encode($answer, JSON_THROW_ON_ERROR));

        return $answer['result'];
    }

    /**
     * Saves an item with the values that the page sends, the given ones replaced.
     *
     * @param array<string, mixed> $values
     * @return array{int, array<string, mixed>}
     */
    protected function saveItem(int $item, array $values, ?string $revision = null, int $template = 1): array
    {
        $settings = GraphTemplateItemEdit::fromArray($values + ['graph_type_id' => 4, 'gprint_id' => 2])->toArray();

        return $this->worker(9, 'item_save', ['item' => $item, 'settings' => $settings, 'revision' => $revision ?? $this->itemsRevision($template)], '1', $template);
    }

    /** @return list<string> "input:item" for every input of template 1 that chooses a data source */
    protected function dataSourceInputs(): array
    {
        return $this->db->query("SELECT CONCAT(gti.name, ':', gtid.graph_template_item_id) FROM graph_template_input AS gti
            INNER JOIN graph_template_input_defs AS gtid ON gtid.graph_template_input_id = gti.id
            WHERE gti.graph_template_id = 1 AND gti.column_name = 'task_item_id' ORDER BY gti.id, gtid.graph_template_item_id")->fetchAll(\PDO::FETCH_COLUMN);
    }

    /** @return iterable<string, array{int, string}> the item saved as a legend and what goes wrong in the database */
    public static function brokenLegends(): iterable
    {
        // The first line is stored, the second is refused.
        $refused = "CREATE TRIGGER refuse_line BEFORE INSERT ON graph_templates_item FOR EACH ROW BEGIN IF NEW.consolidation_function_id = 1 AND NEW.text_format = 'Avg:' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'injected'; END IF; END";
        // A table that lost its AUTO_INCREMENT stores a new row as 0 without an error, and the next one over it.
        $items = 'ALTER TABLE graph_templates_item MODIFY id INT UNSIGNED NOT NULL';
        $inputs = 'ALTER TABLE graph_template_input MODIFY id MEDIUMINT UNSIGNED NOT NULL';
        yield 'a refused line of a new legend' => [0, $refused];
        yield 'a refused line of an existing item' => [9, $refused];
        yield 'a new legend without ids' => [0, $items];
        yield 'later lines without ids' => [9, $items];
        yield 'an input without an id' => [9, $inputs];
    }

    /** Detaches the graphs of templates, with the statements the old Delete ran, so that the templates are unused when the selection is built. */
    protected function detachGraphsOf(string $ids): void
    {
        foreach (['UPDATE graph_templates_graph SET local_graph_template_graph_id = 0, graph_template_id = 0', 'UPDATE graph_templates_item SET local_graph_template_item_id = 0, graph_template_id = 0', 'UPDATE graph_local SET graph_template_id = 0'] as $statement) {
            $this->db->exec($statement . ' WHERE graph_template_id IN (' . $ids . ') AND ' . (str_contains($statement, 'graph_local') ? '1 = 1' : 'local_graph_id > 0'));
        }
    }

    /** @return string the revision an editor opened now would carry */
    protected function revision(int $id): string
    {
        $row = $this->db->query('SELECT id, name, multiple, test_source FROM graph_templates WHERE id = ' . $id)->fetch(\PDO::FETCH_ASSOC);
        $graph = $this->db->query('SELECT * FROM graph_templates_graph WHERE local_graph_id = 0 AND graph_template_id = ' . $id)->fetch(\PDO::FETCH_ASSOC) ?: [];

        return GraphTemplateEdit::revision($row, $graph);
    }

    protected function selectionRevision(int $id): string
    {
        $row = $this->db->query('SELECT id, name, multiple, test_source FROM graph_templates WHERE id = ' . $id)->fetch(\PDO::FETCH_ASSOC);

        return GraphTemplateSelection::revision($row, (int) $this->db->query('SELECT COUNT(*) FROM graph_local WHERE graph_template_id = ' . $id)->fetchColumn());
    }

    /**
     * Template 1's valid editor post with the parameters given: a plain string is the value, a pair is the value and whether the template leaves it to the graph.
     *
     * @param array<string, string|bool|array{string, bool}> $values
     * @return array<string, array{value: string|bool, override: bool}> every field of the form, the given ones replaced
     */
    protected function parameters(array $values): array
    {
        // All 30 fields of the form, as an editor opened on template 1 posts them: ten checkboxes and twenty texts.
        $parameters = array_fill_keys(['slope_mode', 'auto_scale', 'auto_scale_log', 'scale_log_units', 'auto_scale_rigid', 'auto_padding', 'no_gridfit', 'alt_y_grid', 'dynamic_labels', 'force_rules_legend'], ['value' => false, 'override' => false])
            + array_fill_keys(['unit_value', 'right_axis', 'right_axis_label', 'right_axis_format', 'right_axis_formatter', 'left_axis_formatter', 'unit_length', 'tab_width', 'legend_position', 'legend_direction'], ['value' => '', 'override' => false])
            + ['title' => ['value' => 'Traffic', 'override' => false], 'image_format_id' => ['value' => '1', 'override' => false], 'height' => ['value' => '120', 'override' => false],
                'width' => ['value' => '500', 'override' => false], 'base_value' => ['value' => '1000', 'override' => false], 'upper_limit' => ['value' => '100', 'override' => false],
                'lower_limit' => ['value' => '0', 'override' => false], 'vertical_label' => ['value' => 'bits', 'override' => true], 'unit_exponent_value' => ['value' => '', 'override' => false],
                'auto_scale_opts' => ['value' => '1', 'override' => false]];
        foreach ($values as $field => $value) {
            $parameters[$field] = is_array($value) ? ['value' => $value[0], 'override' => $value[1]] : ['value' => $value, 'override' => false];
        }

        return $parameters;
    }

    /**
     * The payload of an editor save: template 1's unchanged settings with the given parts replaced.
     *
     * @param array<string, mixed> $override
     * @return array{settings: array<string, mixed>, revision?: string}
     */
    protected function save(array $override, ?string $revision): array
    {
        $settings = $override + ['name' => 'Traffic', 'multiple' => false, 'test_source' => false, 'graph_template_graph_id' => 1, 'parameters' => $this->parameters([])];

        return $revision === null ? ['settings' => $settings] : ['settings' => $settings, 'revision' => $revision];
    }

    /**
     * @param array<string, list<array<string, string>>> $tables
     * @return array<string, string>
     */
    protected function row(array $tables, string $table, string $id): array
    {
        foreach ($tables[$table] as $row) {
            if ($row['id'] === $id) {
                return $row;
            }
        }
        self::fail($table . ' has no row ' . $id);
    }

    /** @return array<string, list<array<string, string>>> */
    protected function state(): array
    {
        $state = [];
        foreach (self::TABLES as $table => $order) {
            $state[$table] = $this->db->query('SELECT * FROM `' . $table . '` ORDER BY ' . $order)->fetchAll(\PDO::FETCH_ASSOC);
        }

        return $state;
    }

    /**
     * @param list<int> $ids
     * @return array{revisions: array<int, string>} the revisions a confirmation page would carry now
     */
    protected function bulk(array $ids): array
    {
        $revisions = [];
        foreach ($ids as $id) {
            $revisions[$id] = $this->selectionRevision($id);
        }

        return ['revisions' => $revisions];
    }

    /**
     * @param array{0: int, 1: array<string, mixed>} $answer
     * @return array{int, string}
     */
    protected function outcome(array $answer): array
    {
        return [$answer[0], $answer[1]['status']];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{int, array<string, mixed>}
     */
    protected function worker(int $actor, string $action, array $payload, string $poller = '1', int $id = 0): array
    {
        return $this->runWorker('bin/legacy-graph-template-editor.php', 'KADUPUL_GRAPH_TEMPLATE_RESULT', $actor, $action, $payload, $id, $poller);
    }
}

pest()->extend(GraphTemplateEditorWorkerNativeFixture::class);

dataset('refused forms', GraphTemplateEditorWorkerNativeFixture::refusedForms(...));

dataset('item moves', GraphTemplateEditorWorkerNativeFixture::itemMoves(...));

dataset('broken legends', GraphTemplateEditorWorkerNativeFixture::brokenLegends(...));

test('find reports an existing template with its fields items and inputs', function (): void {
    $this->db->exec("UPDATE graph_templates_graph SET t_height = 'on', upper_limit = '75' WHERE id = 1;
        INSERT INTO data_template_rrd (id, hash, local_data_id, local_data_template_rrd_id, data_template_id, data_source_name) VALUES (401, '', 0, 0, 1, 'third');
        INSERT INTO graph_templates_item (id, hash, local_graph_id, graph_template_id, local_graph_template_item_id, task_item_id, color_id, alpha, graph_type_id, consolidation_function_id, text_format, sequence) VALUES (8, '', 0, 1, 0, 401, 1, '80', 4, 1, 'Third', 3)");
    [$status, $answer] = $this->worker(9, 'find', [], '1', 1);
    expect($status)->toBe(0, json_encode($answer, JSON_THROW_ON_ERROR));
    $result = $answer['result'];
    expect($result['template'])->toBe(['id' => 1, 'name' => 'Traffic', 'multiple' => false, 'test_source' => false]);
    expect([$result['graph_template_graph_id'], $result['revision'], $result['graphs']])->toBe([1, $this->revision(1), 2]);
    // The form is the legacy graph configuration definitions with the template's own values: all 30 of them, the title among them.
    $fields = array_column($result['fields'], null, 'name');
    expect($fields)->toHaveCount(30);
    expect([$fields['title']['value'], $fields['title']['override']])->toBe(['Traffic', false]);
    expect([$fields['height']['value'], $fields['height']['override'], $fields['upper_limit']['value']])->toBe(['120', true, '75']);
    expect([$fields['vertical_label']['value'], $fields['vertical_label']['override']])->toBe(['bits', true]);
    expect([$fields['image_format_id']['method'], $fields['auto_scale_opts']['method'], $fields['slope_mode']['method']])->toBe(['drop_array', 'radio', 'checkbox']);
    self::assertNotEmpty($fields['image_format_id']['options']);
    self::assertNotSame('', $fields['height']['description']);
    // What the page parses is exactly what the worker answered.
    foreach ($result['fields'] as $field) {
        GraphParameterField::fromArray($field);
    }
    // Only the free-text fields stored in an integer column have a range: mediumint(8) signed. A varchar column, a list and a checkbox have none.
    expect(array_filter(array_column($result['fields'], 'range', 'name')))->toBe(['height' => [-8388608, 8388607], 'width' => [-8388608, 8388607], 'base_value' => [-8388608, 8388607]]);
    // The items in the order of the old list, each with the names it resolved; an item without a data source has none.
    expect(array_column($result['items'], 'id'))->toBe([5, 9, 8]);
    expect([$result['items'][0]['type'], $result['items'][0]['text_format'], $result['items'][0]['data_source'], $result['items'][0]['alpha']])->toBe(['LINE1', 'In', null, 'FF']);
    expect([$result['items'][2]['data_source'], $result['items'][2]['alpha'], $result['items'][2]['sequence'], $result['items'][2]['hard_return']])->toBe(['Interface (third)', '80', 3, false]);
    expect($result['inputs'])->toBe([['id' => 1, 'name' => 'Color']]);
    // A missing template is a 404, and both realms are rechecked.
    expect($this->worker(9, 'find', [], '1', 99)[1]['status'])->toBe('not_found');
    expect($this->worker(10, 'find', [], '1', 1)[1]['status'])->toBe('denied');
    expect($this->worker(11, 'find', [], '1', 1)[1]['status'])->toBe('denied');
});

test('find offers a new template from the definitions defaults', function (): void {
    [$status, $answer] = $this->worker(9, 'find', [], '1', 0);
    expect($status)->toBe(0, json_encode($answer, JSON_THROW_ON_ERROR));
    $result = $answer['result'];
    expect([$result['template'], $result['graph_template_graph_id'], $result['revision'], $result['graphs'], $result['items'], $result['inputs']])->toBe([null, 0, '', 0, [], []]);
    $fields = array_column($result['fields'], null, 'name');
    expect($fields)->toHaveCount(30);
    expect([$fields['slope_mode']['value'], $fields['slope_mode']['override']])->toBe([true, false]);
});

test('a save writes the template and pushes its untemplated fields to the graphs', function (): void {
    $revision = $this->revision(1);
    [$status, $answer] = $this->worker(9, 'save', $this->save(['name' => 'Traffic 2', 'parameters' => $this->parameters(['title' => 'Traffic 2', 'height' => '240', 'upper_limit' => '200', 'width' => ['700', true], 'vertical_label' => 'fresh'])], $revision), '1', 1);
    expect($status)->toBe(0, json_encode($answer, JSON_THROW_ON_ERROR));
    expect($answer['result'])->toBe(['id' => 1, 'graphs' => 2]);
    $tables = $this->state();
    expect($this->row($tables, 'graph_templates', '1')['name'])->toBe('Traffic 2');
    $template = $this->row($tables, 'graph_templates_graph', '1');
    expect([$template['title'], $template['height'], $template['upper_limit'], $template['t_width'], $template['width'], $template['t_vertical_label'], $template['vertical_label']])->toBe(['Traffic 2', '240', '200', 'on', '700', '', 'fresh']);
    // The fields the template does not leave to the graph reach every graph of the template, and the title cache follows the title.
    foreach (['10', '11'] as $graph) {
        $row = $this->row($tables, 'graph_templates_graph', $graph);
        expect([$row['title'], $row['title_cache'], $row['height'], $row['upper_limit'], $row['vertical_label']])->toBe(['Traffic 2', 'Traffic 2', '240', '200', 'fresh'], 'graph ' . $graph);
        // A field the template leaves to the graph keeps the graph's own value.
        expect($row['width'])->toBe('400', 'graph ' . $graph);
    }
    // Another template and its graph are not touched.
    expect($this->row($tables, 'graph_templates_graph', '12'))->toBe($this->row($this->seeded, 'graph_templates_graph', '12'));
    expect($this->row($tables, 'graph_templates', '2'))->toBe($this->row($this->seeded, 'graph_templates', '2'));
});

test('an unchanged title is pushed but does not rebuild the title caches', function (): void {
    [$status, $answer] = $this->worker(9, 'save', $this->save(['parameters' => $this->parameters(['height' => '240'])], $this->revision(1)), '1', 1);
    expect($status)->toBe(0, json_encode($answer, JSON_THROW_ON_ERROR));
    $tables = $this->state();
    foreach (['10', '11'] as $graph) {
        $row = $this->row($tables, 'graph_templates_graph', $graph);
        $was = $this->row($this->seeded, 'graph_templates_graph', $graph);
        // The title column is pushed out, the cache is not rebuilt, and the other fields follow the template.
        expect([$row['title'], $row['title_cache'], $row['height'], $row['width']])->toBe(['Traffic', $was['title_cache'], '240', '500'], 'graph ' . $graph);
    }
});

test('a save of a template no graph uses writes only the template', function (): void {
    $this->db->exec('DELETE FROM graph_local WHERE graph_template_id = 2');
    $before = $this->state();
    [$status, $answer] = $this->worker(9, 'save', $this->save(['name' => 'Errors 2', 'multiple' => true, 'graph_template_graph_id' => 2, 'parameters' => $this->parameters(['title' => 'Errors 2'])], $this->revision(2)), '1', 2);
    expect([$status, $answer['result']])->toBe([0, ['id' => 2, 'graphs' => 0]], json_encode($answer, JSON_THROW_ON_ERROR));
    $tables = $this->state();
    expect($this->row($tables, 'graph_templates', '2')['name'])->toBe('Errors 2');
    expect($this->row($tables, 'graph_templates_graph', '2')['title'])->toBe('Errors 2');
    // Without a graph in graph_local the push-out stops: graph 12 keeps its title.
    expect($this->row($tables, 'graph_templates_graph', '12'))->toBe($this->row($before, 'graph_templates_graph', '12'));
});

test('a save of a new template stores it and its graph parameters and touches nothing else', function (): void {
    $before = $this->state();
    [$status, $answer] = $this->worker(9, 'save', $this->save(['name' => 'Fresh', 'multiple' => true, 'graph_template_graph_id' => 0, 'parameters' => $this->parameters(['title' => 'Fresh title', 'upper_limit' => '100', 'lower_limit' => '0'])], null), '1', 0);
    expect($status)->toBe(0, json_encode($answer, JSON_THROW_ON_ERROR));
    expect($answer['result'])->toBe(['id' => 4, 'graphs' => 0]);
    $tables = $this->state();
    $template = $this->row($tables, 'graph_templates', '4');
    expect([$template['name'], $template['multiple'], $template['test_source']])->toBe(['Fresh', 'on', '']);
    self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $template['hash']);
    $graph = $this->row($tables, 'graph_templates_graph', '13');
    expect([$graph['local_graph_id'], $graph['local_graph_template_graph_id'], $graph['graph_template_id'], $graph['title'], $graph['height'], $graph['width'], $graph['upper_limit'], $graph['base_value']])->toBe(['0', '0', '4', 'Fresh title', '120', '500', '100', '1000']);
    // Nothing else changes: a template without graphs has nothing to push out.
    foreach (self::TABLES as $table => $order) {
        expect(array_slice($tables[$table], 0, count($before[$table])))->toBe($before[$table], $table);
    }
    expect($tables['graph_templates'])->toHaveCount(count($before['graph_templates']) + 1);
    expect($tables['graph_templates_graph'])->toHaveCount(count($before['graph_templates_graph']) + 1);
});

test('a save with an untemplated title keeps every graph title and accepts empty and unknown limits', function (): void {
    [$status, $answer] = $this->worker(9, 'save', $this->save(['parameters' => $this->parameters(['title' => ['', true], 'upper_limit' => '', 'lower_limit' => 'U'])], $this->revision(1)), '1', 1);
    expect($status)->toBe(0, json_encode($answer, JSON_THROW_ON_ERROR));
    $tables = $this->state();
    $template = $this->row($tables, 'graph_templates_graph', '1');
    expect([$template['t_title'], $template['title'], $template['upper_limit'], $template['lower_limit']])->toBe(['on', '', '', 'U']);
    // The graphs keep their titles and caches; the other templated fields still reach them.
    foreach (['10', '11'] as $graph) {
        $row = $this->row($tables, 'graph_templates_graph', $graph);
        $was = $this->row($this->seeded, 'graph_templates_graph', $graph);
        expect([$row['title'], $row['title_cache'], $row['lower_limit']])->toBe([$was['title'], $was['title_cache'], 'U'], 'graph ' . $graph);
    }
});

test('an unchanged save still pushes the template out as the page did', function (): void {
    $this->db->exec("UPDATE graph_templates_graph SET height = 7 WHERE id = 10");
    [$status] = $this->worker(9, 'save', $this->save(['parameters' => $this->parameters([])], $this->revision(1)), '1', 1);
    expect($status)->toBe(0);
    expect($this->row($this->state(), 'graph_templates_graph', '10')['height'])->toBe('120');
});

test('what the page builds from a real find is what the worker saves', function (): void {
    [, $answer] = $this->worker(9, 'find', [], '1', 1);
    // The page's own state reads the answer, shows it as a form and turns the unchanged form into the edit it posts.
    $state = GraphTemplateEditorState::fromArray($answer['result']);
    $data = $state->formData();
    $data['parameters']['height'] = ['override' => true, 'value' => '240'];
    $saved = $this->worker(9, 'save', ['settings' => $state->edit($data)->toArray(), 'revision' => $state->revision], '1', 1);
    expect([$saved[0], $saved[1]['status'], $saved[1]['result']])->toBe([0, 'ok', ['id' => 1, 'graphs' => 2]], json_encode($saved[1], JSON_THROW_ON_ERROR));
    expect(array_values($this->db->query('SELECT t_height, height FROM graph_templates_graph WHERE id = 1')->fetch(\PDO::FETCH_ASSOC)))->toBe(['on', '240']);
    // The editor opened again shows what it saved, and the unchanged form of that is the same edit.
    [, $again] = $this->worker(9, 'find', [], '1', 1);
    $reopened = GraphTemplateEditorState::fromArray($again['result']);
    expect($reopened->formData()['parameters']['height'])->toBe(['override' => true, 'value' => '240']);
    expect($reopened->edit($reopened->formData())->toArray())->toBe($state->edit($data)->toArray());
});

test('find gives the page nothing the catalog lacks', function (): void {
    // Every text the page translates is in the English catalog, so no installation shows an untranslated key by mistake.
    $catalog = Yaml::parseFile(dirname(__DIR__, 2) . '/config/translations/graph_template.en.yaml');
    $texts = [];
    foreach ([0, 1] as $id) {
        [, $answer] = $this->worker(9, 'find', [], '1', $id);
        foreach (GraphTemplateEditorState::fromArray($answer['result'])->fields as $field) {
            // A list drawn from the database holds installation data, which is shown as it is.
            $texts = [...$texts, $field->label, $field->description, ...($field->method === 'drop_sql' ? [] : array_column($field->options ?? [], 'label'))];
            $field->none === null || $texts[] = $field->none;
        }
    }
    $missing = array_values(array_filter(array_unique($texts), static fn(string $text): bool => $text !== '' && !array_key_exists($text, $catalog)));
    expect($missing)->toBe([]);
});

test('a save refuses a graph template graph id that is not the templates own row', function (): void {
    // graph_templates.php wrote whatever row it was given: a save of template 1 overwrote the parameters of template 2.
    $before = $this->state();
    $revision = $this->revision(1);
    foreach ([2, 10, 99, 0] as $foreign) {
        $answer = $this->worker(9, 'save', $this->save(['graph_template_graph_id' => $foreign, 'parameters' => $this->parameters(['title' => 'Hijacked'])], $revision), '1', 1);
        expect([$answer[0], $answer[1]['status'], $answer[1]['result']['field']])->toBe([1, 'invalid', 'graph_template_graph_id'], 'row ' . $foreign);
    }
    // A new template has no row of its own to write, so any id is foreign to it.
    $answer = $this->worker(9, 'save', $this->save(['name' => 'Fresh', 'graph_template_graph_id' => 2, 'parameters' => $this->parameters(['title' => 'Hijacked'])], null), '1', 0);
    expect([$answer[0], $answer[1]['status'], $answer[1]['result']['field']])->toBe([1, 'invalid', 'graph_template_graph_id']);
    expect($this->state())->toBe($before);
});

/** @param array<string, mixed> $override */
test('a refused form writes nothing', function (array $override, string $field): void {
    $before = $this->state();
    if (isset($override['parameters'])) {
        $override['parameters'] = $this->parameters($override['parameters']);
    }
    $answer = $this->worker(9, 'save', $this->save($override, $this->revision(1)), '1', 1);
    expect([$answer[0], $answer[1]['status'], $answer[1]['result']['field']])->toBe([1, 'invalid', $field]);
    expect($this->state())->toBe($before);
})->with('refused forms');

test('a save refuses what the installation does not offer or a column cannot hold before any write', function (): void {
    $before = $this->state();
    $revision = $this->revision(1);
    $cases = [
        'number beyond the column' => [['height' => '8388608'], 'height', ['%min%' => '-8388608', '%max%' => '8388607']],
        'number far beyond the column' => [['base_value' => '99999999999999999999'], 'base_value', ['%min%' => '-8388608', '%max%' => '8388607']],
        'text beyond the column' => [['upper_limit' => str_repeat('9', 21)], 'upper_limit', ['%count%' => '20']],
        'a choice that is not offered' => [['image_format_id' => '7'], 'image_format_id', []],
        'a field the form does not have' => [['no_such_field' => 'x'], 'no_such_field', []],
        'a checkbox given text' => [['slope_mode' => 'on'], 'slope_mode', []],
        'text given to a box' => [['height' => true], 'height', []],
    ];
    foreach ($cases as $name => [$parameters, $field, $messageParameters]) {
        $answer = $this->worker(9, 'save', $this->save(['parameters' => $this->parameters($parameters)], $revision), '1', 1);
        expect([$answer[0], $answer[1]['status'], $answer[1]['result']['field'], $answer[1]['result']['parameters']])->toBe([1, 'invalid', $field, $messageParameters], $name);
    }
    expect($this->state())->toBe($before);
    // The bounds themselves are stored, and a value with leading zeros counts as the number it names.
    $answer = $this->worker(9, 'save', $this->save(['parameters' => $this->parameters(['height' => '8388607', 'width' => '0000000000000000000000050'])], $revision), '1', 1);
    expect([$answer[0], $answer[1]['status']])->toBe([0, 'ok']);
    expect([$this->row($this->state(), 'graph_templates_graph', '1')['height'], $this->row($this->state(), 'graph_templates_graph', '1')['width']])->toBe(['8388607', '50']);
});

test('a save of a partial form writes nothing instead of clearing the fields it leaves out', function (): void {
    $before = $this->state();
    $settings = $this->save([], $this->revision(1));
    unset($settings['settings']['parameters']['vertical_label']);
    $answer = $this->worker(9, 'save', $settings, '1', 1);
    expect([$answer[0], $answer[1]['status'], $answer[1]['result']['field']])->toBe([1, 'invalid', 'vertical_label']);
    expect($this->state())->toBe($before);
});

test('a save of a stale form or a missing or forbidden template writes nothing', function (): void {
    $revision = $this->revision(1);
    $before = $this->state();
    expect($this->outcome($this->worker(9, 'save', $this->save([], $revision), '1', 99)))->toBe([1, 'not_found']);
    expect($this->outcome($this->worker(9, 'save', $this->save([], str_repeat('a', 64)), '1', 1)))->toBe([1, 'conflict']);
    // An existing template needs the revision of the form.
    expect($this->outcome($this->worker(9, 'save', $this->save([], null), '1', 1)))->toBe([1, 'conflict']);
    // A change by another writer after the form was built makes it stale, whichever row it touched.
    $this->db->exec("UPDATE graph_templates_graph SET vertical_label = 'other' WHERE id = 1");
    expect($this->outcome($this->worker(9, 'save', $this->save([], $revision), '1', 1)))->toBe([1, 'conflict']);
    $this->db->exec("UPDATE graph_templates_graph SET vertical_label = 'bits' WHERE id = 1");
    expect($this->outcome($this->worker(10, 'save', $this->save([], $revision), '1', 1)))->toBe([1, 'denied']);
    expect($this->outcome($this->worker(11, 'save', $this->save([], $revision), '1', 1)))->toBe([1, 'denied']);
    expect($this->state())->toBe($before);
    // Malformed settings never reach a lock.
    foreach ([['name' => 5], ['multiple' => 'on'], ['parameters' => ['title' => 'x']], ['parameters' => ['title' => ['value' => 5, 'override' => false]]], ['extra' => 1]] as $bad) {
        expect($this->outcome($this->worker(9, 'save', ['settings' => $bad + $this->save([], null)['settings'], 'revision' => $revision], '1', 1)))->toBe([1, 'invalid'], json_encode($bad));
    }
    expect($this->outcome($this->worker(9, 'save', ['settings' => 'x'], '1', 1)))->toBe([1, 'invalid']);
    expect($this->state())->toBe($before);
});

test('a failure while saving leaves everything in place', function (): void {
    $before = $this->state();
    // The push-out fails on the first graph after the template and its parameters were written.
    $this->db->exec("CREATE TRIGGER fail_push BEFORE UPDATE ON graph_templates_graph FOR EACH ROW BEGIN IF NEW.local_graph_id = 10 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'injected'; END IF; END");
    $answer = $this->worker(9, 'save', $this->save(['name' => 'Changed', 'parameters' => $this->parameters(['height' => '240'])], $this->revision(1)), '1', 1);
    expect([$answer[0], $answer[1]['status']])->toBe([1, 'failed']);
    expect($this->state())->toBe($before);
});

test('select reports the graphs that use each template', function (): void {
    [$status, $answer] = $this->worker(9, 'select', ['ids' => [3, 1, 2]]);
    expect($status)->toBe(0, json_encode($answer, JSON_THROW_ON_ERROR));
    $templates = $answer['result']['templates'];
    expect(array_map(static fn(array $row): array => [$row['id'], $row['name'], $row['graphs']], $templates))->toBe([[1, 'Traffic', 2], [2, 'Errors', 1], [3, 'Spare', 0]]);
    expect($templates[1]['revision'])->toBe($this->selectionRevision(2));
    foreach ([[], [1, 1], [0], [1.5], [16777216]] as $ids) {
        expect($this->outcome($this->worker(9, 'select', ['ids' => $ids])))->toBe([1, 'invalid'], json_encode($ids));
    }
    expect($this->outcome($this->worker(9, 'select', ['ids' => [1, 99]])))->toBe([1, 'not_found']);
    expect($this->worker(10, 'select', ['ids' => [1]])[1]['status'])->toBe('denied');
    expect($this->worker(11, 'select', ['ids' => [1]])[1]['status'])->toBe('denied');
});

/** @param array<int, string> $expected */
test('an item move does what the old page did and carries the sequence to every graph', function (string $action, string $item, array $expected): void {
    $this->seedItems();
    [$status, $answer] = $this->item($action, (int) $item);
    expect([$status, $answer['status'], $answer['result']])->toBe([0, 'ok', ['item' => (int) $item]], json_encode($answer, JSON_THROW_ON_ERROR));
    expect($this->sequences())->toEqual($expected);
    // Nothing but the sequence column of this template's items changes.
    $strip = static fn(array $tables): array => array_map(static fn(array $rows): array => array_map(static fn(array $row): array => array_diff_key($row, ['sequence' => true]), $rows), $tables);
    expect($strip($this->state()))->toBe($strip($this->seeded));
})->with('item moves');

test('an item remove does what the old page did and leaves the other sequences alone', function (): void {
    $this->seedItems();
    [$status, $answer] = $this->item('item_remove', 40);
    expect([$status, $answer['status'], $answer['result']])->toBe([0, 'ok', ['item' => 40]], json_encode($answer, JSON_THROW_ON_ERROR));
    $tables = $this->state();
    // The item and its copy in graph 20 are gone; the others keep their sequence, so the gap stays.
    expect($this->sequences())->toEqual(['41' => '2', '42' => '3', '43' => '4', '44' => '5', '141' => '2', '142' => '3', '143' => '4', '144' => '5']);
    // Input 3 named item 40 alone and goes; input 4 names item 42 as well and stays, without 40.
    expect(array_column($tables['graph_template_input'], 'id'))->toBe(['1', '2', '4']);
    expect(array_map(static fn(array $row): array => [$row['graph_template_input_id'], $row['graph_template_item_id']], $tables['graph_template_input_defs']))->toBe([['1', '5'], ['1', '9'], ['2', '7'], ['4', '42']]);
    foreach (['graph_templates', 'graph_templates_graph', 'graph_local', 'snmp_query_graph', 'host_template_graph'] as $table) {
        expect($tables[$table])->toBe($this->seeded[$table], $table);
    }
    // The editor's next read shows the template without the item, under a new revision.
    $items = $this->worker(9, 'find', [], '1', 4)[1]['result']['items'];
    expect(array_column($items, 'id'))->toBe([41, 42, 43, 44]);
});

test('an item of another template is refused whosever revision is given', function (): void {
    // The old page removed the item it was given whatever template it was told: with the id of template 1 it deleted
    // item 40's rows and definitions but removed no input.
    $this->seedItems();
    foreach (['item_move_up', 'item_move_down', 'item_remove'] as $action) {
        expect($this->outcome($this->item($action, 40, null, 1)))->toBe([1, 'not_found'], $action);
        // An item that exists nowhere is the same refusal.
        expect($this->outcome($this->item($action, 4000, null, 4)))->toBe([1, 'not_found'], $action);
        // So is a copy in a graph, which is not an item of the template.
        expect($this->outcome($this->item($action, 140, null, 4)))->toBe([1, 'not_found'], $action);
    }
    expect($this->state())->toBe($this->seeded);
});

test('an item action on a stale revision writes nothing', function (): void {
    $this->seedItems();
    $revision = $this->itemsRevision(4);
    // Another writer moved an item, or edited one, or added one, after the editor read the template.
    $changes = [
        ['UPDATE graph_templates_item SET sequence = 9 WHERE id = 44', 'UPDATE graph_templates_item SET sequence = 5 WHERE id = 44'],
        ["UPDATE graph_templates_item SET text_format = 'Changed' WHERE id = 41", "UPDATE graph_templates_item SET text_format = 'Current' WHERE id = 41"],
        ["INSERT INTO graph_templates_item (id, hash, local_graph_id, graph_template_id, local_graph_template_item_id, graph_type_id, sequence) VALUES (45, '', 0, 4, 0, 9, 6)", 'DELETE FROM graph_templates_item WHERE id = 45'],
    ];
    foreach ($changes as [$change, $undo]) {
        $this->db->exec($change);
        $changed = $this->state();
        foreach (['item_move_up', 'item_move_down', 'item_remove'] as $action) {
            expect($this->outcome($this->item($action, 40, $revision)))->toBe([1, 'conflict'], $action . ': ' . $change);
            expect($this->state())->toBe($changed, $action . ': ' . $change);
        }
        $this->db->exec($undo);
    }
    // Undone, the editor's revision is valid again.
    expect($this->state())->toBe($this->seeded);
    expect($this->outcome($this->item('item_move_down', 40, $revision)))->toBe([0, 'ok']);
});

test('an item action refuses a malformed command an absent template and an actor without both realms', function (): void {
    $this->seedItems();
    $revision = $this->itemsRevision(4);
    foreach (['item_move_up', 'item_move_down', 'item_remove'] as $action) {
        foreach ([0, -1, '40', 40.5, null, 4294967296] as $item) {
            expect($this->outcome($this->item($action, $item, $revision)))->toBe([1, 'invalid'], $action . ' ' . json_encode($item));
        }
        foreach ([null, '', 'ABCDEF', str_repeat('A', 64), str_repeat('a', 63), str_repeat('a', 64) . "\n", 7] as $bad) {
            expect($this->outcome($this->worker(9, $action, ['item' => 40, 'revision' => $bad], '1', 4)))->toBe([1, 'invalid'], $action . ' ' . json_encode($bad));
        }
        // A payload without the item, a template of no id, and a template that does not exist.
        expect($this->outcome($this->worker(9, $action, ['revision' => $revision], '1', 4)))->toBe([1, 'invalid'], $action);
        expect($this->outcome($this->worker(9, $action, ['item' => 40, 'revision' => $revision], '1', 0)))->toBe([1, 'invalid'], $action);
        expect($this->outcome($this->worker(9, $action, ['item' => 40, 'revision' => $revision], '1', 99)))->toBe([1, 'not_found'], $action);
        // The console realm and the Graph Templates realm are both rechecked.
        expect($this->outcome($this->item($action, 40, $revision, 4, 10)))->toBe([1, 'denied'], $action);
        expect($this->outcome($this->item($action, 40, $revision, 4, 11)))->toBe([1, 'denied'], $action);
        expect($this->outcome($this->item($action, 40, $revision, 4, 99)))->toBe([1, 'denied'], $action);
    }
    expect($this->state())->toBe($this->seeded);
});

test('a failure while moving or removing an item leaves everything in place', function (): void {
    $this->seedItems();
    // A write that fails after earlier ones: the item moves, then the sequence of a graph's copy is refused.
    $this->db->exec("CREATE TRIGGER fail_copy BEFORE UPDATE ON graph_templates_item FOR EACH ROW BEGIN IF NEW.local_graph_id = 20 AND NEW.sequence <> OLD.sequence THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'injected'; END IF; END");
    expect($this->outcome($this->item('item_move_down', 40)))->toBe([1, 'failed']);
    expect($this->state())->toBe($this->seeded);
    $this->db->exec('DROP TRIGGER fail_copy');
    // A removal that fails after the item and its copies are gone.
    $this->db->exec("CREATE TRIGGER fail_defs BEFORE DELETE ON graph_template_input_defs FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'injected'");
    expect($this->outcome($this->item('item_remove', 40)))->toBe([1, 'failed']);
    expect($this->state())->toBe($this->seeded);
});

test('a move or removal that the database did not keep is not committed', function (): void {
    $this->seedItems();
    // A trigger that keeps the old sequence of a graph's copy stands for any coercion the read-back must catch.
    $this->db->exec("CREATE TRIGGER keep_copy BEFORE UPDATE ON graph_templates_item FOR EACH ROW BEGIN IF NEW.local_graph_id = 20 THEN SET NEW.sequence = OLD.sequence; END IF; END");
    expect($this->outcome($this->item('item_move_down', 40)))->toBe([1, 'failed']);
    expect($this->state())->toBe($this->seeded);
    $this->db->exec('DROP TRIGGER keep_copy');
    // A definition that comes back after the item's rows were removed.
    $this->db->exec('CREATE TRIGGER revive AFTER DELETE ON graph_templates_item FOR EACH ROW INSERT INTO graph_template_input_defs (graph_template_input_id, graph_template_item_id) VALUES (4, OLD.id)');
    expect($this->outcome($this->item('item_remove', 40)))->toBe([1, 'failed']);
    expect($this->state())->toBe($this->seeded);
});

test('the item form offers the choices of the old page', function (): void {
    $this->seedDataSources();
    // A new item of a template whose items name no data source starts with None and lists every one.
    $new = $this->itemForm(0);
    expect([$new['template'], $new['item'], $new['data_template_id'], $new['default_task_item_id']])->toBe([['id' => 1, 'name' => 'Traffic'], null, 0, 0]);
    expect($new['items_revision'])->toBe($this->itemsRevision(1));
    $every = ['0' => 'None', '403' => 'Collisions -  (collisions)', '401' => 'Interface -  (traffic_in)', '402' => 'Interface -  (traffic_out)'];
    expect($new['choices']['data_sources'])->toBe($every);
    expect($new['choices']['data_templates'])->toBe(['0' => 'Any', '2' => 'Collisions', '1' => 'Interface']);
    expect([$new['choices']['graph_types'][4], $new['choices']['graph_types'][7], $new['choices']['graph_types'][10]])->toBe(['LINE1', 'AREA', 'LEGEND']);
    expect($new['choices']['consolidation_functions'][1])->toBe('AVERAGE');
    expect([$new['choices']['colors'][0], $new['choices']['colors'][1], $new['choices']['colors'][4]])->toBe(['None', 'Black (000000)', 'FAFD9E']);
    expect([$new['choices']['cdefs'][0], $new['choices']['cdefs'][2]])->toBe(['None', 'Turn Bytes into Bits']);
    expect($new['choices']['vdefs'][0])->toBe('None');
    expect($new['choices']['alphas']['FF'])->toBe('100%');
    self::assertArrayNotHasKey('0', $new['choices']['gprints']);
    self::assertContains('Normal', $new['choices']['gprints']);
    expect(array_slice(array_keys($new['choices']['textaligns']), 0, 2))->toBe(['', 'left']);

    // The stored item, with its data source filtered to the data template that the item uses.
    $this->db->exec("UPDATE graph_templates_item SET task_item_id = 402, alpha = '7f', shift = 'on', value = '-3600', hard_return = 'on', dashes = '2,1', dash_offset = '3', line_width = 2.5, graph_type_id = 20, cdef_id = 2, gprint_id = 3 WHERE id = 9");
    $stored = $this->itemForm(9);
    expect($stored['item'])->toBe(['id' => 9, 'graph_type_id' => 20, 'task_item_id' => 402, 'color_id' => 2, 'alpha' => '7F', 'consolidation_function_id' => 1, 'cdef_id' => 2, 'vdef_id' => 0,
        'shift' => true, 'value' => '-3600', 'gprint_id' => 3, 'textalign' => '', 'text_format' => 'Out', 'hard_return' => true, 'line_width' => '2.50', 'dashes' => '2,1', 'dash_offset' => '3', 'sequence' => 2]);
    expect([$stored['data_template_id'], array_map(strval(...), array_keys($stored['choices']['data_sources']))])->toBe([1, ['0', '401', '402']]);
    // A new item starts with the data source chosen last, and an item without one lists them all.
    $next = $this->itemForm(0);
    expect([$next['data_template_id'], $next['default_task_item_id']])->toBe([1, 402]);
    expect([$this->itemForm(5)['data_template_id'], $this->itemForm(5)['item']['task_item_id'], $this->itemForm(5)['choices']['data_sources']])->toBe([0, 0, $every]);
    // A chosen filter keeps the item's own data source in the list; a data template that is gone filters nothing.
    expect([$this->itemForm(9, 2)['data_template_id'], array_map(strval(...), array_keys($this->itemForm(9, 2)['choices']['data_sources']))])->toBe([2, ['0', '403', '402']]);
    expect([$this->itemForm(9, 999)['data_template_id'], $this->itemForm(9, 999)['choices']['data_sources']])->toBe([0, $every]);

    foreach (['a missing template' => [99, ['item' => 0], 'not_found'], 'a missing item' => [1, ['item' => 999], 'not_found'], 'an item of another template' => [1, ['item' => 7], 'not_found'],
        "a graph's own item" => [1, ['item' => 11], 'not_found'], 'no item' => [1, [], 'invalid'], 'a malformed filter' => [1, ['item' => 5, 'data_template_id' => '1'], 'invalid']] as $case => [$template, $payload, $status]) {
        expect($this->outcome($this->worker(9, 'item_find', $payload, '1', $template)))->toBe([1, $status], $case);
    }
});

test('a new item is added to the template its graphs and the input of its data source', function (): void {
    $this->seedDataSources();
    [$status, $answer] = $this->saveItem(0, ['task_item_id' => 401, 'color_id' => 9, 'alpha' => '', 'text_format' => 'New', 'line_width' => '9', 'hard_return' => true]);
    expect([$status, $answer['result']])->toBe([0, ['item' => 32]], json_encode($answer, JSON_THROW_ON_ERROR));
    $tables = $this->state();
    $item = $this->row($tables, 'graph_templates_item', '32');
    self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $item['hash']);
    expect([$item['local_graph_id'], $item['graph_template_id'], $item['local_graph_template_item_id'], $item['task_item_id'], $item['color_id'],
        $item['alpha'], $item['graph_type_id'], $item['line_width'], $item['gprint_id'], $item['text_format'], $item['hard_return'], $item['sequence']])->toBe(['0', '1', '0', '401', '9', 'FF', '4', '1.00', '2', 'New', 'on', '3']);
    // Each graph of the template receives the item, drawn from its own data source of the same name.
    $copies = array_values(array_filter($tables['graph_templates_item'], static fn(array $row): bool => $row['local_graph_template_item_id'] === '32'));
    expect(array_map(static fn(array $row): array => [$row['local_graph_id'], $row['task_item_id'], $row['text_format'], $row['sequence']], $copies))->toBe([['10', '101', 'New', '3'], ['11', '201', 'New', '3']]);
    // The data source had no input, so one is made for it; a second item with the same data source joins it.
    expect($this->dataSourceInputs())->toBe(['Data Source [traffic_in]:32']);
    expect(array_column($this->seeded['graph_template_input'], 'id'))->toBe(['1', '2']);
    [$status, $answer] = $this->saveItem(0, ['graph_type_id' => 9, 'task_item_id' => 401, 'text_format' => 'Last']);
    expect($status)->toBe(0, json_encode($answer, JSON_THROW_ON_ERROR));
    $second = $answer['result']['item'];
    expect($this->dataSourceInputs())->toBe(['Data Source [traffic_in]:32', 'Data Source [traffic_in]:' . $second]);
    expect([$this->row($this->state(), 'graph_templates_item', (string) $second)['line_width'], $this->row($this->state(), 'graph_templates_item', (string) $second)['sequence']])->toBe(['0.00', '4']);
    // Nothing of another template or graph is touched.
    expect($this->row($this->state(), 'graph_templates_item', '31'))->toBe($this->row($this->seeded, 'graph_templates_item', '31'));
});

test('a line is as wide as its type says whatever width is posted', function (): void {
    $widths = [];
    foreach ([4, 5, 6, 7, 20] as $type) {
        [$status, $answer] = $this->saveItem(5, ['graph_type_id' => $type, 'line_width' => '4.50']);
        expect($status)->toBe(0, json_encode($answer, JSON_THROW_ON_ERROR));
        // The item of the template, and its copies on both graphs.
        $widths[$type] = array_map(fn(string $item): string => $this->row($this->state(), 'graph_templates_item', $item)['line_width'], ['5', '11', '21']);
    }
    expect($widths)->toBe(array_map(static fn(string $width): array => [$width, $width, $width], [4 => '1.00', 5 => '2.00', 6 => '3.00', 7 => '0.00', 20 => '4.50']));
});

test('an answer that cannot be separated from other output is no success', function (): void {
    [$status, $answer] = self::withUnremovableBuffer(fn(): array => $this->worker(9, 'find', [], '1', 1));
    expect([$status, $answer['status'], $answer['result']])->toBe([1, 'failed', []]);
});

test('a legend is saved as one item for each of its lines', function (): void {
    $this->seedDataSources();
    [$status, $answer] = $this->saveItem(9, ['graph_type_id' => 10, 'task_item_id' => 402, 'color_id' => 9, 'text_format' => 'ignored']);
    expect([$status, $answer['result']])->toBe([0, ['item' => 9]], json_encode($answer, JSON_THROW_ON_ERROR));
    $lines = array_values(array_filter($this->state()['graph_templates_item'], static fn(array $row): bool => $row['graph_template_id'] === '1' && $row['local_graph_id'] === '0' && $row['id'] !== '5'));
    expect([
        ['9', $lines[0]['consolidation_function_id'], $lines[0]['text_format'], $lines[0]['hard_return'], $lines[0]['sequence']],
        ...array_map(static fn(array $row): array => [$row['consolidation_function_id'], $row['text_format'], $row['hard_return'], $row['sequence']], array_slice($lines, 1)),
    ])->toBe([['9', '4', 'Cur:', '', '2'], ['1', 'Avg:', '', '3'], ['3', 'Max:', 'on', '4']]);
    expect(array_map(static fn(array $row): array => [$row['graph_type_id'], $row['color_id'], $row['task_item_id']], $lines))->toBe([['9', '0', '402'], ['9', '0', '402'], ['9', '0', '402']]);
    expect($this->dataSourceInputs())->toBe(array_map(static fn(array $row): string => 'Data Source [traffic_out]:' . $row['id'], $lines));
});

test('an edited item reaches its graphs and moves between the inputs of the data sources', function (): void {
    $this->seedDataSources();
    // The data source of item 5 is chosen, then kept, then replaced by that of item 9, then removed.
    expect($this->saveItem(9, ['task_item_id' => 402])[0])->toBe(0);
    expect($this->saveItem(5, ['task_item_id' => 401])[0])->toBe(0);
    expect($this->dataSourceInputs())->toBe(['Data Source [traffic_out]:9', 'Data Source [traffic_in]:5']);

    [$status, $answer] = $this->saveItem(5, ['graph_type_id' => 20, 'task_item_id' => 401, 'color_id' => 9, 'alpha' => '7f', 'line_width' => '2,5', 'cdef_id' => 2, 'text_format' => 'Both', 'textalign' => 'left', 'value' => 'x', 'dashes' => '4', 'dash_offset' => '1']);
    expect([$status, $answer['result']])->toBe([0, ['item' => 5]], json_encode($answer, JSON_THROW_ON_ERROR));
    $tables = $this->state();
    foreach (['5' => '401', '11' => '101', '21' => '201'] as $id => $dataSource) {
        $row = $this->row($tables, 'graph_templates_item', (string) $id);
        expect([$row['task_item_id'], $row['graph_type_id'], $row['color_id'], $row['alpha'], $row['line_width'], $row['cdef_id'],
            $row['text_format'], $row['textalign'], $row['value'], $row['dashes'], $row['dash_offset'], $row['sequence']])->toBe([$dataSource, '20', '9', '7F', '2.50', '2', 'Both', 'left', 'x', '4', '1', '1'], 'item ' . $id);
    }

    expect($this->saveItem(5, ['task_item_id' => 402])[0])->toBe(0);
    expect($this->dataSourceInputs())->toBe(['Data Source [traffic_out]:5', 'Data Source [traffic_out]:9']);
    // The graph's copy follows the other items of the input that the item joined.
    expect([$this->row($this->state(), 'graph_templates_item', '11')['task_item_id'], $this->row($this->state(), 'graph_templates_item', '21')['task_item_id']])->toBe(['102', '202']);

    $this->db->exec('INSERT INTO graph_template_input_defs (graph_template_input_id, graph_template_item_id) VALUES (1, 5)');
    expect($this->saveItem(5, ['task_item_id' => 0])[0])->toBe(0);
    expect($this->dataSourceInputs())->toBe(['Data Source [traffic_out]:9']);
    expect($this->row($this->state(), 'graph_templates_item', '5')['task_item_id'])->toBe('0');
    // An input that does not choose the data source keeps the item.
    expect((int) $this->db->query('SELECT COUNT(*) FROM graph_template_input_defs WHERE graph_template_input_id = 1 AND graph_template_item_id = 5')->fetchColumn())->toBe(1);
});

test('a legend is saved with all its lines or not at all', function (int $item, string $failure): void {
    $this->seedDataSources();
    $this->db->exec($failure);
    expect($this->outcome($this->saveItem($item, ['graph_type_id' => 10, 'task_item_id' => 402])))->toBe([1, 'failed']);
    expect($this->state())->toBe($this->seeded);
})->with('broken legends');

test('a refused item writes nothing', function (): void {
    $this->seedDataSources();
    foreach (['graph_type_id' => 99, 'alpha' => '01', 'consolidation_function_id' => 200, 'textalign' => 'middle', 'task_item_id' => 101, 'color_id' => 9999, 'cdef_id' => 9999, 'vdef_id' => 9999, 'gprint_id' => 9999] as $field => $value) {
        [$status, $answer] = $this->saveItem(5, [$field => $value]);
        expect([$status, $answer['status'], $answer['result']['field'] ?? null])->toBe([1, 'invalid', $field], $field);
    }
    expect($this->outcome($this->worker(9, 'item_save', ['item' => 5, 'settings' => 'text', 'revision' => $this->itemsRevision(1)], '1', 1)))->toBe([1, 'invalid'], 'malformed');
    expect($this->outcome($this->saveItem(5, [], str_repeat('0', 64))))->toBe([1, 'conflict'], 'stale');
    expect($this->outcome($this->saveItem(7, [])))->toBe([1, 'not_found'], 'an item of another template');
    expect($this->outcome($this->saveItem(0, [], str_repeat('0', 64), 99)))->toBe([1, 'not_found'], 'a missing template');
    // A trigger that stores the item elsewhere stands for a write that the database did not keep.
    $this->db->exec('CREATE TRIGGER astray BEFORE INSERT ON graph_templates_item FOR EACH ROW SET NEW.graph_template_id = 3');
    expect($this->outcome($this->saveItem(0, [])))->toBe([1, 'failed'], 'unconfirmed');
    expect($this->state())->toBe($this->seeded);
});

test('delete removes an unused template with its children', function (): void {
    $this->detachGraphsOf('1');
    $before = $this->state();
    [$status, $answer] = $this->worker(9, 'delete', $this->bulk([1]));
    expect($status)->toBe(0, json_encode($answer, JSON_THROW_ON_ERROR));
    $tables = $this->state();

    expect(array_column($tables['graph_templates'], 'id'))->toBe(['2', '3']);
    // The template's own rows go; the graphs, already individual, stay.
    expect(array_column($tables['graph_templates_graph'], 'id'))->toBe(['2', '3', '10', '11', '12']);
    foreach (['10', '11'] as $graph) {
        $row = $this->row($tables, 'graph_templates_graph', $graph);
        expect([$row['graph_template_id'], $row['local_graph_template_graph_id']])->toBe(['0', '0'], 'graph ' . $graph);
        expect(array_diff_key($row, ['graph_template_id' => 1, 'local_graph_template_graph_id' => 1]))->toBe(array_diff_key($this->row($before, 'graph_templates_graph', $graph), ['graph_template_id' => 1, 'local_graph_template_graph_id' => 1]));
    }
    expect(array_column($tables['graph_templates_item'], 'id'))->toBe(['7', '11', '12', '21', '22', '31']);
    foreach (['11', '12', '21', '22'] as $item) {
        $row = $this->row($tables, 'graph_templates_item', $item);
        expect([$row['graph_template_id'], $row['local_graph_template_item_id']])->toBe(['0', '0'], 'item ' . $item);
    }
    expect(array_column($tables['graph_local'], 'graph_template_id'))->toBe(['0', '0', '2']);
    expect(array_column($tables['graph_template_input'], 'id'))->toBe(['2']);
    expect(array_map(static fn(array $row): array => array_values($row), $tables['graph_template_input_defs']))->toBe([['2', '7']]);
    expect(array_column($tables['snmp_query_graph'], 'id'))->toBe(['2']);
    expect(array_column($tables['snmp_query_graph_rrd'], 'snmp_query_graph_id'))->toBe(['2']);
    expect(array_column($tables['snmp_query_graph_rrd_sv'], 'snmp_query_graph_id'))->toBe(['2']);
    expect(array_column($tables['snmp_query_graph_sv'], 'snmp_query_graph_id'))->toBe(['2']);
    expect(array_map(static fn(array $row): array => array_values($row), $tables['host_template_graph']))->toBe([['1', '2']]);
    // The other templates and their graph are untouched.
    expect($this->row($tables, 'graph_templates_graph', '12'))->toBe($this->row($before, 'graph_templates_graph', '12'));
    expect($this->row($tables, 'graph_templates_graph', '3'))->toBe($this->row($before, 'graph_templates_graph', '3'));
});

test('delete of several unused templates removes each one', function (): void {
    $this->detachGraphsOf('1, 2');
    [$status] = $this->worker(9, 'delete', $this->bulk([1, 2, 3]));
    expect($status)->toBe(0);
    $tables = $this->state();
    expect($tables['graph_templates'])->toBe([]);
    expect(array_column($tables['graph_templates_graph'], 'id'))->toBe(['10', '11', '12']);
    expect(array_column($tables['graph_local'], 'graph_template_id'))->toBe(['0', '0', '0']);
    expect($tables['host_template_graph'])->toBe([]);
    expect($tables['graph_template_input'])->toBe([]);
    expect($tables['snmp_query_graph'])->toBe([]);
});

test('delete refuses a template a graph uses and writes nothing', function (): void {
    $before = $this->state();
    $message = 'Graph Templates that are in use cannot be Deleted.  In use is defined as being referenced by a Graph.';
    // A used template, a used one among unused ones and every used one: the whole selection is refused with the revisions current.
    foreach ([[1], [3, 1], [1, 2, 3]] as $ids) {
        [$status, $answer] = $this->worker(9, 'delete', $this->bulk($ids));
        expect([$status, $answer['status'], $answer['result']['message'] ?? null])->toBe([1, 'invalid', $message], json_encode($ids));
        expect($this->state())->toBe($before, json_encode($ids));
    }
    // The same templates are deleted once no graph uses them: template 3 has none.
    [$status] = $this->worker(9, 'delete', $this->bulk([3]));
    expect($status)->toBe(0);
    expect(array_column($this->state()['graph_templates'], 'id'))->toBe(['1', '2']);
    // A graph created after the confirmation is a stale selection, not a deleted template.
    $counted = $this->bulk([2]);
    $this->db->exec("UPDATE graph_local SET graph_template_id = 0 WHERE graph_template_id = 2");
    [$status] = $this->worker(9, 'delete', $counted);
    expect($status)->toBe(1);
    self::assertContains('2', array_column($this->state()['graph_templates'], 'id'));
});

test('delete refuses a stale or unknown or malformed selection and writes nothing', function (): void {
    $stale = $this->bulk([1, 2]);
    $stale['revisions'][2] = str_repeat('a', 64);
    // A graph created from the template after the confirmation changes what the page showed.
    $counted = $this->bulk([3]);
    $this->db->exec("INSERT INTO graph_local (id, graph_template_id, host_id, snmp_query_id, snmp_index) VALUES (13, 3, 0, 0, '')");
    $before = $this->state();
    expect($this->outcome($this->worker(9, 'delete', $stale)))->toBe([1, 'conflict']);
    expect($this->outcome($this->worker(9, 'delete', $counted)))->toBe([1, 'conflict']);
    expect($this->outcome($this->worker(9, 'delete', ['revisions' => [99 => str_repeat('a', 64)]])))->toBe([1, 'not_found']);
    expect($this->outcome($this->worker(10, 'delete', $this->bulk([1]))))->toBe([1, 'denied']);
    expect($this->outcome($this->worker(11, 'delete', $this->bulk([1]))))->toBe([1, 'denied']);
    $good = str_repeat('a', 64);
    foreach (['none' => ['revisions' => []], 'not a list of ids' => ['revisions' => ['a' => $good]], 'short revision' => ['revisions' => [1 => 'abc']], 'revision not a string' => ['revisions' => [1 => 5]],
        'zero id' => ['revisions' => [0 => $good]], 'beyond the column' => ['revisions' => [16777216 => $good]], 'too many' => ['revisions' => array_fill_keys(range(1, 101), $good)], 'no revisions' => []] as $name => $payload) {
        expect($this->outcome($this->worker(9, 'delete', $payload)))->toBe([1, 'invalid'], $name);
    }
    expect($this->state())->toBe($before);
    // A rename after the confirmation is a change too.
    $renamed = $this->bulk([2]);
    $this->db->exec("UPDATE graph_templates SET name = 'Renamed' WHERE id = 2");
    $before = $this->state();
    expect($this->outcome($this->worker(9, 'delete', $renamed)))->toBe([1, 'conflict']);
    expect($this->state())->toBe($before);
});

test('a failure while deleting leaves everything in place', function (): void {
    $before = $this->state();
    // The template's graph row fails to go after the template row went.
    $this->db->exec("CREATE TRIGGER fail_detach BEFORE DELETE ON graph_templates_graph FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'injected'");
    [$status, $answer] = $this->worker(9, 'delete', $this->bulk([3]));
    expect([$status, $answer['status']])->toBe([1, 'failed']);
    expect($this->state())->toBe($before);
});

test('duplicate copies the template its items and inputs', function (): void {
    $before = $this->state();
    [$status, $answer] = $this->worker(9, 'duplicate', $this->bulk([1]) + ['title_format' => '<template_title> (1)']);
    expect([$status, $answer['result']])->toBe([0, ['ids' => [4]]], json_encode($answer, JSON_THROW_ON_ERROR));
    $tables = $this->state();

    expect($this->row($tables, 'graph_templates', '4')['name'])->toBe('Traffic (1)');
    self::assertNotSame($this->row($tables, 'graph_templates', '1')['hash'], $this->row($tables, 'graph_templates', '4')['hash']);
    $copy = $this->row($tables, 'graph_templates_graph', '13');
    $original = $this->row($tables, 'graph_templates_graph', '1');
    expect([$copy['local_graph_id'], $copy['graph_template_id']])->toBe(['0', '4']);
    expect(array_diff_key($copy, ['id' => 1, 'graph_template_id' => 1, 'title_cache' => 1]))->toBe(array_diff_key($original, ['id' => 1, 'graph_template_id' => 1, 'title_cache' => 1]));
    // Both items are copied in sequence and the item input is copied with its definitions pointing at the copies.
    $items = array_values(array_filter($tables['graph_templates_item'], static fn(array $row): bool => $row['graph_template_id'] === '4'));
    expect(array_map(static fn(array $row): array => [$row['text_format'], $row['sequence']], $items))->toBe([['In', '1'], ['Out', '2']]);
    $input = array_values(array_filter($tables['graph_template_input'], static fn(array $row): bool => $row['graph_template_id'] === '4'));
    expect([$input[0]['name'], $input[0]['column_name']])->toBe(['Color', 'color_id']);
    expect(array_column(array_filter($tables['graph_template_input_defs'], static fn(array $row): bool => $row['graph_template_input_id'] === $input[0]['id']), 'graph_template_item_id'))->toBe(array_column($items, 'id'));
    // The data query graphs of the template are copied under the new name, with their rrd and substitution rows.
    expect(array_column(array_filter($tables['snmp_query_graph'], static fn(array $row): bool => $row['graph_template_id'] === '4'), 'name'))->toBe(['Traffic (1)']);
    expect(array_filter($tables['snmp_query_graph_rrd'], static fn(array $row): bool => $row['snmp_query_graph_id'] === '3'))->toHaveCount(1);
    expect(array_column(array_filter($tables['snmp_query_graph_rrd_sv'], static fn(array $row): bool => $row['snmp_query_graph_id'] === '3'), 'text'))->toBe(['a']);
    expect(array_column(array_filter($tables['snmp_query_graph_sv'], static fn(array $row): bool => $row['snmp_query_graph_id'] === '3'), 'text'))->toBe(['a']);
    // Items and inputs get hashes of their own.
    foreach ([...$items, ...$input] as $copied) {
        self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $copied['hash']);
    }
    // The original, its graphs and its device template link stay as they were.
    foreach (['graph_local', 'host_template_graph'] as $table) {
        expect($tables[$table])->toBe($before[$table], $table);
    }
    expect($this->row($tables, 'graph_templates_graph', '10'))->toBe($this->row($before, 'graph_templates_graph', '10'));
});

test('duplicate trims the title format as the names are checked against it', function (): void {
    [$status, $answer] = $this->worker(9, 'duplicate', $this->bulk([1]) + ['title_format' => "  Copy of <template_title>\t"]);
    expect([$status, $answer['result']])->toBe([0, ['ids' => [4]]], json_encode($answer, JSON_THROW_ON_ERROR));
    expect($this->row($this->state(), 'graph_templates', '4')['name'])->toBe('Copy of Traffic');
});

test('duplicate of several templates keeps their flags and the title format', function (): void {
    [$status, $answer] = $this->worker(9, 'duplicate', $this->bulk([1, 2]) + ['title_format' => 'Copy of <template_title>']);
    expect([$status, $answer['result']])->toBe([0, ['ids' => [4, 5]]], json_encode($answer, JSON_THROW_ON_ERROR));
    $templates = array_slice($this->state()['graph_templates'], 3);
    expect(array_column($templates, 'name'))->toBe(['Copy of Traffic', 'Copy of Errors']);
    expect(array_column($templates, 'multiple'))->toBe(['', 'on']);
});

test('duplicate refuses a format that makes no valid name before any write', function (): void {
    $before = $this->state();
    foreach (['' => 'Enter a value.', "two\nlines" => 'Enter single-line text.', str_repeat('x', 256) => 'Enter single-line text.'] as $format => $message) {
        $answer = $this->worker(9, 'duplicate', $this->bulk([1]) + ['title_format' => $format]);
        expect([$answer[0], $answer[1]['status'], $answer[1]['result']['field'], $answer[1]['result']['message']])->toBe([1, 'invalid', 'title_format', $message], substr((string) $format, 0, 20));
    }
    // A name that would not fit its column refuses the whole selection.
    $this->db->exec("UPDATE graph_templates SET name = '" . str_repeat('n', 100) . "' WHERE id = 1");
    $before = $this->state();
    $answer = $this->worker(9, 'duplicate', $this->bulk([1, 2]) + ['title_format' => str_repeat('y', 200) . '<template_title>']);
    expect([$answer[0], $answer[1]['status'], $answer[1]['result']['field'], $answer[1]['result']['parameters']])->toBe([1, 'invalid', 'title_format', ['%count%' => '255']]);
    expect($this->outcome($this->worker(9, 'duplicate', $this->bulk([1]))))->toBe([1, 'invalid']);
    expect($this->outcome($this->worker(9, 'duplicate', $this->bulk([1]) + ['title_format' => 5])))->toBe([1, 'invalid']);
    expect($this->outcome($this->worker(9, 'duplicate', ['revisions' => [1 => str_repeat('a', 64)], 'title_format' => 'x'])))->toBe([1, 'conflict']);
    // A format that is not one line is refused before the revisions are compared.
    expect($this->outcome($this->worker(9, 'duplicate', ['revisions' => [1 => str_repeat('a', 64)], 'title_format' => "a\nb"])))->toBe([1, 'invalid']);
    expect($this->state())->toBe($before);
});

test('change settings rewrites the template row and every graph row of the template', function (): void {
    [$status, $answer] = $this->worker(9, 'resize', $this->bulk([1]) + ['resize' => ['width' => 640, 'height' => 200, 'image_format' => 3]]);
    expect($status)->toBe(0, json_encode($answer, JSON_THROW_ON_ERROR));
    $tables = $this->state();
    // The template's own row is resized with its graphs; another template's rows are not.
    foreach (['1', '10', '11'] as $row) {
        $graph = $this->row($tables, 'graph_templates_graph', $row);
        expect([$graph['width'], $graph['height'], $graph['image_format_id']])->toBe(['640', '200', '3'], 'row ' . $row);
    }
    foreach (['2', '3', '12'] as $row) {
        expect($this->row($tables, 'graph_templates_graph', $row))->toBe($this->row($this->seeded, 'graph_templates_graph', $row), 'row ' . $row);
    }
});

test('change settings refuses a size or format the columns cannot hold before any write', function (): void {
    $before = $this->state();
    foreach ([[['width' => 0, 'height' => 100, 'image_format' => 1], 'graph_width'], [['width' => 100, 'height' => 8388608, 'image_format' => 1], 'graph_height'], [['width' => 100, 'height' => 100, 'image_format' => 256], 'image_format_id'],
        [['width' => 100, 'height' => 100, 'image_format' => 2], 'image_format_id']] as [$resize, $field]) {
        $answer = $this->worker(9, 'resize', $this->bulk([1]) + ['resize' => $resize]);
        expect([$answer[0], $answer[1]['status'], $answer[1]['result']['field']])->toBe([1, 'invalid', $field], json_encode($resize));
    }
    foreach ([[], ['width' => 1, 'height' => 1], ['width' => '5', 'height' => 5, 'image_format' => 1], ['width' => 5, 'height' => 5, 'image_format' => 1, 'extra' => 1]] as $resize) {
        expect($this->outcome($this->worker(9, 'resize', $this->bulk([1]) + ['resize' => $resize])))->toBe([1, 'invalid'], json_encode($resize));
    }
    expect($this->state())->toBe($before);
});

test('a resize that the database does not store as given leaves everything in place', function (): void {
    $before = $this->state();
    // A trigger that keeps the old width stands for any coercion the read-back must catch.
    $this->db->exec('CREATE TRIGGER keep_width BEFORE UPDATE ON graph_templates_graph FOR EACH ROW SET NEW.width = OLD.width');
    $answer = $this->worker(9, 'resize', $this->bulk([1]) + ['resize' => ['width' => 640, 'height' => 200, 'image_format' => 3]]);
    expect([$answer[0], $answer[1]['status']])->toBe([1, 'failed']);
    expect($this->state())->toBe($before);
});

test('full sync rebuilds the graphs from the template', function (): void {
    [$status, $answer] = $this->worker(9, 'sync', $this->bulk([1]) + ['quick' => false]);
    expect([$status, $answer['result']['templates']])->toBe([0, [['id' => 1, 'name' => 'Traffic', 'repairs' => 0]]], json_encode($answer, JSON_THROW_ON_ERROR));
    $tables = $this->state();
    // Fields the template does not leave to the graph are reset to the template's values, the others stay.
    foreach (['10', '11'] as $graph) {
        $row = $this->row($tables, 'graph_templates_graph', $graph);
        expect([$row['title'], $row['height'], $row['width'], $row['vertical_label']])->toBe(['Traffic', '120', '500', 'own'], 'graph ' . $graph);
    }
    // The graph items keep their data source and their template link.
    expect(array_column(array_filter($tables['graph_templates_item'], static fn(array $row): bool => $row['local_graph_id'] === '10' || $row['local_graph_id'] === '11'), 'task_item_id'))->toBe(['101', '102', '201', '202']);
});

test('full sync adds an item the graph lacks', function (): void {
    $this->db->exec('DELETE FROM graph_templates_item WHERE id = 22');
    [$status] = $this->worker(9, 'sync', $this->bulk([1]) + ['quick' => false]);
    expect($status)->toBe(0);
    // Graph 11 gets its second item back from the template, in the template's sequence, and keeps its first item.
    $items = array_values(array_filter($this->state()['graph_templates_item'], static fn(array $row): bool => $row['local_graph_id'] === '11'));
    expect(array_map(static fn(array $row): array => [$row['id'] === '21' ? '21' : '', $row['local_graph_template_item_id'], $row['sequence']], $items))->toBe([['21', '5', '1'], ['', '9', '2']]);
});

test('quick sync repairs only graphs whose item count differs', function (): void {
    // Graph 13 carries an item no template item stands behind, so it has three items against the template's two.
    $this->db->exec("INSERT INTO graph_local (id, graph_template_id, host_id, snmp_query_id, snmp_index) VALUES (13, 1, 0, 0, '');
        INSERT INTO graph_templates_graph (id, local_graph_template_graph_id, local_graph_id, graph_template_id, title, title_cache) VALUES (13, 1, 13, 1, 'Short', 'Short');
        INSERT INTO graph_templates_item (id, hash, local_graph_id, graph_template_id, local_graph_template_item_id, task_item_id, color_id, alpha, graph_type_id, consolidation_function_id, text_format, sequence) VALUES
            (41, '', 13, 1, 5, 101, 1, 'FF', 4, 1, 'In', 1), (42, '', 13, 1, 9, 102, 2, 'FF', 4, 1, 'Out', 2), (43, '', 13, 1, 99, 103, 3, 'FF', 4, 1, 'Stray', 3)");
    $before = $this->state();
    [$status, $answer] = $this->worker(9, 'sync', $this->bulk([1]) + ['quick' => true]);
    expect([$status, $answer['result']['templates']])->toBe([0, [['id' => 1, 'name' => 'Traffic', 'repairs' => 1]]], json_encode($answer, JSON_THROW_ON_ERROR));
    $tables = $this->state();
    expect(array_column(array_filter($tables['graph_templates_item'], static fn(array $row): bool => $row['local_graph_id'] === '13'), 'id'))->toBe(['41', '42']);
    // Graphs with the template's item count are not touched.
    foreach (['10', '11'] as $graph) {
        expect($this->row($tables, 'graph_templates_graph', $graph))->toBe($this->row($before, 'graph_templates_graph', $graph));
    }
});

test('a sync of several templates reports each template by its own repairs', function (): void {
    // The page kept the count of the template before; the worker starts each template from none.
    $this->db->exec("INSERT INTO graph_templates_item (id, hash, local_graph_id, graph_template_id, local_graph_template_item_id, task_item_id, color_id, alpha, graph_type_id, consolidation_function_id, text_format, sequence) VALUES
        (43, '', 10, 1, 99, 103, 3, 'FF', 4, 1, 'Stray', 3)");
    [$status, $answer] = $this->worker(9, 'sync', $this->bulk([1, 2]) + ['quick' => true]);
    expect([$status, $answer['result']['templates']])->toBe([0, [['id' => 1, 'name' => 'Traffic', 'repairs' => 1], ['id' => 2, 'name' => 'Errors', 'repairs' => 0]]], json_encode($answer, JSON_THROW_ON_ERROR));
    [, $answer] = $this->worker(9, 'sync', $this->bulk([1, 2]) + ['quick' => false]);
    expect(array_column($answer['result']['templates'], 'repairs'))->toBe([0, 0]);
});

test('a sync refuses a stale selection and a missing mode and writes nothing', function (): void {
    $before = $this->state();
    expect($this->outcome($this->worker(9, 'sync', $this->bulk([1]))))->toBe([1, 'invalid']);
    expect($this->outcome($this->worker(9, 'sync', $this->bulk([1]) + ['quick' => 1])))->toBe([1, 'invalid']);
    expect($this->outcome($this->worker(9, 'sync', ['revisions' => [1 => str_repeat('b', 64)], 'quick' => true])))->toBe([1, 'conflict']);
    expect($this->outcome($this->worker(9, 'sync', ['revisions' => [99 => str_repeat('b', 64)], 'quick' => true])))->toBe([1, 'not_found']);
    expect($this->outcome($this->worker(11, 'sync', $this->bulk([1]) + ['quick' => true])))->toBe([1, 'denied']);
    expect($this->state())->toBe($before);
});

test('a secondary collector refuses every operation', function (): void {
    $before = $this->state();
    foreach (['select' => ['ids' => [1]], 'delete' => ['revisions' => [1 => str_repeat('a', 64)]], 'find' => []] as $action => $payload) {
        [$status, $answer] = $this->worker(9, $action, $payload, '2');
        expect([$status, $answer['status']])->toBe([1, 'failed'], $action);
    }
    expect($this->state())->toBe($before);
});

test('a malformed command is refused before the database is touched', function (): void {
    $nonce = str_repeat('a', 32);
    foreach (['not json', '[]', '{"actor":1,"action":"select","id":0,"nonce":"x","payload":[]}', '{"actor":1,"action":"frobnicate","id":0,"nonce":"' . $nonce . '","payload":[]}', '{"actor":1,"action":"find","id":16777216,"nonce":"' . $nonce . '","payload":[]}',
        '{"actor":1,"action":"select","id":5,"nonce":"' . $nonce . '","payload":[]}', '{"actor":1,"action":"delete","id":1,"nonce":"' . $nonce . '","payload":[]}', '{"actor":1,"action":"select","id":0,"nonce":"' . $nonce . '","payload":[],"extra":1}', str_repeat('x', 70000)] as $input) {
        $process = (new ApplicationWorker(self::$candidate, 'bin/legacy-graph-template-editor.php'))->run($input, ['KADUPUL_NATIVE_WORKER_TEST_SCHEMA' => $this->schema]);
        expect($process->getExitCode())->toBe(1, $input);
        expect(preg_match('/^KADUPUL_GRAPH_TEMPLATE_RESULT=(\{[^\r\n]+\})\n\z/', $process->getOutput(), $match))->toBe(1, $process->getOutput());
        expect(json_decode($match[1], true)['status'])->toBe('invalid', $input);
    }
});
