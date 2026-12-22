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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Runs the unchanged bin/legacy-graph-template-editor.php, with the real include/global.php
 * bootstrap and lib/ code, against a schema loaded from cacti.sql. Every behavior that
 * the old graph_templates.php (characterized before it became a forwarder) wrote, and
 * that the worker keeps is asserted here again, on the same seed, through the worker.
 */
final class GraphTemplateEditorWorkerNativeTest extends TestCase
{
    use NativeWorkerCandidate;
    use UnremovableWorkerBuffer;

    private const array TABLES = [
        'graph_templates' => 'id', 'graph_templates_graph' => 'id', 'graph_templates_item' => 'id', 'graph_local' => 'id', 'graph_template_input' => 'id',
        'graph_template_input_defs' => 'graph_template_input_id, graph_template_item_id', 'snmp_query_graph' => 'id',
        'snmp_query_graph_rrd' => 'snmp_query_graph_id, data_template_id, data_template_rrd_id', 'snmp_query_graph_rrd_sv' => 'id', 'snmp_query_graph_sv' => 'id',
        'host_template_graph' => 'host_template_id, graph_template_id',
    ];
    /** @var array<string, list<array<string, string>>> */
    private array $seeded = [];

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

    public function testFindReportsAnExistingTemplateWithItsFieldsItemsAndInputs(): void
    {
        $this->db->exec("UPDATE graph_templates_graph SET t_height = 'on', upper_limit = '75' WHERE id = 1;
            INSERT INTO data_template_rrd (id, hash, local_data_id, local_data_template_rrd_id, data_template_id, data_source_name) VALUES (401, '', 0, 0, 1, 'third');
            INSERT INTO graph_templates_item (id, hash, local_graph_id, graph_template_id, local_graph_template_item_id, task_item_id, color_id, alpha, graph_type_id, consolidation_function_id, text_format, sequence) VALUES (8, '', 0, 1, 0, 401, 1, '80', 4, 1, 'Third', 3)");
        [$status, $answer] = $this->worker(9, 'find', [], '1', 1);
        self::assertSame(0, $status, json_encode($answer, JSON_THROW_ON_ERROR));
        $result = $answer['result'];
        self::assertSame(['id' => 1, 'name' => 'Traffic', 'multiple' => false, 'test_source' => false], $result['template']);
        self::assertSame([1, $this->revision(1), 2], [$result['graph_template_graph_id'], $result['revision'], $result['graphs']]);
        // The form is the legacy graph configuration definitions with the template's own values: all 30 of them, the title among them.
        $fields = array_column($result['fields'], null, 'name');
        self::assertCount(30, $fields);
        self::assertSame(['Traffic', false], [$fields['title']['value'], $fields['title']['override']]);
        self::assertSame(['120', true, '75'], [$fields['height']['value'], $fields['height']['override'], $fields['upper_limit']['value']]);
        self::assertSame(['bits', true], [$fields['vertical_label']['value'], $fields['vertical_label']['override']]);
        self::assertSame(['drop_array', 'radio', 'checkbox'], [$fields['image_format_id']['method'], $fields['auto_scale_opts']['method'], $fields['slope_mode']['method']]);
        self::assertNotEmpty($fields['image_format_id']['options']);
        self::assertNotSame('', $fields['height']['description']);
        // What the page parses is exactly what the worker answered.
        foreach ($result['fields'] as $field) {
            GraphParameterField::fromArray($field);
        }
        // Only the free-text fields stored in an integer column have a range: mediumint(8) signed. A varchar column, a list and a checkbox have none.
        self::assertSame(['height' => [-8388608, 8388607], 'width' => [-8388608, 8388607], 'base_value' => [-8388608, 8388607]], array_filter(array_column($result['fields'], 'range', 'name')));
        // The items in the order of the old list, each with the names it resolved; an item without a data source has none.
        self::assertSame([5, 9, 8], array_column($result['items'], 'id'));
        self::assertSame(['LINE1', 'In', null, 'FF'], [$result['items'][0]['type'], $result['items'][0]['text_format'], $result['items'][0]['data_source'], $result['items'][0]['alpha']]);
        self::assertSame(['Interface (third)', '80', 3, false], [$result['items'][2]['data_source'], $result['items'][2]['alpha'], $result['items'][2]['sequence'], $result['items'][2]['hard_return']]);
        self::assertSame([['id' => 1, 'name' => 'Color']], $result['inputs']);
        // A missing template is a 404, and both realms are rechecked.
        self::assertSame('not_found', $this->worker(9, 'find', [], '1', 99)[1]['status']);
        self::assertSame('denied', $this->worker(10, 'find', [], '1', 1)[1]['status']);
        self::assertSame('denied', $this->worker(11, 'find', [], '1', 1)[1]['status']);
    }

    public function testFindOffersANewTemplateFromTheDefinitionsDefaults(): void
    {
        [$status, $answer] = $this->worker(9, 'find', [], '1', 0);
        self::assertSame(0, $status, json_encode($answer, JSON_THROW_ON_ERROR));
        $result = $answer['result'];
        self::assertSame([null, 0, '', 0, [], []], [$result['template'], $result['graph_template_graph_id'], $result['revision'], $result['graphs'], $result['items'], $result['inputs']]);
        $fields = array_column($result['fields'], null, 'name');
        self::assertCount(30, $fields);
        self::assertSame([true, false], [$fields['slope_mode']['value'], $fields['slope_mode']['override']]);
    }

    public function testASaveWritesTheTemplateAndPushesItsUntemplatedFieldsToTheGraphs(): void
    {
        $revision = $this->revision(1);
        [$status, $answer] = $this->worker(9, 'save', $this->save(['name' => 'Traffic 2', 'parameters' => $this->parameters(['title' => 'Traffic 2', 'height' => '240', 'upper_limit' => '200', 'width' => ['700', true], 'vertical_label' => 'fresh'])], $revision), '1', 1);
        self::assertSame(0, $status, json_encode($answer, JSON_THROW_ON_ERROR));
        self::assertSame(['id' => 1, 'graphs' => 2], $answer['result']);
        $tables = $this->state();
        self::assertSame('Traffic 2', $this->row($tables, 'graph_templates', '1')['name']);
        $template = $this->row($tables, 'graph_templates_graph', '1');
        self::assertSame(['Traffic 2', '240', '200', 'on', '700', '', 'fresh'], [$template['title'], $template['height'], $template['upper_limit'], $template['t_width'], $template['width'], $template['t_vertical_label'], $template['vertical_label']]);
        // The fields the template does not leave to the graph reach every graph of the template, and the title cache follows the title.
        foreach (['10', '11'] as $graph) {
            $row = $this->row($tables, 'graph_templates_graph', $graph);
            self::assertSame(['Traffic 2', 'Traffic 2', '240', '200', 'fresh'], [$row['title'], $row['title_cache'], $row['height'], $row['upper_limit'], $row['vertical_label']], 'graph ' . $graph);
            // A field the template leaves to the graph keeps the graph's own value.
            self::assertSame('400', $row['width'], 'graph ' . $graph);
        }
        // Another template and its graph are not touched.
        self::assertSame($this->row($this->seeded, 'graph_templates_graph', '12'), $this->row($tables, 'graph_templates_graph', '12'));
        self::assertSame($this->row($this->seeded, 'graph_templates', '2'), $this->row($tables, 'graph_templates', '2'));
    }

    public function testAnUnchangedTitleIsPushedButDoesNotRebuildTheTitleCaches(): void
    {
        [$status, $answer] = $this->worker(9, 'save', $this->save(['parameters' => $this->parameters(['height' => '240'])], $this->revision(1)), '1', 1);
        self::assertSame(0, $status, json_encode($answer, JSON_THROW_ON_ERROR));
        $tables = $this->state();
        foreach (['10', '11'] as $graph) {
            $row = $this->row($tables, 'graph_templates_graph', $graph);
            $was = $this->row($this->seeded, 'graph_templates_graph', $graph);
            // The title column is pushed out, the cache is not rebuilt, and the other fields follow the template.
            self::assertSame(['Traffic', $was['title_cache'], '240', '500'], [$row['title'], $row['title_cache'], $row['height'], $row['width']], 'graph ' . $graph);
        }
    }

    public function testASaveOfATemplateNoGraphUsesWritesOnlyTheTemplate(): void
    {
        $this->db->exec('DELETE FROM graph_local WHERE graph_template_id = 2');
        $before = $this->state();
        [$status, $answer] = $this->worker(9, 'save', $this->save(['name' => 'Errors 2', 'multiple' => true, 'graph_template_graph_id' => 2, 'parameters' => $this->parameters(['title' => 'Errors 2'])], $this->revision(2)), '1', 2);
        self::assertSame([0, ['id' => 2, 'graphs' => 0]], [$status, $answer['result']], json_encode($answer, JSON_THROW_ON_ERROR));
        $tables = $this->state();
        self::assertSame('Errors 2', $this->row($tables, 'graph_templates', '2')['name']);
        self::assertSame('Errors 2', $this->row($tables, 'graph_templates_graph', '2')['title']);
        // Without a graph in graph_local the push-out stops: graph 12 keeps its title.
        self::assertSame($this->row($before, 'graph_templates_graph', '12'), $this->row($tables, 'graph_templates_graph', '12'));
    }

    public function testASaveOfANewTemplateStoresItAndItsGraphParametersAndTouchesNothingElse(): void
    {
        $before = $this->state();
        [$status, $answer] = $this->worker(9, 'save', $this->save(['name' => 'Fresh', 'multiple' => true, 'graph_template_graph_id' => 0, 'parameters' => $this->parameters(['title' => 'Fresh title', 'upper_limit' => '100', 'lower_limit' => '0'])], null), '1', 0);
        self::assertSame(0, $status, json_encode($answer, JSON_THROW_ON_ERROR));
        self::assertSame(['id' => 4, 'graphs' => 0], $answer['result']);
        $tables = $this->state();
        $template = $this->row($tables, 'graph_templates', '4');
        self::assertSame(['Fresh', 'on', ''], [$template['name'], $template['multiple'], $template['test_source']]);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $template['hash']);
        $graph = $this->row($tables, 'graph_templates_graph', '13');
        self::assertSame(['0', '0', '4', 'Fresh title', '120', '500', '100', '1000'], [$graph['local_graph_id'], $graph['local_graph_template_graph_id'], $graph['graph_template_id'], $graph['title'], $graph['height'], $graph['width'], $graph['upper_limit'], $graph['base_value']]);
        // Nothing else changes: a template without graphs has nothing to push out.
        foreach (self::TABLES as $table => $order) {
            self::assertSame($before[$table], array_slice($tables[$table], 0, count($before[$table])), $table);
        }
        self::assertCount(count($before['graph_templates']) + 1, $tables['graph_templates']);
        self::assertCount(count($before['graph_templates_graph']) + 1, $tables['graph_templates_graph']);
    }

    public function testASaveWithAnUntemplatedTitleKeepsEveryGraphTitleAndAcceptsEmptyAndUnknownLimits(): void
    {
        [$status, $answer] = $this->worker(9, 'save', $this->save(['parameters' => $this->parameters(['title' => ['', true], 'upper_limit' => '', 'lower_limit' => 'U'])], $this->revision(1)), '1', 1);
        self::assertSame(0, $status, json_encode($answer, JSON_THROW_ON_ERROR));
        $tables = $this->state();
        $template = $this->row($tables, 'graph_templates_graph', '1');
        self::assertSame(['on', '', '', 'U'], [$template['t_title'], $template['title'], $template['upper_limit'], $template['lower_limit']]);
        // The graphs keep their titles and caches; the other templated fields still reach them.
        foreach (['10', '11'] as $graph) {
            $row = $this->row($tables, 'graph_templates_graph', $graph);
            $was = $this->row($this->seeded, 'graph_templates_graph', $graph);
            self::assertSame([$was['title'], $was['title_cache'], 'U'], [$row['title'], $row['title_cache'], $row['lower_limit']], 'graph ' . $graph);
        }
    }

    public function testAnUnchangedSaveStillPushesTheTemplateOutAsThePageDid(): void
    {
        $this->db->exec("UPDATE graph_templates_graph SET height = 7 WHERE id = 10");
        [$status] = $this->worker(9, 'save', $this->save(['parameters' => $this->parameters([])], $this->revision(1)), '1', 1);
        self::assertSame(0, $status);
        self::assertSame('120', $this->row($this->state(), 'graph_templates_graph', '10')['height']);
    }

    public function testWhatThePageBuildsFromARealFindIsWhatTheWorkerSaves(): void
    {
        [, $answer] = $this->worker(9, 'find', [], '1', 1);
        // The page's own state reads the answer, shows it as a form and turns the unchanged form into the edit it posts.
        $state = GraphTemplateEditorState::fromArray($answer['result']);
        $data = $state->formData();
        $data['parameters']['height'] = ['override' => true, 'value' => '240'];
        $saved = $this->worker(9, 'save', ['settings' => $state->edit($data)->toArray(), 'revision' => $state->revision], '1', 1);
        self::assertSame([0, 'ok', ['id' => 1, 'graphs' => 2]], [$saved[0], $saved[1]['status'], $saved[1]['result']], json_encode($saved[1], JSON_THROW_ON_ERROR));
        self::assertSame(['on', '240'], array_values($this->db->query('SELECT t_height, height FROM graph_templates_graph WHERE id = 1')->fetch(\PDO::FETCH_ASSOC)));
        // The editor opened again shows what it saved, and the unchanged form of that is the same edit.
        [, $again] = $this->worker(9, 'find', [], '1', 1);
        $reopened = GraphTemplateEditorState::fromArray($again['result']);
        self::assertSame(['override' => true, 'value' => '240'], $reopened->formData()['parameters']['height']);
        self::assertSame($state->edit($data)->toArray(), $reopened->edit($reopened->formData())->toArray());
    }

    public function testFindGivesThePageNothingTheCatalogLacks(): void
    {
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
        self::assertSame([], $missing);
    }

    public function testASaveRefusesAGraphTemplateGraphIdThatIsNotTheTemplatesOwnRow(): void
    {
        // graph_templates.php wrote whatever row it was given: a save of template 1 overwrote the parameters of template 2.
        $before = $this->state();
        $revision = $this->revision(1);
        foreach ([2, 10, 99, 0] as $foreign) {
            $answer = $this->worker(9, 'save', $this->save(['graph_template_graph_id' => $foreign, 'parameters' => $this->parameters(['title' => 'Hijacked'])], $revision), '1', 1);
            self::assertSame([1, 'invalid', 'graph_template_graph_id'], [$answer[0], $answer[1]['status'], $answer[1]['result']['field']], 'row ' . $foreign);
        }
        // A new template has no row of its own to write, so any id is foreign to it.
        $answer = $this->worker(9, 'save', $this->save(['name' => 'Fresh', 'graph_template_graph_id' => 2, 'parameters' => $this->parameters(['title' => 'Hijacked'])], null), '1', 0);
        self::assertSame([1, 'invalid', 'graph_template_graph_id'], [$answer[0], $answer[1]['status'], $answer[1]['result']['field']]);
        self::assertSame($before, $this->state());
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

    /** @param array<string, mixed> $override */
    #[DataProvider('refusedForms')]
    public function testARefusedFormWritesNothing(array $override, string $field): void
    {
        $before = $this->state();
        if (isset($override['parameters'])) {
            $override['parameters'] = $this->parameters($override['parameters']);
        }
        $answer = $this->worker(9, 'save', $this->save($override, $this->revision(1)), '1', 1);
        self::assertSame([1, 'invalid', $field], [$answer[0], $answer[1]['status'], $answer[1]['result']['field']]);
        self::assertSame($before, $this->state());
    }

    public function testASaveRefusesWhatTheInstallationDoesNotOfferOrAColumnCannotHoldBeforeAnyWrite(): void
    {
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
            self::assertSame([1, 'invalid', $field, $messageParameters], [$answer[0], $answer[1]['status'], $answer[1]['result']['field'], $answer[1]['result']['parameters']], $name);
        }
        self::assertSame($before, $this->state());
        // The bounds themselves are stored, and a value with leading zeros counts as the number it names.
        $answer = $this->worker(9, 'save', $this->save(['parameters' => $this->parameters(['height' => '8388607', 'width' => '0000000000000000000000050'])], $revision), '1', 1);
        self::assertSame([0, 'ok'], [$answer[0], $answer[1]['status']]);
        self::assertSame(['8388607', '50'], [$this->row($this->state(), 'graph_templates_graph', '1')['height'], $this->row($this->state(), 'graph_templates_graph', '1')['width']]);
    }

    public function testASaveOfAPartialFormWritesNothingInsteadOfClearingTheFieldsItLeavesOut(): void
    {
        $before = $this->state();
        $settings = $this->save([], $this->revision(1));
        unset($settings['settings']['parameters']['vertical_label']);
        $answer = $this->worker(9, 'save', $settings, '1', 1);
        self::assertSame([1, 'invalid', 'vertical_label'], [$answer[0], $answer[1]['status'], $answer[1]['result']['field']]);
        self::assertSame($before, $this->state());
    }

    public function testASaveOfAStaleFormOrAMissingOrForbiddenTemplateWritesNothing(): void
    {
        $revision = $this->revision(1);
        $before = $this->state();
        self::assertSame([1, 'not_found'], $this->outcome($this->worker(9, 'save', $this->save([], $revision), '1', 99)));
        self::assertSame([1, 'conflict'], $this->outcome($this->worker(9, 'save', $this->save([], str_repeat('a', 64)), '1', 1)));
        // An existing template needs the revision of the form.
        self::assertSame([1, 'conflict'], $this->outcome($this->worker(9, 'save', $this->save([], null), '1', 1)));
        // A change by another writer after the form was built makes it stale, whichever row it touched.
        $this->db->exec("UPDATE graph_templates_graph SET vertical_label = 'other' WHERE id = 1");
        self::assertSame([1, 'conflict'], $this->outcome($this->worker(9, 'save', $this->save([], $revision), '1', 1)));
        $this->db->exec("UPDATE graph_templates_graph SET vertical_label = 'bits' WHERE id = 1");
        self::assertSame([1, 'denied'], $this->outcome($this->worker(10, 'save', $this->save([], $revision), '1', 1)));
        self::assertSame([1, 'denied'], $this->outcome($this->worker(11, 'save', $this->save([], $revision), '1', 1)));
        self::assertSame($before, $this->state());
        // Malformed settings never reach a lock.
        foreach ([['name' => 5], ['multiple' => 'on'], ['parameters' => ['title' => 'x']], ['parameters' => ['title' => ['value' => 5, 'override' => false]]], ['extra' => 1]] as $bad) {
            self::assertSame([1, 'invalid'], $this->outcome($this->worker(9, 'save', ['settings' => $bad + $this->save([], null)['settings'], 'revision' => $revision], '1', 1)), json_encode($bad));
        }
        self::assertSame([1, 'invalid'], $this->outcome($this->worker(9, 'save', ['settings' => 'x'], '1', 1)));
        self::assertSame($before, $this->state());
    }

    public function testAFailureWhileSavingLeavesEverythingInPlace(): void
    {
        $before = $this->state();
        // The push-out fails on the first graph after the template and its parameters were written.
        $this->db->exec("CREATE TRIGGER fail_push BEFORE UPDATE ON graph_templates_graph FOR EACH ROW BEGIN IF NEW.local_graph_id = 10 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'injected'; END IF; END");
        $answer = $this->worker(9, 'save', $this->save(['name' => 'Changed', 'parameters' => $this->parameters(['height' => '240'])], $this->revision(1)), '1', 1);
        self::assertSame([1, 'failed'], [$answer[0], $answer[1]['status']]);
        self::assertSame($before, $this->state());
    }

    public function testSelectReportsTheGraphsThatUseEachTemplate(): void
    {
        [$status, $answer] = $this->worker(9, 'select', ['ids' => [3, 1, 2]]);
        self::assertSame(0, $status, json_encode($answer, JSON_THROW_ON_ERROR));
        $templates = $answer['result']['templates'];
        self::assertSame([[1, 'Traffic', 2], [2, 'Errors', 1], [3, 'Spare', 0]], array_map(static fn(array $row): array => [$row['id'], $row['name'], $row['graphs']], $templates));
        self::assertSame($this->selectionRevision(2), $templates[1]['revision']);
        foreach ([[], [1, 1], [0], [1.5], [16777216]] as $ids) {
            self::assertSame([1, 'invalid'], $this->outcome($this->worker(9, 'select', ['ids' => $ids])), json_encode($ids));
        }
        self::assertSame([1, 'not_found'], $this->outcome($this->worker(9, 'select', ['ids' => [1, 99]])));
        self::assertSame('denied', $this->worker(10, 'select', ['ids' => [1]])[1]['status']);
        self::assertSame('denied', $this->worker(11, 'select', ['ids' => [1]])[1]['status']);
    }

    /**
     * Graph template 4 ("Items") holds an area with its legend line (40, 41), a line with its legend line (42, 43) and a
     * comment (44), in that order; graph 20 uses it with a copy of each item. Input 3 names item 40 alone, and input 4
     * names items 40 and 42. The same seed as the old page's characterization in the removed GraphTemplateWriterDatabaseTest.
     */
    private function seedItems(): void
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
    private function itemsRevision(int $template): string
    {
        $answer = $this->worker(9, 'find', [], '1', $template)[1];
        self::assertSame('ok', $answer['status'], json_encode($answer, JSON_THROW_ON_ERROR));
        self::assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $answer['result']['items_revision']);

        return $answer['result']['items_revision'];
    }

    /** @return array{int, array<string, mixed>} */
    private function item(string $action, mixed $item, ?string $revision = null, int $template = 4, int $actor = 9): array
    {
        return $this->worker($actor, $action, ['item' => $item, 'revision' => $revision ?? $this->itemsRevision($template)], '1', $template);
    }

    /** @return array<string, string> the sequence of every item of template 4, by id */
    private function sequences(): array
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

    /** @param array<int, string> $expected */
    #[DataProvider('itemMoves')]
    public function testAnItemMoveDoesWhatTheOldPageDidAndCarriesTheSequenceToEveryGraph(string $action, string $item, array $expected): void
    {
        $this->seedItems();
        [$status, $answer] = $this->item($action, (int) $item);
        self::assertSame([0, 'ok', ['item' => (int) $item]], [$status, $answer['status'], $answer['result']], json_encode($answer, JSON_THROW_ON_ERROR));
        self::assertEquals($expected, $this->sequences());
        // Nothing but the sequence column of this template's items changes.
        $strip = static fn(array $tables): array => array_map(static fn(array $rows): array => array_map(static fn(array $row): array => array_diff_key($row, ['sequence' => true]), $rows), $tables);
        self::assertSame($strip($this->seeded), $strip($this->state()));
    }

    public function testAnItemRemoveDoesWhatTheOldPageDidAndLeavesTheOtherSequencesAlone(): void
    {
        $this->seedItems();
        [$status, $answer] = $this->item('item_remove', 40);
        self::assertSame([0, 'ok', ['item' => 40]], [$status, $answer['status'], $answer['result']], json_encode($answer, JSON_THROW_ON_ERROR));
        $tables = $this->state();
        // The item and its copy in graph 20 are gone; the others keep their sequence, so the gap stays.
        self::assertEquals(['41' => '2', '42' => '3', '43' => '4', '44' => '5', '141' => '2', '142' => '3', '143' => '4', '144' => '5'], $this->sequences());
        // Input 3 named item 40 alone and goes; input 4 names item 42 as well and stays, without 40.
        self::assertSame(['1', '2', '4'], array_column($tables['graph_template_input'], 'id'));
        self::assertSame([['1', '5'], ['1', '9'], ['2', '7'], ['4', '42']], array_map(static fn(array $row): array => [$row['graph_template_input_id'], $row['graph_template_item_id']], $tables['graph_template_input_defs']));
        foreach (['graph_templates', 'graph_templates_graph', 'graph_local', 'snmp_query_graph', 'host_template_graph'] as $table) {
            self::assertSame($this->seeded[$table], $tables[$table], $table);
        }
        // The editor's next read shows the template without the item, under a new revision.
        $items = $this->worker(9, 'find', [], '1', 4)[1]['result']['items'];
        self::assertSame([41, 42, 43, 44], array_column($items, 'id'));
    }

    public function testAnItemOfAnotherTemplateIsRefusedWhoseverRevisionIsGiven(): void
    {
        // The old page removed the item it was given whatever template it was told: with the id of template 1 it deleted
        // item 40's rows and definitions but removed no input.
        $this->seedItems();
        foreach (['item_move_up', 'item_move_down', 'item_remove'] as $action) {
            self::assertSame([1, 'not_found'], $this->outcome($this->item($action, 40, null, 1)), $action);
            // An item that exists nowhere is the same refusal.
            self::assertSame([1, 'not_found'], $this->outcome($this->item($action, 4000, null, 4)), $action);
            // So is a copy in a graph, which is not an item of the template.
            self::assertSame([1, 'not_found'], $this->outcome($this->item($action, 140, null, 4)), $action);
        }
        self::assertSame($this->seeded, $this->state());
    }

    public function testAnItemActionOnAStaleRevisionWritesNothing(): void
    {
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
                self::assertSame([1, 'conflict'], $this->outcome($this->item($action, 40, $revision)), $action . ': ' . $change);
                self::assertSame($changed, $this->state(), $action . ': ' . $change);
            }
            $this->db->exec($undo);
        }
        // Undone, the editor's revision is valid again.
        self::assertSame($this->seeded, $this->state());
        self::assertSame([0, 'ok'], $this->outcome($this->item('item_move_down', 40, $revision)));
    }

    public function testAnItemActionRefusesAMalformedCommandAnAbsentTemplateAndAnActorWithoutBothRealms(): void
    {
        $this->seedItems();
        $revision = $this->itemsRevision(4);
        foreach (['item_move_up', 'item_move_down', 'item_remove'] as $action) {
            foreach ([0, -1, '40', 40.5, null, 4294967296] as $item) {
                self::assertSame([1, 'invalid'], $this->outcome($this->item($action, $item, $revision)), $action . ' ' . json_encode($item));
            }
            foreach ([null, '', 'ABCDEF', str_repeat('A', 64), str_repeat('a', 63), str_repeat('a', 64) . "\n", 7] as $bad) {
                self::assertSame([1, 'invalid'], $this->outcome($this->worker(9, $action, ['item' => 40, 'revision' => $bad], '1', 4)), $action . ' ' . json_encode($bad));
            }
            // A payload without the item, a template of no id, and a template that does not exist.
            self::assertSame([1, 'invalid'], $this->outcome($this->worker(9, $action, ['revision' => $revision], '1', 4)), $action);
            self::assertSame([1, 'invalid'], $this->outcome($this->worker(9, $action, ['item' => 40, 'revision' => $revision], '1', 0)), $action);
            self::assertSame([1, 'not_found'], $this->outcome($this->worker(9, $action, ['item' => 40, 'revision' => $revision], '1', 99)), $action);
            // The console realm and the Graph Templates realm are both rechecked.
            self::assertSame([1, 'denied'], $this->outcome($this->item($action, 40, $revision, 4, 10)), $action);
            self::assertSame([1, 'denied'], $this->outcome($this->item($action, 40, $revision, 4, 11)), $action);
            self::assertSame([1, 'denied'], $this->outcome($this->item($action, 40, $revision, 4, 99)), $action);
        }
        self::assertSame($this->seeded, $this->state());
    }

    public function testAFailureWhileMovingOrRemovingAnItemLeavesEverythingInPlace(): void
    {
        $this->seedItems();
        // A write that fails after earlier ones: the item moves, then the sequence of a graph's copy is refused.
        $this->db->exec("CREATE TRIGGER fail_copy BEFORE UPDATE ON graph_templates_item FOR EACH ROW BEGIN IF NEW.local_graph_id = 20 AND NEW.sequence <> OLD.sequence THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'injected'; END IF; END");
        self::assertSame([1, 'failed'], $this->outcome($this->item('item_move_down', 40)));
        self::assertSame($this->seeded, $this->state());
        $this->db->exec('DROP TRIGGER fail_copy');
        // A removal that fails after the item and its copies are gone.
        $this->db->exec("CREATE TRIGGER fail_defs BEFORE DELETE ON graph_template_input_defs FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'injected'");
        self::assertSame([1, 'failed'], $this->outcome($this->item('item_remove', 40)));
        self::assertSame($this->seeded, $this->state());
    }

    public function testAMoveOrRemovalThatTheDatabaseDidNotKeepIsNotCommitted(): void
    {
        $this->seedItems();
        // A trigger that keeps the old sequence of a graph's copy stands for any coercion the read-back must catch.
        $this->db->exec("CREATE TRIGGER keep_copy BEFORE UPDATE ON graph_templates_item FOR EACH ROW BEGIN IF NEW.local_graph_id = 20 THEN SET NEW.sequence = OLD.sequence; END IF; END");
        self::assertSame([1, 'failed'], $this->outcome($this->item('item_move_down', 40)));
        self::assertSame($this->seeded, $this->state());
        $this->db->exec('DROP TRIGGER keep_copy');
        // A definition that comes back after the item's rows were removed.
        $this->db->exec('CREATE TRIGGER revive AFTER DELETE ON graph_templates_item FOR EACH ROW INSERT INTO graph_template_input_defs (graph_template_input_id, graph_template_item_id) VALUES (4, OLD.id)');
        self::assertSame([1, 'failed'], $this->outcome($this->item('item_remove', 40)));
        self::assertSame($this->seeded, $this->state());
    }

    /** The template data sources an item can name: two of data template 1, "Interface", and one of data template 2, "Collisions". */
    private function seedDataSources(): void
    {
        $this->db->exec("INSERT INTO data_template (id, hash, name) VALUES (2, '89898989898989898989898989898989', 'Collisions');
            INSERT INTO data_template_rrd (id, hash, local_data_id, local_data_template_rrd_id, data_template_id, data_source_name) VALUES
                (401, '', 0, 0, 1, 'traffic_in'), (402, '', 0, 0, 1, 'traffic_out'), (403, '', 0, 0, 2, 'collisions')");
        $this->seeded = $this->state();
    }

    /** @return array<string, mixed> what an open item form shows */
    private function itemForm(int $item, ?int $filter = null, int $template = 1): array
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
    private function saveItem(int $item, array $values, ?string $revision = null, int $template = 1): array
    {
        $settings = GraphTemplateItemEdit::fromArray($values + ['graph_type_id' => 4, 'gprint_id' => 2])->toArray();

        return $this->worker(9, 'item_save', ['item' => $item, 'settings' => $settings, 'revision' => $revision ?? $this->itemsRevision($template)], '1', $template);
    }

    /** @return list<string> "input:item" for every input of template 1 that chooses a data source */
    private function dataSourceInputs(): array
    {
        return $this->db->query("SELECT CONCAT(gti.name, ':', gtid.graph_template_item_id) FROM graph_template_input AS gti
            INNER JOIN graph_template_input_defs AS gtid ON gtid.graph_template_input_id = gti.id
            WHERE gti.graph_template_id = 1 AND gti.column_name = 'task_item_id' ORDER BY gti.id, gtid.graph_template_item_id")->fetchAll(\PDO::FETCH_COLUMN);
    }

    public function testTheItemFormOffersTheChoicesOfTheOldPage(): void
    {
        $this->seedDataSources();
        // A new item of a template whose items name no data source starts with None and lists every one.
        $new = $this->itemForm(0);
        self::assertSame([['id' => 1, 'name' => 'Traffic'], null, 0, 0], [$new['template'], $new['item'], $new['data_template_id'], $new['default_task_item_id']]);
        self::assertSame($this->itemsRevision(1), $new['items_revision']);
        $every = ['0' => 'None', '403' => 'Collisions -  (collisions)', '401' => 'Interface -  (traffic_in)', '402' => 'Interface -  (traffic_out)'];
        self::assertSame($every, $new['choices']['data_sources']);
        self::assertSame(['0' => 'Any', '2' => 'Collisions', '1' => 'Interface'], $new['choices']['data_templates']);
        self::assertSame(['LINE1', 'AREA', 'LEGEND'], [$new['choices']['graph_types'][4], $new['choices']['graph_types'][7], $new['choices']['graph_types'][10]]);
        self::assertSame('AVERAGE', $new['choices']['consolidation_functions'][1]);
        self::assertSame(['None', 'Black (000000)', 'FAFD9E'], [$new['choices']['colors'][0], $new['choices']['colors'][1], $new['choices']['colors'][4]]);
        self::assertSame(['None', 'Turn Bytes into Bits'], [$new['choices']['cdefs'][0], $new['choices']['cdefs'][2]]);
        self::assertSame('None', $new['choices']['vdefs'][0]);
        self::assertSame('100%', $new['choices']['alphas']['FF']);
        self::assertArrayNotHasKey('0', $new['choices']['gprints']);
        self::assertContains('Normal', $new['choices']['gprints']);
        self::assertSame(['', 'left'], array_slice(array_keys($new['choices']['textaligns']), 0, 2));

        // The stored item, with its data source filtered to the data template that the item uses.
        $this->db->exec("UPDATE graph_templates_item SET task_item_id = 402, alpha = '7f', shift = 'on', value = '-3600', hard_return = 'on', dashes = '2,1', dash_offset = '3', line_width = 2.5, graph_type_id = 20, cdef_id = 2, gprint_id = 3 WHERE id = 9");
        $stored = $this->itemForm(9);
        self::assertSame(['id' => 9, 'graph_type_id' => 20, 'task_item_id' => 402, 'color_id' => 2, 'alpha' => '7F', 'consolidation_function_id' => 1, 'cdef_id' => 2, 'vdef_id' => 0,
            'shift' => true, 'value' => '-3600', 'gprint_id' => 3, 'textalign' => '', 'text_format' => 'Out', 'hard_return' => true, 'line_width' => '2.50', 'dashes' => '2,1', 'dash_offset' => '3', 'sequence' => 2], $stored['item']);
        self::assertSame([1, ['0', '401', '402']], [$stored['data_template_id'], array_map(strval(...), array_keys($stored['choices']['data_sources']))]);
        // A new item starts with the data source chosen last, and an item without one lists them all.
        $next = $this->itemForm(0);
        self::assertSame([1, 402], [$next['data_template_id'], $next['default_task_item_id']]);
        self::assertSame([0, 0, $every], [$this->itemForm(5)['data_template_id'], $this->itemForm(5)['item']['task_item_id'], $this->itemForm(5)['choices']['data_sources']]);
        // A chosen filter keeps the item's own data source in the list; a data template that is gone filters nothing.
        self::assertSame([2, ['0', '403', '402']], [$this->itemForm(9, 2)['data_template_id'], array_map(strval(...), array_keys($this->itemForm(9, 2)['choices']['data_sources']))]);
        self::assertSame([0, $every], [$this->itemForm(9, 999)['data_template_id'], $this->itemForm(9, 999)['choices']['data_sources']]);

        foreach (['a missing template' => [99, ['item' => 0], 'not_found'], 'a missing item' => [1, ['item' => 999], 'not_found'], 'an item of another template' => [1, ['item' => 7], 'not_found'],
            "a graph's own item" => [1, ['item' => 11], 'not_found'], 'no item' => [1, [], 'invalid'], 'a malformed filter' => [1, ['item' => 5, 'data_template_id' => '1'], 'invalid']] as $case => [$template, $payload, $status]) {
            self::assertSame([1, $status], $this->outcome($this->worker(9, 'item_find', $payload, '1', $template)), $case);
        }
    }

    public function testANewItemIsAddedToTheTemplateItsGraphsAndTheInputOfItsDataSource(): void
    {
        $this->seedDataSources();
        [$status, $answer] = $this->saveItem(0, ['task_item_id' => 401, 'color_id' => 9, 'alpha' => '', 'text_format' => 'New', 'line_width' => '9', 'hard_return' => true]);
        self::assertSame([0, ['item' => 32]], [$status, $answer['result']], json_encode($answer, JSON_THROW_ON_ERROR));
        $tables = $this->state();
        $item = $this->row($tables, 'graph_templates_item', '32');
        self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $item['hash']);
        self::assertSame(['0', '1', '0', '401', '9', 'FF', '4', '1.00', '2', 'New', 'on', '3'], [$item['local_graph_id'], $item['graph_template_id'], $item['local_graph_template_item_id'], $item['task_item_id'], $item['color_id'],
            $item['alpha'], $item['graph_type_id'], $item['line_width'], $item['gprint_id'], $item['text_format'], $item['hard_return'], $item['sequence']]);
        // Each graph of the template receives the item, drawn from its own data source of the same name.
        $copies = array_values(array_filter($tables['graph_templates_item'], static fn(array $row): bool => $row['local_graph_template_item_id'] === '32'));
        self::assertSame([['10', '101', 'New', '3'], ['11', '201', 'New', '3']], array_map(static fn(array $row): array => [$row['local_graph_id'], $row['task_item_id'], $row['text_format'], $row['sequence']], $copies));
        // The data source had no input, so one is made for it; a second item with the same data source joins it.
        self::assertSame(['Data Source [traffic_in]:32'], $this->dataSourceInputs());
        self::assertSame(['1', '2'], array_column($this->seeded['graph_template_input'], 'id'));
        [$status, $answer] = $this->saveItem(0, ['graph_type_id' => 9, 'task_item_id' => 401, 'text_format' => 'Last']);
        self::assertSame(0, $status, json_encode($answer, JSON_THROW_ON_ERROR));
        $second = $answer['result']['item'];
        self::assertSame(['Data Source [traffic_in]:32', 'Data Source [traffic_in]:' . $second], $this->dataSourceInputs());
        self::assertSame(['0.00', '4'], [$this->row($this->state(), 'graph_templates_item', (string) $second)['line_width'], $this->row($this->state(), 'graph_templates_item', (string) $second)['sequence']]);
        // Nothing of another template or graph is touched.
        self::assertSame($this->row($this->seeded, 'graph_templates_item', '31'), $this->row($this->state(), 'graph_templates_item', '31'));
    }

    public function testALineIsAsWideAsItsTypeSaysWhateverWidthIsPosted(): void
    {
        $widths = [];
        foreach ([4, 5, 6, 7, 20] as $type) {
            [$status, $answer] = $this->saveItem(5, ['graph_type_id' => $type, 'line_width' => '4.50']);
            self::assertSame(0, $status, json_encode($answer, JSON_THROW_ON_ERROR));
            // The item of the template, and its copies on both graphs.
            $widths[$type] = array_map(fn(string $item): string => $this->row($this->state(), 'graph_templates_item', $item)['line_width'], ['5', '11', '21']);
        }
        self::assertSame(array_map(static fn(string $width): array => [$width, $width, $width], [4 => '1.00', 5 => '2.00', 6 => '3.00', 7 => '0.00', 20 => '4.50']), $widths);
    }

    public function testAnAnswerThatCannotBeSeparatedFromOtherOutputIsNoSuccess(): void
    {
        [$status, $answer] = self::withUnremovableBuffer(fn(): array => $this->worker(9, 'find', [], '1', 1));
        self::assertSame([1, 'failed', []], [$status, $answer['status'], $answer['result']]);
    }

    public function testALegendIsSavedAsOneItemForEachOfItsLines(): void
    {
        $this->seedDataSources();
        [$status, $answer] = $this->saveItem(9, ['graph_type_id' => 10, 'task_item_id' => 402, 'color_id' => 9, 'text_format' => 'ignored']);
        self::assertSame([0, ['item' => 9]], [$status, $answer['result']], json_encode($answer, JSON_THROW_ON_ERROR));
        $lines = array_values(array_filter($this->state()['graph_templates_item'], static fn(array $row): bool => $row['graph_template_id'] === '1' && $row['local_graph_id'] === '0' && $row['id'] !== '5'));
        self::assertSame([['9', '4', 'Cur:', '', '2'], ['1', 'Avg:', '', '3'], ['3', 'Max:', 'on', '4']], [
            ['9', $lines[0]['consolidation_function_id'], $lines[0]['text_format'], $lines[0]['hard_return'], $lines[0]['sequence']],
            ...array_map(static fn(array $row): array => [$row['consolidation_function_id'], $row['text_format'], $row['hard_return'], $row['sequence']], array_slice($lines, 1)),
        ]);
        self::assertSame([['9', '0', '402'], ['9', '0', '402'], ['9', '0', '402']], array_map(static fn(array $row): array => [$row['graph_type_id'], $row['color_id'], $row['task_item_id']], $lines));
        self::assertSame(array_map(static fn(array $row): string => 'Data Source [traffic_out]:' . $row['id'], $lines), $this->dataSourceInputs());
    }

    public function testAnEditedItemReachesItsGraphsAndMovesBetweenTheInputsOfTheDataSources(): void
    {
        $this->seedDataSources();
        // The data source of item 5 is chosen, then kept, then replaced by that of item 9, then removed.
        self::assertSame(0, $this->saveItem(9, ['task_item_id' => 402])[0]);
        self::assertSame(0, $this->saveItem(5, ['task_item_id' => 401])[0]);
        self::assertSame(['Data Source [traffic_out]:9', 'Data Source [traffic_in]:5'], $this->dataSourceInputs());

        [$status, $answer] = $this->saveItem(5, ['graph_type_id' => 20, 'task_item_id' => 401, 'color_id' => 9, 'alpha' => '7f', 'line_width' => '2,5', 'cdef_id' => 2, 'text_format' => 'Both', 'textalign' => 'left', 'value' => 'x', 'dashes' => '4', 'dash_offset' => '1']);
        self::assertSame([0, ['item' => 5]], [$status, $answer['result']], json_encode($answer, JSON_THROW_ON_ERROR));
        $tables = $this->state();
        foreach (['5' => '401', '11' => '101', '21' => '201'] as $id => $dataSource) {
            $row = $this->row($tables, 'graph_templates_item', (string) $id);
            self::assertSame([$dataSource, '20', '9', '7F', '2.50', '2', 'Both', 'left', 'x', '4', '1', '1'], [$row['task_item_id'], $row['graph_type_id'], $row['color_id'], $row['alpha'], $row['line_width'], $row['cdef_id'],
                $row['text_format'], $row['textalign'], $row['value'], $row['dashes'], $row['dash_offset'], $row['sequence']], 'item ' . $id);
        }

        self::assertSame(0, $this->saveItem(5, ['task_item_id' => 402])[0]);
        self::assertSame(['Data Source [traffic_out]:5', 'Data Source [traffic_out]:9'], $this->dataSourceInputs());
        // The graph's copy follows the other items of the input that the item joined.
        self::assertSame(['102', '202'], [$this->row($this->state(), 'graph_templates_item', '11')['task_item_id'], $this->row($this->state(), 'graph_templates_item', '21')['task_item_id']]);

        $this->db->exec('INSERT INTO graph_template_input_defs (graph_template_input_id, graph_template_item_id) VALUES (1, 5)');
        self::assertSame(0, $this->saveItem(5, ['task_item_id' => 0])[0]);
        self::assertSame(['Data Source [traffic_out]:9'], $this->dataSourceInputs());
        self::assertSame('0', $this->row($this->state(), 'graph_templates_item', '5')['task_item_id']);
        // An input that does not choose the data source keeps the item.
        self::assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM graph_template_input_defs WHERE graph_template_input_id = 1 AND graph_template_item_id = 5')->fetchColumn());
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

    #[DataProvider('brokenLegends')]
    public function testALegendIsSavedWithAllItsLinesOrNotAtAll(int $item, string $failure): void
    {
        $this->seedDataSources();
        $this->db->exec($failure);
        self::assertSame([1, 'failed'], $this->outcome($this->saveItem($item, ['graph_type_id' => 10, 'task_item_id' => 402])));
        self::assertSame($this->seeded, $this->state());
    }

    public function testARefusedItemWritesNothing(): void
    {
        $this->seedDataSources();
        foreach (['graph_type_id' => 99, 'alpha' => '01', 'consolidation_function_id' => 200, 'textalign' => 'middle', 'task_item_id' => 101, 'color_id' => 9999, 'cdef_id' => 9999, 'vdef_id' => 9999, 'gprint_id' => 9999] as $field => $value) {
            [$status, $answer] = $this->saveItem(5, [$field => $value]);
            self::assertSame([1, 'invalid', $field], [$status, $answer['status'], $answer['result']['field'] ?? null], $field);
        }
        self::assertSame([1, 'invalid'], $this->outcome($this->worker(9, 'item_save', ['item' => 5, 'settings' => 'text', 'revision' => $this->itemsRevision(1)], '1', 1)), 'malformed');
        self::assertSame([1, 'conflict'], $this->outcome($this->saveItem(5, [], str_repeat('0', 64))), 'stale');
        self::assertSame([1, 'not_found'], $this->outcome($this->saveItem(7, [])), 'an item of another template');
        self::assertSame([1, 'not_found'], $this->outcome($this->saveItem(0, [], str_repeat('0', 64), 99)), 'a missing template');
        // A trigger that stores the item elsewhere stands for a write that the database did not keep.
        $this->db->exec('CREATE TRIGGER astray BEFORE INSERT ON graph_templates_item FOR EACH ROW SET NEW.graph_template_id = 3');
        self::assertSame([1, 'failed'], $this->outcome($this->saveItem(0, [])), 'unconfirmed');
        self::assertSame($this->seeded, $this->state());
    }

    /** Detaches the graphs of templates, with the statements the old Delete ran, so that the templates are unused when the selection is built. */
    private function detachGraphsOf(string $ids): void
    {
        foreach (['UPDATE graph_templates_graph SET local_graph_template_graph_id = 0, graph_template_id = 0', 'UPDATE graph_templates_item SET local_graph_template_item_id = 0, graph_template_id = 0', 'UPDATE graph_local SET graph_template_id = 0'] as $statement) {
            $this->db->exec($statement . ' WHERE graph_template_id IN (' . $ids . ') AND ' . (str_contains($statement, 'graph_local') ? '1 = 1' : 'local_graph_id > 0'));
        }
    }

    public function testDeleteRemovesAnUnusedTemplateWithItsChildren(): void
    {
        $this->detachGraphsOf('1');
        $before = $this->state();
        [$status, $answer] = $this->worker(9, 'delete', $this->bulk([1]));
        self::assertSame(0, $status, json_encode($answer, JSON_THROW_ON_ERROR));
        $tables = $this->state();

        self::assertSame(['2', '3'], array_column($tables['graph_templates'], 'id'));
        // The template's own rows go; the graphs, already individual, stay.
        self::assertSame(['2', '3', '10', '11', '12'], array_column($tables['graph_templates_graph'], 'id'));
        foreach (['10', '11'] as $graph) {
            $row = $this->row($tables, 'graph_templates_graph', $graph);
            self::assertSame(['0', '0'], [$row['graph_template_id'], $row['local_graph_template_graph_id']], 'graph ' . $graph);
            self::assertSame(array_diff_key($this->row($before, 'graph_templates_graph', $graph), ['graph_template_id' => 1, 'local_graph_template_graph_id' => 1]), array_diff_key($row, ['graph_template_id' => 1, 'local_graph_template_graph_id' => 1]));
        }
        self::assertSame(['7', '11', '12', '21', '22', '31'], array_column($tables['graph_templates_item'], 'id'));
        foreach (['11', '12', '21', '22'] as $item) {
            $row = $this->row($tables, 'graph_templates_item', $item);
            self::assertSame(['0', '0'], [$row['graph_template_id'], $row['local_graph_template_item_id']], 'item ' . $item);
        }
        self::assertSame(['0', '0', '2'], array_column($tables['graph_local'], 'graph_template_id'));
        self::assertSame(['2'], array_column($tables['graph_template_input'], 'id'));
        self::assertSame([['2', '7']], array_map(static fn(array $row): array => array_values($row), $tables['graph_template_input_defs']));
        self::assertSame(['2'], array_column($tables['snmp_query_graph'], 'id'));
        self::assertSame(['2'], array_column($tables['snmp_query_graph_rrd'], 'snmp_query_graph_id'));
        self::assertSame(['2'], array_column($tables['snmp_query_graph_rrd_sv'], 'snmp_query_graph_id'));
        self::assertSame(['2'], array_column($tables['snmp_query_graph_sv'], 'snmp_query_graph_id'));
        self::assertSame([['1', '2']], array_map(static fn(array $row): array => array_values($row), $tables['host_template_graph']));
        // The other templates and their graph are untouched.
        self::assertSame($this->row($before, 'graph_templates_graph', '12'), $this->row($tables, 'graph_templates_graph', '12'));
        self::assertSame($this->row($before, 'graph_templates_graph', '3'), $this->row($tables, 'graph_templates_graph', '3'));
    }

    public function testDeleteOfSeveralUnusedTemplatesRemovesEachOne(): void
    {
        $this->detachGraphsOf('1, 2');
        [$status] = $this->worker(9, 'delete', $this->bulk([1, 2, 3]));
        self::assertSame(0, $status);
        $tables = $this->state();
        self::assertSame([], $tables['graph_templates']);
        self::assertSame(['10', '11', '12'], array_column($tables['graph_templates_graph'], 'id'));
        self::assertSame(['0', '0', '0'], array_column($tables['graph_local'], 'graph_template_id'));
        self::assertSame([], $tables['host_template_graph']);
        self::assertSame([], $tables['graph_template_input']);
        self::assertSame([], $tables['snmp_query_graph']);
    }

    public function testDeleteRefusesATemplateAGraphUsesAndWritesNothing(): void
    {
        $before = $this->state();
        $message = 'Graph Templates that are in use cannot be Deleted.  In use is defined as being referenced by a Graph.';
        // A used template, a used one among unused ones and every used one: the whole selection is refused with the revisions current.
        foreach ([[1], [3, 1], [1, 2, 3]] as $ids) {
            [$status, $answer] = $this->worker(9, 'delete', $this->bulk($ids));
            self::assertSame([1, 'invalid', $message], [$status, $answer['status'], $answer['result']['message'] ?? null], json_encode($ids));
            self::assertSame($before, $this->state(), json_encode($ids));
        }
        // The same templates are deleted once no graph uses them: template 3 has none.
        [$status] = $this->worker(9, 'delete', $this->bulk([3]));
        self::assertSame(0, $status);
        self::assertSame(['1', '2'], array_column($this->state()['graph_templates'], 'id'));
        // A graph created after the confirmation is a stale selection, not a deleted template.
        $counted = $this->bulk([2]);
        $this->db->exec("UPDATE graph_local SET graph_template_id = 0 WHERE graph_template_id = 2");
        [$status] = $this->worker(9, 'delete', $counted);
        self::assertSame(1, $status);
        self::assertContains('2', array_column($this->state()['graph_templates'], 'id'));
    }

    public function testDeleteRefusesAStaleOrUnknownOrMalformedSelectionAndWritesNothing(): void
    {
        $stale = $this->bulk([1, 2]);
        $stale['revisions'][2] = str_repeat('a', 64);
        // A graph created from the template after the confirmation changes what the page showed.
        $counted = $this->bulk([3]);
        $this->db->exec("INSERT INTO graph_local (id, graph_template_id, host_id, snmp_query_id, snmp_index) VALUES (13, 3, 0, 0, '')");
        $before = $this->state();
        self::assertSame([1, 'conflict'], $this->outcome($this->worker(9, 'delete', $stale)));
        self::assertSame([1, 'conflict'], $this->outcome($this->worker(9, 'delete', $counted)));
        self::assertSame([1, 'not_found'], $this->outcome($this->worker(9, 'delete', ['revisions' => [99 => str_repeat('a', 64)]])));
        self::assertSame([1, 'denied'], $this->outcome($this->worker(10, 'delete', $this->bulk([1]))));
        self::assertSame([1, 'denied'], $this->outcome($this->worker(11, 'delete', $this->bulk([1]))));
        $good = str_repeat('a', 64);
        foreach (['none' => ['revisions' => []], 'not a list of ids' => ['revisions' => ['a' => $good]], 'short revision' => ['revisions' => [1 => 'abc']], 'revision not a string' => ['revisions' => [1 => 5]],
            'zero id' => ['revisions' => [0 => $good]], 'beyond the column' => ['revisions' => [16777216 => $good]], 'too many' => ['revisions' => array_fill_keys(range(1, 101), $good)], 'no revisions' => []] as $name => $payload) {
            self::assertSame([1, 'invalid'], $this->outcome($this->worker(9, 'delete', $payload)), $name);
        }
        self::assertSame($before, $this->state());
        // A rename after the confirmation is a change too.
        $renamed = $this->bulk([2]);
        $this->db->exec("UPDATE graph_templates SET name = 'Renamed' WHERE id = 2");
        $before = $this->state();
        self::assertSame([1, 'conflict'], $this->outcome($this->worker(9, 'delete', $renamed)));
        self::assertSame($before, $this->state());
    }

    public function testAFailureWhileDeletingLeavesEverythingInPlace(): void
    {
        $before = $this->state();
        // The template's graph row fails to go after the template row went.
        $this->db->exec("CREATE TRIGGER fail_detach BEFORE DELETE ON graph_templates_graph FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'injected'");
        [$status, $answer] = $this->worker(9, 'delete', $this->bulk([3]));
        self::assertSame([1, 'failed'], [$status, $answer['status']]);
        self::assertSame($before, $this->state());
    }

    public function testDuplicateCopiesTheTemplateItsItemsAndInputs(): void
    {
        $before = $this->state();
        [$status, $answer] = $this->worker(9, 'duplicate', $this->bulk([1]) + ['title_format' => '<template_title> (1)']);
        self::assertSame([0, ['ids' => [4]]], [$status, $answer['result']], json_encode($answer, JSON_THROW_ON_ERROR));
        $tables = $this->state();

        self::assertSame('Traffic (1)', $this->row($tables, 'graph_templates', '4')['name']);
        self::assertNotSame($this->row($tables, 'graph_templates', '1')['hash'], $this->row($tables, 'graph_templates', '4')['hash']);
        $copy = $this->row($tables, 'graph_templates_graph', '13');
        $original = $this->row($tables, 'graph_templates_graph', '1');
        self::assertSame(['0', '4'], [$copy['local_graph_id'], $copy['graph_template_id']]);
        self::assertSame(array_diff_key($original, ['id' => 1, 'graph_template_id' => 1, 'title_cache' => 1]), array_diff_key($copy, ['id' => 1, 'graph_template_id' => 1, 'title_cache' => 1]));
        // Both items are copied in sequence and the item input is copied with its definitions pointing at the copies.
        $items = array_values(array_filter($tables['graph_templates_item'], static fn(array $row): bool => $row['graph_template_id'] === '4'));
        self::assertSame([['In', '1'], ['Out', '2']], array_map(static fn(array $row): array => [$row['text_format'], $row['sequence']], $items));
        $input = array_values(array_filter($tables['graph_template_input'], static fn(array $row): bool => $row['graph_template_id'] === '4'));
        self::assertSame(['Color', 'color_id'], [$input[0]['name'], $input[0]['column_name']]);
        self::assertSame(array_column($items, 'id'), array_column(array_filter($tables['graph_template_input_defs'], static fn(array $row): bool => $row['graph_template_input_id'] === $input[0]['id']), 'graph_template_item_id'));
        // The data query graphs of the template are copied under the new name, with their rrd and substitution rows.
        self::assertSame(['Traffic (1)'], array_column(array_filter($tables['snmp_query_graph'], static fn(array $row): bool => $row['graph_template_id'] === '4'), 'name'));
        self::assertCount(1, array_filter($tables['snmp_query_graph_rrd'], static fn(array $row): bool => $row['snmp_query_graph_id'] === '3'));
        self::assertSame(['a'], array_column(array_filter($tables['snmp_query_graph_rrd_sv'], static fn(array $row): bool => $row['snmp_query_graph_id'] === '3'), 'text'));
        self::assertSame(['a'], array_column(array_filter($tables['snmp_query_graph_sv'], static fn(array $row): bool => $row['snmp_query_graph_id'] === '3'), 'text'));
        // Items and inputs get hashes of their own.
        foreach ([...$items, ...$input] as $copied) {
            self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $copied['hash']);
        }
        // The original, its graphs and its device template link stay as they were.
        foreach (['graph_local', 'host_template_graph'] as $table) {
            self::assertSame($before[$table], $tables[$table], $table);
        }
        self::assertSame($this->row($before, 'graph_templates_graph', '10'), $this->row($tables, 'graph_templates_graph', '10'));
    }

    public function testDuplicateTrimsTheTitleFormatAsTheNamesAreCheckedAgainstIt(): void
    {
        [$status, $answer] = $this->worker(9, 'duplicate', $this->bulk([1]) + ['title_format' => "  Copy of <template_title>\t"]);
        self::assertSame([0, ['ids' => [4]]], [$status, $answer['result']], json_encode($answer, JSON_THROW_ON_ERROR));
        self::assertSame('Copy of Traffic', $this->row($this->state(), 'graph_templates', '4')['name']);
    }

    public function testDuplicateOfSeveralTemplatesKeepsTheirFlagsAndTheTitleFormat(): void
    {
        [$status, $answer] = $this->worker(9, 'duplicate', $this->bulk([1, 2]) + ['title_format' => 'Copy of <template_title>']);
        self::assertSame([0, ['ids' => [4, 5]]], [$status, $answer['result']], json_encode($answer, JSON_THROW_ON_ERROR));
        $templates = array_slice($this->state()['graph_templates'], 3);
        self::assertSame(['Copy of Traffic', 'Copy of Errors'], array_column($templates, 'name'));
        self::assertSame(['', 'on'], array_column($templates, 'multiple'));
    }

    public function testDuplicateRefusesAFormatThatMakesNoValidNameBeforeAnyWrite(): void
    {
        $before = $this->state();
        foreach (['' => 'Enter a value.', "two\nlines" => 'Enter single-line text.', str_repeat('x', 256) => 'Enter single-line text.'] as $format => $message) {
            $answer = $this->worker(9, 'duplicate', $this->bulk([1]) + ['title_format' => $format]);
            self::assertSame([1, 'invalid', 'title_format', $message], [$answer[0], $answer[1]['status'], $answer[1]['result']['field'], $answer[1]['result']['message']], substr((string) $format, 0, 20));
        }
        // A name that would not fit its column refuses the whole selection.
        $this->db->exec("UPDATE graph_templates SET name = '" . str_repeat('n', 100) . "' WHERE id = 1");
        $before = $this->state();
        $answer = $this->worker(9, 'duplicate', $this->bulk([1, 2]) + ['title_format' => str_repeat('y', 200) . '<template_title>']);
        self::assertSame([1, 'invalid', 'title_format', ['%count%' => '255']], [$answer[0], $answer[1]['status'], $answer[1]['result']['field'], $answer[1]['result']['parameters']]);
        self::assertSame([1, 'invalid'], $this->outcome($this->worker(9, 'duplicate', $this->bulk([1]))));
        self::assertSame([1, 'invalid'], $this->outcome($this->worker(9, 'duplicate', $this->bulk([1]) + ['title_format' => 5])));
        self::assertSame([1, 'conflict'], $this->outcome($this->worker(9, 'duplicate', ['revisions' => [1 => str_repeat('a', 64)], 'title_format' => 'x'])));
        // A format that is not one line is refused before the revisions are compared.
        self::assertSame([1, 'invalid'], $this->outcome($this->worker(9, 'duplicate', ['revisions' => [1 => str_repeat('a', 64)], 'title_format' => "a\nb"])));
        self::assertSame($before, $this->state());
    }

    public function testChangeSettingsRewritesTheTemplateRowAndEveryGraphRowOfTheTemplate(): void
    {
        [$status, $answer] = $this->worker(9, 'resize', $this->bulk([1]) + ['resize' => ['width' => 640, 'height' => 200, 'image_format' => 3]]);
        self::assertSame(0, $status, json_encode($answer, JSON_THROW_ON_ERROR));
        $tables = $this->state();
        // The template's own row is resized with its graphs; another template's rows are not.
        foreach (['1', '10', '11'] as $row) {
            $graph = $this->row($tables, 'graph_templates_graph', $row);
            self::assertSame(['640', '200', '3'], [$graph['width'], $graph['height'], $graph['image_format_id']], 'row ' . $row);
        }
        foreach (['2', '3', '12'] as $row) {
            self::assertSame($this->row($this->seeded, 'graph_templates_graph', $row), $this->row($tables, 'graph_templates_graph', $row), 'row ' . $row);
        }
    }

    public function testChangeSettingsRefusesASizeOrFormatTheColumnsCannotHoldBeforeAnyWrite(): void
    {
        $before = $this->state();
        foreach ([[['width' => 0, 'height' => 100, 'image_format' => 1], 'graph_width'], [['width' => 100, 'height' => 8388608, 'image_format' => 1], 'graph_height'], [['width' => 100, 'height' => 100, 'image_format' => 256], 'image_format_id'],
            [['width' => 100, 'height' => 100, 'image_format' => 2], 'image_format_id']] as [$resize, $field]) {
            $answer = $this->worker(9, 'resize', $this->bulk([1]) + ['resize' => $resize]);
            self::assertSame([1, 'invalid', $field], [$answer[0], $answer[1]['status'], $answer[1]['result']['field']], json_encode($resize));
        }
        foreach ([[], ['width' => 1, 'height' => 1], ['width' => '5', 'height' => 5, 'image_format' => 1], ['width' => 5, 'height' => 5, 'image_format' => 1, 'extra' => 1]] as $resize) {
            self::assertSame([1, 'invalid'], $this->outcome($this->worker(9, 'resize', $this->bulk([1]) + ['resize' => $resize])), json_encode($resize));
        }
        self::assertSame($before, $this->state());
    }

    public function testAResizeThatTheDatabaseDoesNotStoreAsGivenLeavesEverythingInPlace(): void
    {
        $before = $this->state();
        // A trigger that keeps the old width stands for any coercion the read-back must catch.
        $this->db->exec('CREATE TRIGGER keep_width BEFORE UPDATE ON graph_templates_graph FOR EACH ROW SET NEW.width = OLD.width');
        $answer = $this->worker(9, 'resize', $this->bulk([1]) + ['resize' => ['width' => 640, 'height' => 200, 'image_format' => 3]]);
        self::assertSame([1, 'failed'], [$answer[0], $answer[1]['status']]);
        self::assertSame($before, $this->state());
    }

    public function testFullSyncRebuildsTheGraphsFromTheTemplate(): void
    {
        [$status, $answer] = $this->worker(9, 'sync', $this->bulk([1]) + ['quick' => false]);
        self::assertSame([0, [['id' => 1, 'name' => 'Traffic', 'repairs' => 0]]], [$status, $answer['result']['templates']], json_encode($answer, JSON_THROW_ON_ERROR));
        $tables = $this->state();
        // Fields the template does not leave to the graph are reset to the template's values, the others stay.
        foreach (['10', '11'] as $graph) {
            $row = $this->row($tables, 'graph_templates_graph', $graph);
            self::assertSame(['Traffic', '120', '500', 'own'], [$row['title'], $row['height'], $row['width'], $row['vertical_label']], 'graph ' . $graph);
        }
        // The graph items keep their data source and their template link.
        self::assertSame(['101', '102', '201', '202'], array_column(array_filter($tables['graph_templates_item'], static fn(array $row): bool => $row['local_graph_id'] === '10' || $row['local_graph_id'] === '11'), 'task_item_id'));
    }

    public function testFullSyncAddsAnItemTheGraphLacks(): void
    {
        $this->db->exec('DELETE FROM graph_templates_item WHERE id = 22');
        [$status] = $this->worker(9, 'sync', $this->bulk([1]) + ['quick' => false]);
        self::assertSame(0, $status);
        // Graph 11 gets its second item back from the template, in the template's sequence, and keeps its first item.
        $items = array_values(array_filter($this->state()['graph_templates_item'], static fn(array $row): bool => $row['local_graph_id'] === '11'));
        self::assertSame([['21', '5', '1'], ['', '9', '2']], array_map(static fn(array $row): array => [$row['id'] === '21' ? '21' : '', $row['local_graph_template_item_id'], $row['sequence']], $items));
    }

    public function testQuickSyncRepairsOnlyGraphsWhoseItemCountDiffers(): void
    {
        // Graph 13 carries an item no template item stands behind, so it has three items against the template's two.
        $this->db->exec("INSERT INTO graph_local (id, graph_template_id, host_id, snmp_query_id, snmp_index) VALUES (13, 1, 0, 0, '');
            INSERT INTO graph_templates_graph (id, local_graph_template_graph_id, local_graph_id, graph_template_id, title, title_cache) VALUES (13, 1, 13, 1, 'Short', 'Short');
            INSERT INTO graph_templates_item (id, hash, local_graph_id, graph_template_id, local_graph_template_item_id, task_item_id, color_id, alpha, graph_type_id, consolidation_function_id, text_format, sequence) VALUES
                (41, '', 13, 1, 5, 101, 1, 'FF', 4, 1, 'In', 1), (42, '', 13, 1, 9, 102, 2, 'FF', 4, 1, 'Out', 2), (43, '', 13, 1, 99, 103, 3, 'FF', 4, 1, 'Stray', 3)");
        $before = $this->state();
        [$status, $answer] = $this->worker(9, 'sync', $this->bulk([1]) + ['quick' => true]);
        self::assertSame([0, [['id' => 1, 'name' => 'Traffic', 'repairs' => 1]]], [$status, $answer['result']['templates']], json_encode($answer, JSON_THROW_ON_ERROR));
        $tables = $this->state();
        self::assertSame(['41', '42'], array_column(array_filter($tables['graph_templates_item'], static fn(array $row): bool => $row['local_graph_id'] === '13'), 'id'));
        // Graphs with the template's item count are not touched.
        foreach (['10', '11'] as $graph) {
            self::assertSame($this->row($before, 'graph_templates_graph', $graph), $this->row($tables, 'graph_templates_graph', $graph));
        }
    }

    public function testASyncOfSeveralTemplatesReportsEachTemplateByItsOwnRepairs(): void
    {
        // The page kept the count of the template before; the worker starts each template from none.
        $this->db->exec("INSERT INTO graph_templates_item (id, hash, local_graph_id, graph_template_id, local_graph_template_item_id, task_item_id, color_id, alpha, graph_type_id, consolidation_function_id, text_format, sequence) VALUES
            (43, '', 10, 1, 99, 103, 3, 'FF', 4, 1, 'Stray', 3)");
        [$status, $answer] = $this->worker(9, 'sync', $this->bulk([1, 2]) + ['quick' => true]);
        self::assertSame([0, [['id' => 1, 'name' => 'Traffic', 'repairs' => 1], ['id' => 2, 'name' => 'Errors', 'repairs' => 0]]], [$status, $answer['result']['templates']], json_encode($answer, JSON_THROW_ON_ERROR));
        [, $answer] = $this->worker(9, 'sync', $this->bulk([1, 2]) + ['quick' => false]);
        self::assertSame([0, 0], array_column($answer['result']['templates'], 'repairs'));
    }

    public function testASyncRefusesAStaleSelectionAndAMissingModeAndWritesNothing(): void
    {
        $before = $this->state();
        self::assertSame([1, 'invalid'], $this->outcome($this->worker(9, 'sync', $this->bulk([1]))));
        self::assertSame([1, 'invalid'], $this->outcome($this->worker(9, 'sync', $this->bulk([1]) + ['quick' => 1])));
        self::assertSame([1, 'conflict'], $this->outcome($this->worker(9, 'sync', ['revisions' => [1 => str_repeat('b', 64)], 'quick' => true])));
        self::assertSame([1, 'not_found'], $this->outcome($this->worker(9, 'sync', ['revisions' => [99 => str_repeat('b', 64)], 'quick' => true])));
        self::assertSame([1, 'denied'], $this->outcome($this->worker(11, 'sync', $this->bulk([1]) + ['quick' => true])));
        self::assertSame($before, $this->state());
    }

    public function testASecondaryCollectorRefusesEveryOperation(): void
    {
        $before = $this->state();
        foreach (['select' => ['ids' => [1]], 'delete' => ['revisions' => [1 => str_repeat('a', 64)]], 'find' => []] as $action => $payload) {
            [$status, $answer] = $this->worker(9, $action, $payload, '2');
            self::assertSame([1, 'failed'], [$status, $answer['status']], $action);
        }
        self::assertSame($before, $this->state());
    }

    public function testAMalformedCommandIsRefusedBeforeTheDatabaseIsTouched(): void
    {
        $nonce = str_repeat('a', 32);
        foreach (['not json', '[]', '{"actor":1,"action":"select","id":0,"nonce":"x","payload":[]}', '{"actor":1,"action":"frobnicate","id":0,"nonce":"' . $nonce . '","payload":[]}', '{"actor":1,"action":"find","id":16777216,"nonce":"' . $nonce . '","payload":[]}',
            '{"actor":1,"action":"select","id":5,"nonce":"' . $nonce . '","payload":[]}', '{"actor":1,"action":"delete","id":1,"nonce":"' . $nonce . '","payload":[]}', '{"actor":1,"action":"select","id":0,"nonce":"' . $nonce . '","payload":[],"extra":1}', str_repeat('x', 70000)] as $input) {
            $process = (new ApplicationWorker(self::$candidate, 'bin/legacy-graph-template-editor.php'))->run($input, ['KADUPUL_NATIVE_WORKER_TEST_SCHEMA' => $this->schema]);
            self::assertSame(1, $process->getExitCode(), $input);
            self::assertSame(1, preg_match('/^KADUPUL_GRAPH_TEMPLATE_RESULT=(\{[^\r\n]+\})\n\z/', $process->getOutput(), $match), $process->getOutput());
            self::assertSame('invalid', json_decode($match[1], true)['status'], $input);
        }
    }

    /** @return string the revision an editor opened now would carry */
    private function revision(int $id): string
    {
        $row = $this->db->query('SELECT id, name, multiple, test_source FROM graph_templates WHERE id = ' . $id)->fetch(\PDO::FETCH_ASSOC);
        $graph = $this->db->query('SELECT * FROM graph_templates_graph WHERE local_graph_id = 0 AND graph_template_id = ' . $id)->fetch(\PDO::FETCH_ASSOC) ?: [];

        return GraphTemplateEdit::revision($row, $graph);
    }

    private function selectionRevision(int $id): string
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
    private function parameters(array $values): array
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
    private function save(array $override, ?string $revision): array
    {
        $settings = $override + ['name' => 'Traffic', 'multiple' => false, 'test_source' => false, 'graph_template_graph_id' => 1, 'parameters' => $this->parameters([])];

        return $revision === null ? ['settings' => $settings] : ['settings' => $settings, 'revision' => $revision];
    }

    /**
     * @param array<string, list<array<string, string>>> $tables
     * @return array<string, string>
     */
    private function row(array $tables, string $table, string $id): array
    {
        foreach ($tables[$table] as $row) {
            if ($row['id'] === $id) {
                return $row;
            }
        }
        self::fail($table . ' has no row ' . $id);
    }

    /** @return array<string, list<array<string, string>>> */
    private function state(): array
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
    private function bulk(array $ids): array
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
    private function outcome(array $answer): array
    {
        return [$answer[0], $answer[1]['status']];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{int, array<string, mixed>}
     */
    private function worker(int $actor, string $action, array $payload, string $poller = '1', int $id = 0): array
    {
        return $this->runWorker('bin/legacy-graph-template-editor.php', 'KADUPUL_GRAPH_TEMPLATE_RESULT', $actor, $action, $payload, $id, $poller);
    }
}
