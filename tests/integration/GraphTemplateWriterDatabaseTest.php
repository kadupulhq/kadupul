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
 * (form_actions(), and form_save(), which now refuses) with the real lib/template.php (push_out_graph()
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
 * template it belongs to (the last of these, and the push-out of a save, are now the
 * worker's: see GraphTemplateEditorWorkerNativeTest).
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

    /** @return iterable<string, array{array<string, string>}> */
    public static function editorForms(): iterable
    {
        yield 'a valid save of a template' => [['save_component_template' => '1', 'graph_template_id' => '1', 'graph_template_graph_id' => '1', 'name' => 'Renamed', 'title' => 'Renamed', 'height' => '240']];
        yield 'a new template' => [['save_component_template' => '1', 'graph_template_id' => '0', 'graph_template_graph_id' => '0', 'name' => 'Fresh', 'title' => 'Fresh']];
        yield 'a post without the editor marker' => [['graph_template_id' => '1']];
    }

    /**
     * The editor saves through /templates/graphs/{id}/edit and its worker, which checks a revision this form cannot
     * carry, so the old form answers 409 and writes nothing. What a save writes is proved through the worker by
     * GraphTemplateEditorWorkerNativeTest on this same seed.
     *
     * @param array<string, string> $post
     */
    #[PHPUnit\Framework\Attributes\DataProvider('editorForms')]
    public function testTheOldEditorFormIsRefusedBeforeAnyWrite(array $post): void
    {
        $run = $this->page('form_save', $post);

        self::assertSame($this->seeded, $run['tables']);
        self::assertSame(409, $run['status']);
        self::assertSame('This Graph Template form has expired. Open Graph Templates again and use the editor.', $run['output']);
        self::assertSame(['Cache-Control: private, no-store'], $run['redirects']);
        self::assertSame([], $run['messages']);
        self::assertSame([], $run['hooks']);
    }

    /**
     * The bulk actions run at /templates/graphs/actions/{operation} through the worker, which checks revisions and the
     * in-use rule this form cannot carry, so the old form answers 409 for every action and writes nothing. What each
     * action writes is proved through the worker by GraphTemplateEditorWorkerNativeTest on this same seed.
     */
    public function testTheOldBulkFormIsRefusedBeforeAnyWrite(): void
    {
        foreach (['1', '2', '3', '4', '5', '9'] as $action) {
            $run = $this->page('form_actions', ['drp_action' => $action, 'selected_items' => serialize([1, 2]), 'title_format' => '<template_title> (1)', 'graph_width' => '640', 'graph_height' => '200', 'image_format_id' => '3']);

            self::assertSame($this->seeded, $run['tables'], $action);
            self::assertSame(409, $run['status'], $action);
            self::assertSame('This Graph Template form has expired. Open Graph Templates again and use the editor.', $run['output'], $action);
            self::assertSame(['Cache-Control: private, no-store'], $run['redirects'], $action);
            self::assertSame([], $run['messages'], $action);
            self::assertSame([], $run['hooks'], $action);
        }
    }

    /**
     * Graph template 4 ("Items") holds an area with its legend line (40, 41), a line with its legend line (42, 43)
     * and a comment (44), in that order; graph 20 uses it with a copy of each item. Input 3 names item 40 alone, and
     * input 4 names items 40 and 42.
     */
    private function seedItems(): void
    {
        foreach ([
            "INSERT INTO graph_templates (id, hash, name, multiple, test_source) VALUES (4, '99999999999999999999999999999999', 'Items', '', '')",
            "INSERT INTO graph_templates_graph (id, local_graph_template_graph_id, local_graph_id, graph_template_id, title) VALUES (4, 0, 0, 4, 'Items'), (20, 4, 20, 4, 'Items')",
            "INSERT INTO graph_local (id, graph_template_id, host_id, snmp_query_id, snmp_index) VALUES (20, 4, 0, 0, '')",
            "INSERT INTO graph_templates_item (id, hash, local_graph_id, graph_template_id, local_graph_template_item_id, task_item_id, color_id, alpha, graph_type_id, consolidation_function_id, text_format, hard_return, sequence) VALUES
                (40, '', 0, 4, 0, 0, 1, 'FF', 7, 1, 'Area', '', 1), (41, '', 0, 4, 0, 0, 1, 'FF', 9, 1, 'Current', '', 2),
                (42, '', 0, 4, 0, 0, 2, 'FF', 4, 1, 'Line', '', 3), (43, '', 0, 4, 0, 0, 2, 'FF', 9, 1, 'Average', 'on', 4), (44, '', 0, 4, 0, 0, 0, 'FF', 1, 1, 'Note', '', 5),
                (140, '', 20, 4, 40, 0, 1, 'FF', 7, 1, 'Area', '', 1), (141, '', 20, 4, 41, 0, 1, 'FF', 9, 1, 'Current', '', 2),
                (142, '', 20, 4, 42, 0, 2, 'FF', 4, 1, 'Line', '', 3), (143, '', 20, 4, 43, 0, 2, 'FF', 9, 1, 'Average', 'on', 4), (144, '', 20, 4, 44, 0, 0, 'FF', 1, 1, 'Note', '', 5)",
            "INSERT INTO graph_template_input (id, hash, graph_template_id, name, description, column_name) VALUES (3, '12121212121212121212121212121212', 4, 'Area color', '', 'color_id'), (4, '34343434343434343434343434343434', 4, 'Colors', '', 'color_id')",
            'INSERT INTO graph_template_input_defs (graph_template_input_id, graph_template_item_id) VALUES (3, 40), (4, 40), (4, 42)',
        ] as $sql) {
            $this->admin->exec($sql);
        }
        $this->seeded = $this->snapshot();
    }

    /**
     * @param array<string, list<array<string, string>>> $tables
     * @return array<string, string> sequence by item id, for the items of template 4 and their copies in graph 20
     */
    private static function sequences(array $tables): array
    {
        $found = [];
        foreach ($tables['graph_templates_item'] as $row) {
            $row['graph_template_id'] === '4' and $found[$row['id']] = $row['sequence'];
        }

        return $found;
    }

    /** @return iterable<string, array{string, string, array<string, string>}> */
    public static function itemMoves(): iterable
    {
        // The group of 40 (40, 41) swaps with the group of 42 (42, 43), every graph follows, and the comment closes the sequence.
        yield 'a group down past the next group' => ['next', '40', ['40' => '3', '41' => '4', '42' => '1', '43' => '2', '44' => '5', '140' => '3', '141' => '4', '142' => '1', '143' => '2', '144' => '5']];
        yield 'a group up past the previous group' => ['previous', '42', ['40' => '3', '41' => '4', '42' => '1', '43' => '2', '44' => '5', '140' => '3', '141' => '4', '142' => '1', '143' => '2', '144' => '5']];
        // A parent with no group beyond it is not moved at all.
        yield 'the first group up' => ['previous', '40', ['40' => '1', '41' => '2', '42' => '3', '43' => '4', '44' => '5', '140' => '1', '141' => '2', '142' => '3', '143' => '4', '144' => '5']];
        yield 'the last group down' => ['next', '42', ['40' => '1', '41' => '2', '42' => '3', '43' => '4', '44' => '5', '140' => '1', '141' => '2', '142' => '3', '143' => '4', '144' => '5']];
        // An item that is not a parent swaps with its neighbour, whatever group that leaves it in.
        yield 'a legend line up' => ['previous', '41', ['40' => '2', '41' => '1', '42' => '3', '43' => '4', '44' => '5', '140' => '2', '141' => '1', '142' => '3', '143' => '4', '144' => '5']];
        yield 'a comment up' => ['previous', '44', ['40' => '1', '41' => '2', '42' => '3', '43' => '5', '44' => '4', '140' => '1', '141' => '2', '142' => '3', '143' => '5', '144' => '4']];
        yield 'the last item down' => ['next', '44', ['40' => '1', '41' => '2', '42' => '3', '43' => '4', '44' => '5', '140' => '1', '141' => '2', '142' => '3', '143' => '4', '144' => '5']];
        yield 'the first item up' => ['previous', '40', ['40' => '1', '41' => '2', '42' => '3', '43' => '4', '44' => '5', '140' => '1', '141' => '2', '142' => '3', '143' => '4', '144' => '5']];
    }

    /**
     * @param array<string, string> $expected the sequence of each item of template 4 and of its copies in graph 20
     */
    #[PHPUnit\Framework\Attributes\DataProvider('itemMoves')]
    public function testTheOldItemMoveSwapsGroupsAndCarriesTheSequenceToEveryGraph(string $direction, string $item, array $expected): void
    {
        $this->seedItems();
        $run = $this->page('item_move', ['id' => $item, 'graph_template_id' => '4'], 'graph_templates_items.php', ['item_move'], [$direction]);

        self::assertSame($expected, self::sequences($run['tables']));
        // Nothing but the sequence column of this template's items changes, and no other template is touched.
        $strip = static fn(array $tables): array => array_map(static fn(array $rows): array => array_map(static fn(array $row): array => array_diff_key($row, ['sequence' => true]), $rows), $tables);
        self::assertSame($strip($this->seeded), $strip($run['tables']));
        self::assertSame([], $run['hooks']);
    }

    public function testTheOldItemRemoveDeletesTheItemItsCopiesItsDefinitionsAndAnInputItAloneNamed(): void
    {
        $this->seedItems();
        $run = $this->page('item_remove', ['id' => '40', 'graph_template_id' => '4'], 'graph_templates_items.php', ['item_remove']);

        $tables = $run['tables'];
        // The item and its copy in graph 20 are gone; the others keep their sequence, so the gap stays.
        self::assertSame(['41' => '2', '42' => '3', '43' => '4', '44' => '5', '141' => '2', '142' => '3', '143' => '4', '144' => '5'], self::sequences($tables));
        // Input 3 named item 40 alone and goes; input 4 names item 42 as well and stays, without 40.
        self::assertSame(['1', '2', '4'], array_column($tables['graph_template_input'], 'id'));
        self::assertSame([['1', '5'], ['1', '9'], ['2', '7'], ['4', '42']], array_map(static fn(array $row): array => [$row['graph_template_input_id'], $row['graph_template_item_id']], $tables['graph_template_input_defs']));
        // Everything else is as it was.
        foreach (['graph_templates', 'graph_templates_graph', 'graph_local', 'snmp_query_graph', 'host_template_graph'] as $table) {
            self::assertSame($this->seeded[$table], $tables[$table], $table);
        }
        self::assertSame([], $run['hooks']);
    }

    public function testTheOldItemRemoveTrustsTheTemplateIdItIsGiven(): void
    {
        // The page never checked that the item belongs to the template it was told: with another template's id it
        // still deletes the item and its definitions, but finds no input of that template to remove, leaving input 3 empty.
        $this->seedItems();
        $run = $this->page('item_remove', ['id' => '40', 'graph_template_id' => '1'], 'graph_templates_items.php', ['item_remove']);

        self::assertNotContains('40', array_column($run['tables']['graph_templates_item'], 'id'));
        self::assertSame(['1', '2', '3', '4'], array_column($run['tables']['graph_template_input'], 'id'));
        self::assertSame([['1', '5'], ['1', '9'], ['2', '7'], ['4', '42']], array_map(static fn(array $row): array => [$row['graph_template_input_id'], $row['graph_template_item_id']], $run['tables']['graph_template_input_defs']));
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
     * @param list<string> $functions the functions of $script to cut out
     * @param list<string> $arguments
     * @return array{output: string, status: int, redirects: list<string>, hooks: list<array<int, mixed>>, calls: list<array<int, mixed>>, messages: array<int|string, mixed>, errors: array<string, string>, tables: array<string, list<array<string, string>>>}
     */
    private function page(string $entry, array $post, string $script = 'graph_templates.php', array $functions = ['form_save', 'form_actions'], array $arguments = []): array
    {
        $scenario = [
            'entry' => $entry,
            'arguments' => $arguments,
            'functions' => $functions,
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
            [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'log_errors=0', '-d', 'zend.exception_ignore_args=1', dirname(__DIR__) . '/Fixtures/template-writer-native.php', $script, $file],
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
