<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

$applicationLoader = require dirname(__DIR__, 2) . '/include/vendor/autoload.php';
// Keep the database matrix's PHPUnit ahead of application dev dependencies.
$applicationLoader->unregister();
$applicationLoader->register(false);

use PHPUnit\Framework\TestCase;

/**
 * What graph_templates.php writes today, run as the page's own functions
 * (form_save() and form_actions()) with the real lib/template.php (push_out_graph()
 * and retemplate_graphs()), lib/api_graph.php (api_duplicate_graph()) and
 * lib/variables.php (the title cache), so every push-out and cascade is the
 * shipped implementation. Tables come from cacti.sql on a disposable schema. The
 * Symfony editor and its worker must reproduce these rows, messages and redirects.
 *
 * Observed quirks recorded on purpose: the resize action rewrites the template's
 * own row and every graph row of the template, not only the template; the title
 * push-out skips the title cache when the posted title equals the stored one; a
 * template field flag (t_*) that is set keeps the graphs' own value; a duplicated template
 * keeps the title of the original graph row; the sync message of a template is keyed by
 * the template id; deleting a template detaches its graph items without touching their
 * other columns; and a posted graph_template_graph_id is written as given, whatever
 * template it belongs to.
 */
final class GraphTemplateWriterDatabaseTest extends TestCase
{
    private const TABLES = [
        'graph_templates', 'graph_templates_graph', 'graph_templates_item', 'graph_local', 'graph_template_input', 'graph_template_input_defs',
        'snmp_query_graph', 'snmp_query_graph_rrd', 'snmp_query_graph_rrd_sv', 'snmp_query_graph_sv', 'host_template_graph',
        'data_template_rrd', 'data_template_data', 'data_local', 'host', 'host_template', 'cdef', 'cdef_items', 'vdef', 'vdef_items', 'settings',
        'user_auth', 'plugin_hooks', 'graph_tree_items',
    ];
    private const DUMP = [
        'graph_templates' => 'id',
        'graph_templates_graph' => 'id',
        'graph_templates_item' => 'id',
        'graph_local' => 'id',
        'graph_template_input' => 'id',
        'graph_template_input_defs' => 'graph_template_input_id, graph_template_item_id',
        'snmp_query_graph' => 'id',
        'snmp_query_graph_rrd' => 'snmp_query_graph_id, data_template_id, data_template_rrd_id',
        'snmp_query_graph_rrd_sv' => 'id',
        'snmp_query_graph_sv' => 'id',
        'host_template_graph' => 'host_template_id, graph_template_id',
    ];
    private string $schema;
    private PDO $admin;
    private string $directory;
    /** @var array<string, list<array<string, string>>> */
    private array $seeded = [];

    /**
     * The worker connects to the task-owned schema, which only the disposable
     * server's administrator identity can reach when the job's ordinary
     * application account has no grant on a randomly named database.
     *
     * @return array<string, string>
     */
    private function workerIdentity(): array
    {
        $prefix = getenv('KADUPUL_TEST_MYSQL_ADMIN_USER') ? 'KADUPUL_TEST_MYSQL_ADMIN_' : 'KADUPUL_TEST_MYSQL_';

        return [
            'KADUPUL_TEST_MYSQL_USER' => (string) (getenv($prefix . 'USER') ?: 'root'),
            'KADUPUL_TEST_MYSQL_PASSWORD' => (string) (getenv($prefix . 'PASSWORD') ?: ''),
        ];
    }

    protected function setUp(): void
    {
        if (!getenv('KADUPUL_TEST_MYSQL_DSN')) {
            self::markTestSkipped('KADUPUL_TEST_MYSQL_DSN is required for database contracts');
        }
        $prefix = getenv('KADUPUL_TEST_MYSQL_ADMIN_USER') ? 'KADUPUL_TEST_MYSQL_ADMIN_' : 'KADUPUL_TEST_MYSQL_';
        $this->admin = new PDO((string) getenv('KADUPUL_TEST_MYSQL_DSN'), getenv($prefix . 'USER') ?: 'root', getenv($prefix . 'PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->schema = 'tplwriter_' . bin2hex(random_bytes(6));
        $this->admin->exec('CREATE DATABASE `' . $this->schema . '`');
        $this->admin->exec('USE `' . $this->schema . '`');
        $this->admin->exec("SET SESSION sql_mode = ''");
        $install = (string) file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
        foreach (self::TABLES as $table) {
            self::assertSame(1, preg_match('/CREATE TABLE `?' . $table . '`? \(.*?;\n/s', $install, $match), $table);
            $this->admin->exec($match[0]);
        }
        $this->seed();
        $this->seeded = $this->snapshot();
        $this->directory = sys_get_temp_dir() . '/tplwriter-' . bin2hex(random_bytes(6));
        mkdir($this->directory, 0700);
    }

    protected function tearDown(): void
    {
        if (isset($this->schema)) {
            $this->admin->exec('DROP DATABASE IF EXISTS `' . $this->schema . '`');
        }
        if (isset($this->directory) && is_dir($this->directory)) {
            array_map('unlink', glob($this->directory . '/*') ?: []);
            rmdir($this->directory);
        }
    }

    /**
     * Graph template 1 ("Traffic", two items, a graph item input, a data query graph and a device template link) is
     * used by graphs 10 and 11; graph template 2 ("Errors") by graph 12. The title cache of every graph starts as its
     * title, and each graph starts with values of its own for the fields a template can push out.
     */
    private function seed(): void
    {
        foreach ([
            "INSERT INTO graph_templates (id, hash, name, multiple, test_source) VALUES (1, '11111111111111111111111111111111', 'Traffic', '', ''), (2, '22222222222222222222222222222222', 'Errors', 'on', '')",
            "INSERT INTO graph_templates_graph (id, local_graph_template_graph_id, local_graph_id, graph_template_id, t_title, title, title_cache, t_height, height, t_width, width, t_vertical_label, vertical_label, image_format_id, base_value) VALUES
                (1, 0, 0, 1, '', 'Traffic', '', '', 120, '', 500, 'on', 'bits', 1, 1000),
                (2, 0, 0, 2, '', 'Errors', '', '', 120, '', 500, '', '', 1, 1000),
                (10, 1, 10, 1, '', 'Old', 'Old', '', 100, '', 400, '', 'own', 1, 1000),
                (11, 1, 11, 1, '', 'Own', 'Own', '', 100, '', 400, '', 'own', 1, 1000),
                (12, 2, 12, 2, '', 'Err', 'Err', '', 100, '', 400, '', '', 1, 1000)",
            'INSERT INTO graph_local (id, graph_template_id, host_id, snmp_query_id, snmp_index) VALUES (10, 1, 0, 0, \'\'), (11, 1, 0, 0, \'\'), (12, 2, 0, 0, \'\')',
            "INSERT INTO graph_templates_item (id, hash, local_graph_id, graph_template_id, local_graph_template_item_id, task_item_id, color_id, alpha, graph_type_id, consolidation_function_id, text_format, sequence) VALUES
                (5, '', 0, 1, 0, 0, 1, 'FF', 4, 1, 'In', 1), (9, '', 0, 1, 0, 0, 2, 'FF', 4, 1, 'Out', 2), (7, '', 0, 2, 0, 0, 1, 'FF', 4, 1, 'Errors', 1),
                (11, '', 10, 1, 5, 101, 1, 'FF', 4, 1, 'In', 1), (12, '', 10, 1, 9, 102, 2, 'FF', 4, 1, 'Out', 2),
                (21, '', 11, 1, 5, 201, 1, 'FF', 4, 1, 'In', 1), (22, '', 11, 1, 9, 202, 2, 'FF', 4, 1, 'Out', 2),
                (31, '', 12, 2, 7, 301, 1, 'FF', 4, 1, 'Errors', 1)",
            "INSERT INTO data_template_rrd (id, hash, local_data_id, local_data_template_rrd_id, data_source_name) VALUES (101, '', 5, 1, 'traffic_in'), (102, '', 5, 2, 'traffic_out'), (201, '', 6, 1, 'traffic_in'), (202, '', 6, 2, 'traffic_out'), (301, '', 7, 3, 'errors')",
            "INSERT INTO graph_template_input (id, hash, graph_template_id, name, description, column_name) VALUES (1, '33333333333333333333333333333333', 1, 'Color', '', 'color_id'), (2, '44444444444444444444444444444444', 2, 'Other', '', 'color_id')",
            'INSERT INTO graph_template_input_defs (graph_template_input_id, graph_template_item_id) VALUES (1, 5), (1, 9), (2, 7)',
            "INSERT INTO snmp_query_graph (id, hash, snmp_query_id, name, graph_template_id) VALUES (1, '55555555555555555555555555555555', 1, 'Interface', 1), (2, '66666666666666666666666666666666', 1, 'Errors', 2)",
            "INSERT INTO snmp_query_graph_rrd (snmp_query_graph_id, data_template_id, data_template_rrd_id, snmp_field_name) VALUES (1, 1, 101, 'in'), (2, 1, 301, 'err')",
            "INSERT INTO snmp_query_graph_rrd_sv (id, hash, snmp_query_graph_id, data_template_id, sequence, field_name, text) VALUES (1, '', 1, 1, 1, 'name', 'a'), (2, '', 2, 1, 1, 'name', 'b')",
            "INSERT INTO snmp_query_graph_sv (id, hash, snmp_query_graph_id, sequence, field_name, text) VALUES (1, '', 1, 1, 'title', 'a'), (2, '', 2, 1, 'title', 'b')",
            'INSERT INTO host_template_graph (host_template_id, graph_template_id) VALUES (1, 1), (1, 2)',
        ] as $sql) {
            $this->admin->exec($sql);
        }
    }

    /** @return array<string, string> a valid editor post for graph template 1 */
    private function post(array $override = []): array
    {
        return array_merge([
            'save_component_template' => '1', 'graph_template_id' => '1', 'graph_template_graph_id' => '1', 'name' => 'Traffic',
            'title' => 'Traffic', 'image_format_id' => '1', 'height' => '120', 'width' => '500', 'base_value' => '1000',
            'upper_limit' => '100', 'lower_limit' => '0', 'vertical_label' => 'bits', 'unit_exponent_value' => '', 'auto_scale_opts' => '1',
        ], $override);
    }

    public function testAPostWithoutTheEditorMarkerOnlyReturnsToTheEditor(): void
    {
        $before = $this->snapshot();
        $post = $this->post();
        unset($post['save_component_template']);
        $run = $this->page('form_save', $post);

        self::assertSame($before, $run['tables']);
        self::assertSame(['Location: graph_templates.php?header=false&action=template_edit&id=1'], $run['redirects']);
        self::assertSame([], $run['messages']);
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function refusedForms(): iterable
    {
        yield 'empty name' => [['name' => ''], 'name'];
        yield 'image format not a number' => [['image_format_id' => 'png'], 'image_format_id'];
        yield 'empty title that is not templated' => [['title' => ''], 'title'];
        yield 'height not a number' => [['height' => 'tall'], 'height'];
        yield 'width negative' => [['width' => '-5'], 'width'];
        yield 'upper limit not a number' => [['upper_limit' => 'high'], 'upper_limit'];
        yield 'lower limit not a number' => [['lower_limit' => 'low'], 'lower_limit'];
        yield 'base value not a number' => [['base_value' => 'k'], 'base_value'];
        yield 'unit exponent not an integer' => [['unit_exponent_value' => '1.5'], 'unit_exponent_value'];
        yield 'right axis not a pair' => [['right_axis' => '5'], 'right_axis'];
        yield 'right axis format not a number' => [['right_axis_format' => 'x'], 'right_axis_format'];
        yield 'unit length not a number' => [['unit_length' => 'x'], 'unit_length'];
        yield 'tab width not a number' => [['tab_width' => 'x'], 'tab_width'];
    }

    /** @param array<string, string> $override */
    #[PHPUnit\Framework\Attributes\DataProvider('refusedForms')]
    public function testARefusedFormWritesNothingAndReturnsToTheEditor(array $override, string $field): void
    {
        $before = $this->snapshot();
        $run = $this->page('form_save', $this->post($override));

        self::assertSame($before, $run['tables']);
        self::assertSame(['Location: graph_templates.php?header=false&action=template_edit&id=1'], $run['redirects']);
        self::assertArrayHasKey($field, $run['errors']);
    }


    public function testSaveStoresANewTemplateAndItsGraphParameters(): void
    {
        $before = $this->snapshot();
        $run = $this->page('form_save', $this->post(['graph_template_id' => '0', 'graph_template_graph_id' => '0', 'name' => 'Fresh', 'title' => 'Fresh title', 'multiple' => 'on']));

        $template = $this->row($run['tables'], 'graph_templates', '3');
        self::assertSame(['Fresh', 'on', ''], [$template['name'], $template['multiple'], $template['test_source']]);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $template['hash']);
        $graph = $this->row($run['tables'], 'graph_templates_graph', '13');
        self::assertSame(['0', '0', '3', 'Fresh title', '120', '500', '100', '1000'], [$graph['local_graph_id'], $graph['local_graph_template_graph_id'], $graph['graph_template_id'], $graph['title'], $graph['height'], $graph['width'], $graph['upper_limit'], $graph['base_value']]);
        // Nothing else changes: a template without graphs has nothing to push out.
        foreach (['graph_templates', 'graph_templates_graph'] as $table) {
            self::assertSame($before[$table], array_slice($run['tables'][$table], 0, count($before[$table])), $table);
        }
        foreach (array_diff(array_keys(self::DUMP), ['graph_templates', 'graph_templates_graph']) as $table) {
            self::assertSame($before[$table], $run['tables'][$table], $table);
        }
        self::assertSame(['Location: graph_templates.php?header=false&action=template_edit&id=3'], $run['redirects']);
        self::assertSame([1], array_keys($run['messages']));
    }

    public function testANonNumericTemplateIdIsTreatedAsANewTemplate(): void
    {
        $run = $this->page('form_save', $this->post(['graph_template_id' => 'abc', 'graph_template_graph_id' => '0', 'name' => 'Odd']));

        self::assertSame(['1', 'Traffic'], [$this->row($run['tables'], 'graph_templates', '1')['id'], $this->row($run['tables'], 'graph_templates', '1')['name']]);
        self::assertSame('Odd', $this->row($run['tables'], 'graph_templates', '3')['name']);
        self::assertSame(['Location: graph_templates.php?header=false&action=template_edit&id=3'], $run['redirects']);
    }

    public function testSaveWritesTheTemplateAndPushesItsUntemplatedFieldsToTheGraphs(): void
    {
        $run = $this->page('form_save', $this->post(['name' => 'Traffic 2', 'title' => 'Traffic 2', 'height' => '240', 'upper_limit' => '200', 't_width' => 'on', 'width' => '700', 'vertical_label' => 'fresh']));

        self::assertSame('Traffic 2', $this->row($run['tables'], 'graph_templates', '1')['name']);
        $template = $this->row($run['tables'], 'graph_templates_graph', '1');
        self::assertSame(['Traffic 2', '240', '200', 'on', '700', '', 'fresh'], [$template['title'], $template['height'], $template['upper_limit'], $template['t_width'], $template['width'], $template['t_vertical_label'], $template['vertical_label']]);
        // The fields the template does not leave to the graph reach every graph of the template, and the title cache follows the title.
        foreach (['10', '11'] as $graph) {
            $row = $this->row($run['tables'], 'graph_templates_graph', $graph);
            self::assertSame(['Traffic 2', 'Traffic 2', '240', '200', 'fresh'], [$row['title'], $row['title_cache'], $row['height'], $row['upper_limit'], $row['vertical_label']], 'graph ' . $graph);
            // A field the template leaves to the graph keeps the graph's own value.
            self::assertSame('400', $row['width'], 'graph ' . $graph);
        }
        // Another template's graph is not touched.
        self::assertSame($this->row($this->seeded, 'graph_templates_graph', '12'), $this->row($run['tables'], 'graph_templates_graph', '12'));
        self::assertSame($this->row($this->seeded, 'graph_templates', '2'), $this->row($run['tables'], 'graph_templates', '2'));
        self::assertSame(['Location: graph_templates.php?header=false&action=template_edit&id=1'], $run['redirects']);
        self::assertSame([1], array_keys($run['messages']));
    }

    public function testAnUnchangedTitleIsPushedButDoesNotRebuildTheTitleCaches(): void
    {
        $run = $this->page('form_save', $this->post(['height' => '240']));

        foreach (['10', '11'] as $graph) {
            $row = $this->row($run['tables'], 'graph_templates_graph', $graph);
            $was = $this->row($this->seeded, 'graph_templates_graph', $graph);
            // The title column is pushed out, the cache is not rebuilt, and the other fields follow the template.
            self::assertSame(['Traffic', $was['title_cache'], '240', '500'], [$row['title'], $row['title_cache'], $row['height'], $row['width']], 'graph ' . $graph);
        }
    }

    public function testSaveWithoutAnyGraphOfTheTemplateWritesOnlyTheTemplate(): void
    {
        $this->admin->exec('DELETE FROM graph_local WHERE graph_template_id = 2');
        $run = $this->page('form_save', $this->post(['graph_template_id' => '2', 'graph_template_graph_id' => '2', 'name' => 'Errors 2', 'title' => 'Errors 2']));

        self::assertSame('Errors 2', $this->row($run['tables'], 'graph_templates', '2')['name']);
        self::assertSame('Errors 2', $this->row($run['tables'], 'graph_templates_graph', '2')['title']);
        // Without a graph in graph_local the push-out stops: graph 12 keeps its title.
        self::assertSame('Err', $this->row($run['tables'], 'graph_templates_graph', '12')['title']);
    }

    public function testBulkDeleteRemovesTheTemplateWithItsChildrenAndDetachesItsGraphs(): void
    {
        $before = $this->snapshot();
        $run = $this->page('form_actions', ['drp_action' => '1', 'selected_items' => serialize([1])]);
        $tables = $run['tables'];

        self::assertSame(['2'], array_column($tables['graph_templates'], 'id'));
        // The template's own rows go; the graphs stay and become individual graphs.
        self::assertSame(['2', '10', '11', '12'], array_column($tables['graph_templates_graph'], 'id'));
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
        // The other template and its graph are untouched.
        self::assertSame($this->row($before, 'graph_templates_graph', '12'), $this->row($tables, 'graph_templates_graph', '12'));
        self::assertSame(['Location: graph_templates.php?header=false'], $run['redirects']);
    }

    public function testAnUnreadableOrUnknownSelectionOrActionChangesNothing(): void
    {
        $before = $this->snapshot();
        foreach ([['drp_action' => '1', 'selected_items' => 'not serialized'], ['drp_action' => '1', 'selected_items' => serialize([[1]])], ['drp_action' => '1', 'selected_items' => serialize(['x'])],
            ['drp_action' => '1', 'selected_items' => ''], ['drp_action' => '1', 'selected_items' => serialize([])], ['drp_action' => '1', 'selected_items' => serialize([99])],
            ['drp_action' => '9', 'selected_items' => serialize([1])]] as $post) {
            $run = $this->page('form_actions', $post);

            self::assertSame($before, $run['tables'], json_encode($post));
            self::assertSame(['Location: graph_templates.php?header=false'], $run['redirects'], json_encode($post));
        }
    }

    public function testBulkDeleteOfSeveralTemplatesRemovesEachOne(): void
    {
        $run = $this->page('form_actions', ['drp_action' => '1', 'selected_items' => serialize([1, 2])]);

        self::assertSame([], $run['tables']['graph_templates']);
        self::assertSame(['10', '11', '12'], array_column($run['tables']['graph_templates_graph'], 'id'));
        self::assertSame(['0', '0', '0'], array_column($run['tables']['graph_local'], 'graph_template_id'));
        self::assertSame([], $run['tables']['host_template_graph']);
        self::assertSame([], $run['tables']['graph_template_input']);
    }

    public function testBulkDuplicateCopiesTheTemplateItsItemsAndInputs(): void
    {
        $before = $this->snapshot();
        $run = $this->page('form_actions', ['drp_action' => '2', 'selected_items' => serialize([1]), 'title_format' => '<template_title> (1)']);
        $tables = $run['tables'];

        self::assertSame('Traffic (1)', $this->row($tables, 'graph_templates', '3')['name']);
        self::assertNotSame($this->row($tables, 'graph_templates', '1')['hash'], $this->row($tables, 'graph_templates', '3')['hash']);
        $copy = $this->row($tables, 'graph_templates_graph', '13');
        $original = $this->row($tables, 'graph_templates_graph', '1');
        self::assertSame(['0', '3'], [$copy['local_graph_id'], $copy['graph_template_id']]);
        self::assertSame(array_diff_key($original, ['id' => 1, 'graph_template_id' => 1, 'title_cache' => 1]), array_diff_key($copy, ['id' => 1, 'graph_template_id' => 1, 'title_cache' => 1]));
        // Both items are copied in sequence and the item input is copied with its definitions pointing at the copies.
        $items = array_values(array_filter($tables['graph_templates_item'], static fn(array $row): bool => $row['graph_template_id'] === '3'));
        self::assertSame([['In', '1'], ['Out', '2']], array_map(static fn(array $row): array => [$row['text_format'], $row['sequence']], $items));
        $input = array_values(array_filter($tables['graph_template_input'], static fn(array $row): bool => $row['graph_template_id'] === '3'));
        self::assertSame(['Color', 'color_id'], [$input[0]['name'], $input[0]['column_name']]);
        self::assertSame(array_column($items, 'id'), array_column(array_filter($tables['graph_template_input_defs'], static fn(array $row): bool => $row['graph_template_input_id'] === $input[0]['id']), 'graph_template_item_id'));
        // The data query graphs of the template are copied under the new name, with their rrd and substitution rows.
        self::assertSame(['Traffic (1)'], array_column(array_filter($tables['snmp_query_graph'], static fn(array $row): bool => $row['graph_template_id'] === '3'), 'name'));
        self::assertSame(1, count(array_filter($tables['snmp_query_graph_rrd'], static fn(array $row): bool => $row['snmp_query_graph_id'] === '3')));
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
        self::assertSame(['Location: graph_templates.php?header=false'], $run['redirects']);
    }

    public function testBulkDuplicateOfSeveralTemplatesKeepsTheirFlagsAndTheTitleFormat(): void
    {
        $run = $this->page('form_actions', ['drp_action' => '2', 'selected_items' => serialize([1, 2]), 'title_format' => 'Copy of <template_title>']);

        self::assertSame(['Copy of Traffic', 'Copy of Errors'], array_column(array_slice($run['tables']['graph_templates'], 2), 'name'));
        self::assertSame(['', 'on'], array_column(array_slice($run['tables']['graph_templates'], 2), 'multiple'));
    }

    public function testBulkResizeRewritesTheTemplateRowAndEveryGraphRowOfTheTemplate(): void
    {
        $run = $this->page('form_actions', ['drp_action' => '3', 'selected_items' => serialize([1]), 'graph_width' => '640', 'graph_height' => '200', 'image_format_id' => '3']);

        // The template's own row is resized with its graphs; another template's rows are not.
        foreach (['1', '10', '11'] as $row) {
            $graph = $this->row($run['tables'], 'graph_templates_graph', $row);
            self::assertSame(['640', '200', '3'], [$graph['width'], $graph['height'], $graph['image_format_id']], 'row ' . $row);
        }
        foreach (['2', '12'] as $row) {
            self::assertSame($this->row($this->seeded, 'graph_templates_graph', $row), $this->row($run['tables'], 'graph_templates_graph', $row), 'row ' . $row);
        }
        self::assertSame(['Location: graph_templates.php?header=false'], $run['redirects']);
    }

    public function testBulkSyncRebuildsTheGraphsFromTheTemplate(): void
    {
        $run = $this->page('form_actions', ['drp_action' => '4', 'selected_items' => serialize([1])]);

        // Fields the template does not leave to the graph are reset to the template's values, the others stay.
        foreach (['10', '11'] as $graph) {
            $row = $this->row($run['tables'], 'graph_templates_graph', $graph);
            self::assertSame(['Traffic', '120', '500', 'own'], [$row['title'], $row['height'], $row['width'], $row['vertical_label']], 'graph ' . $graph);
        }
        // The graph items keep their data source and their template link.
        self::assertSame(['101', '102', '201', '202'], array_column(array_filter($run['tables']['graph_templates_item'], static fn(array $row): bool => $row['local_graph_id'] === '10' || $row['local_graph_id'] === '11'), 'task_item_id'));
        self::assertSame(['gt_repair1'], array_keys($run['messages']));
        self::assertSame(1, $run['messages']['gt_repair1']['level']);
        self::assertStringContainsString('Resulted in no Repairs', $run['messages']['gt_repair1']['message']);
        self::assertSame(['Location: graph_templates.php?header=false'], $run['redirects']);
    }

    public function testQuickSyncRepairsOnlyGraphsWhoseItemCountDiffers(): void
    {
        // Graph 13 carries an item no template item stands behind, so it has three items against the template's two.
        $this->admin->exec("INSERT INTO graph_local (id, graph_template_id, host_id, snmp_query_id, snmp_index) VALUES (13, 1, 0, 0, '')");
        $this->admin->exec("INSERT INTO graph_templates_graph (id, local_graph_template_graph_id, local_graph_id, graph_template_id, title, title_cache) VALUES (13, 1, 13, 1, 'Short', 'Short')");
        $this->admin->exec("INSERT INTO graph_templates_item (id, hash, local_graph_id, graph_template_id, local_graph_template_item_id, task_item_id, color_id, alpha, graph_type_id, consolidation_function_id, text_format, sequence) VALUES
            (41, '', 13, 1, 5, 101, 1, 'FF', 4, 1, 'In', 1), (42, '', 13, 1, 9, 102, 2, 'FF', 4, 1, 'Out', 2), (43, '', 13, 1, 99, 103, 3, 'FF', 4, 1, 'Stray', 3)");
        $before = $this->snapshot();
        $run = $this->page('form_actions', ['drp_action' => '5', 'selected_items' => serialize([1])]);

        self::assertSame(['41', '42'], array_column(array_filter($run['tables']['graph_templates_item'], static fn(array $row): bool => $row['local_graph_id'] === '13'), 'id'));
        // Graphs with the template's item count are not touched.
        foreach (['10', '11'] as $graph) {
            self::assertSame($this->row($before, 'graph_templates_graph', $graph), $this->row($run['tables'], 'graph_templates_graph', $graph));
        }
        self::assertSame(['gt_repair1'], array_keys($run['messages']));
        // One stray item was removed, so the message is the warning with the count.
        self::assertSame(2, $run['messages']['gt_repair1']['level']);
        self::assertStringContainsString('Resulted in 1 Repairs!', $run['messages']['gt_repair1']['message']);
        self::assertSame(['Location: graph_templates.php?header=false'], $run['redirects']);
    }

    public function testASaveWithAnUntemplatedTitleKeepsEveryGraphTitleAndAcceptsAnEmptyOne(): void
    {
        $run = $this->page('form_save', $this->post(['t_title' => 'on', 'title' => '', 'upper_limit' => '', 'lower_limit' => 'U']));

        $template = $this->row($run['tables'], 'graph_templates_graph', '1');
        self::assertSame(['on', '', '', 'U'], [$template['t_title'], $template['title'], $template['upper_limit'], $template['lower_limit']]);
        // The graphs keep their titles and caches; the other templated fields still reach them.
        foreach (['10', '11'] as $graph) {
            $row = $this->row($run['tables'], 'graph_templates_graph', $graph);
            $was = $this->row($this->seeded, 'graph_templates_graph', $graph);
            self::assertSame([$was['title'], $was['title_cache'], 'U'], [$row['title'], $row['title_cache'], $row['lower_limit']], 'graph ' . $graph);
        }
        self::assertSame([1], array_keys($run['messages']));
    }

    public function testAPostedGraphTemplateGraphIdIsWrittenWhateverTemplateItBelongsTo(): void
    {
        // The page takes graph_template_graph_id from the post: the parameters of template 2 are overwritten by a save of template 1.
        $run = $this->page('form_save', $this->post(['graph_template_graph_id' => '2', 'title' => 'Hijacked']));

        $row = $this->row($run['tables'], 'graph_templates_graph', '2');
        self::assertSame(['Hijacked', '1'], [$row['title'], $row['graph_template_id']]);
        self::assertSame($this->row($this->seeded, 'graph_templates_graph', '1')['title'], $this->row($run['tables'], 'graph_templates_graph', '1')['title']);
    }

    public function testQuickSyncOfSeveralTemplatesReportsEachTemplateByItsId(): void
    {
        $run = $this->page('form_actions', ['drp_action' => '5', 'selected_items' => serialize([1, 2])]);

        self::assertSame(['gt_repair1', 'gt_repair2'], array_keys($run['messages']));
        self::assertSame(["Sync of Graph Template &#039;Traffic&#039; Resulted in no Repairs.", "Sync of Graph Template &#039;Errors&#039; Resulted in no Repairs."], array_column($run['messages'], 'message'));
    }

    public function testFullSyncAddsAnItemTheGraphLacks(): void
    {
        $this->admin->exec('DELETE FROM graph_templates_item WHERE id = 22');
        $run = $this->page('form_actions', ['drp_action' => '4', 'selected_items' => serialize([1])]);

        // Graph 11 gets its second item back from the template, in the template's sequence, and keeps its first item.
        $items = array_values(array_filter($run['tables']['graph_templates_item'], static fn(array $row): bool => $row['local_graph_id'] === '11'));
        self::assertSame([['21', '5', '1'], ['', '9', '2']], array_map(static fn(array $row): array => [$row['id'] === '21' ? '21' : '', $row['local_graph_template_item_id'], $row['sequence']], $items));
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
    private function snapshot(): array
    {
        $tables = [];
        foreach (self::DUMP as $table => $order) {
            $tables[$table] = array_map(
                static fn(array $row): array => array_map(static fn(mixed $value): ?string => $value === null ? null : (string) $value, $row),
                $this->admin->query('SELECT * FROM `' . $table . '` ORDER BY ' . $order)->fetchAll(PDO::FETCH_ASSOC),
            );
        }

        return $tables;
    }

    /**
     * @param array<string, string> $post
     * @return array{output: string, redirects: list<string>, hooks: list<array<int, mixed>>, calls: list<array<int, mixed>>, messages: array<int|string, mixed>, errors: array<string, string>, tables: array<string, list<array<string, string>>>}
     */
    private function page(string $entry, array $post): array
    {
        $scenario = [
            'entry' => $entry,
            'functions' => ['form_save', 'form_actions'],
            'post' => $post,
            'get' => [],
            'dump' => self::DUMP,
            'forms' => true,
            'require' => ['lib/template.php', 'lib/api_graph.php', 'lib/variables.php'],
            'stub' => [],
        ];
        $file = $this->directory . '/scenario.json';
        file_put_contents($file, json_encode($scenario, JSON_THROW_ON_ERROR));
        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'log_errors=0', '-d', 'zend.exception_ignore_args=1', dirname(__DIR__) . '/Fixtures/template-writer-native.php', 'graph_templates.php', $file],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            array_merge(getenv(), $this->workerIdentity(), ['KADUPUL_TEST_SCHEMA' => $this->schema]),
        );
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        self::assertSame('', $error);

        return json_decode($output, true, 512, JSON_THROW_ON_ERROR);
    }
}
