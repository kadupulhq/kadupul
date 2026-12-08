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
 * What aggregate_templates.php writes today, run as the page's own functions
 * (aggregate_form_save() and aggregate_form_actions()) with the real
 * lib/api_aggregate.php and lib/aggregate.php, so the push-out to the aggregate
 * graphs, push_out_aggregates(), is the shipped implementation. Tables come from
 * cacti.sql on a disposable schema. The Symfony editor must reproduce these
 * rows, messages and redirects.
 *
 * Observed quirks recorded on purpose: a template without aggregate graphs
 * reports its regeneration as failed after it has saved (push_out_aggregates()
 * returns false for "nothing to regenerate"), and a template save that changes
 * nothing writes nothing and skips the push-out.
 */
final class AggregateTemplateWriterDatabaseTest extends TestCase
{
    private const TABLES = [
        'graph_templates', 'graph_templates_graph', 'graph_templates_item', 'graph_local', 'data_template_rrd', 'cdef', 'cdef_items', 'settings',
        'aggregate_graph_templates', 'aggregate_graph_templates_graph', 'aggregate_graph_templates_item',
        'aggregate_graphs', 'aggregate_graphs_items', 'aggregate_graphs_graph_item',
    ];
    private const DUMP = [
        'aggregate_graph_templates' => 'id',
        'aggregate_graph_templates_graph' => 'aggregate_template_id',
        'aggregate_graph_templates_item' => 'aggregate_template_id, graph_templates_item_id',
        'aggregate_graphs' => 'id',
        'aggregate_graphs_items' => 'aggregate_graph_id, local_graph_id',
        'graph_templates_item' => 'id',
    ];
    private string $schema;
    private PDO $admin;
    private string $directory;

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
     * Graph template 1 has two items; graphs 10 and 11 are built from it; template 1 of the aggregates
     * ("Agg A") covers aggregate graph 20 (follows the template) and 21 (opted out of propagation);
     * template 2 ("Agg B") has no graphs.
     */
    private function seed(): void
    {
        foreach ([
            "INSERT INTO graph_templates (id, hash, name) VALUES (1, '11111111111111111111111111111111', 'Traffic')",
            "INSERT INTO graph_templates_graph (id, local_graph_id, local_graph_template_graph_id, graph_template_id, title, title_cache) VALUES (1, 0, 0, 1, 'Traffic', 'Traffic'), (10, 10, 1, 1, 'One', 'One'), (11, 11, 1, 1, 'Two', 'Two'), (20, 20, 1, 1, 'Agg 20', 'Agg 20'), (21, 21, 1, 1, 'Agg 21', 'Agg 21')",
            'INSERT INTO graph_local (id, graph_template_id, host_id, snmp_query_id, snmp_index) VALUES (10, 1, 0, 0, \'\'), (11, 1, 0, 0, \'\'), (20, 1, 0, 0, \'\'), (21, 1, 0, 0, \'\')',
            "INSERT INTO graph_templates_item (id, hash, local_graph_id, graph_template_id, local_graph_template_item_id, task_item_id, color_id, alpha, graph_type_id, consolidation_function_id, text_format, sequence) VALUES
                (5, '', 0, 1, 0, 0, 1, 'FF', 4, 1, 'In', 1), (9, '', 0, 1, 0, 0, 2, 'FF', 4, 1, 'Out', 2),
                (11, '', 10, 1, 5, 101, 1, 'FF', 4, 1, 'In', 1), (12, '', 10, 1, 9, 102, 2, 'FF', 4, 1, 'Out', 2),
                (21, '', 11, 1, 5, 201, 1, 'FF', 4, 1, 'In', 1), (22, '', 11, 1, 9, 202, 2, 'FF', 4, 1, 'Out', 2)",
            "INSERT INTO data_template_rrd (id, hash, local_data_id, local_data_template_rrd_id, data_source_name) VALUES (101, '', 5, 1, 'traffic_in'), (102, '', 5, 2, 'traffic_out'), (201, '', 6, 1, 'traffic_in'), (202, '', 6, 2, 'traffic_out')",
            "INSERT INTO aggregate_graph_templates (id, name, graph_template_id, gprint_prefix, gprint_format, graph_type, total, total_type, total_prefix, order_type, user_id) VALUES (1, 'Agg A', 1, '', '', 0, 0, 0, '', 0, 1), (2, 'Agg B', 1, '', '', 0, 0, 0, '', 0, 1)",
            'INSERT INTO aggregate_graph_templates_graph (aggregate_template_id, height, width) VALUES (1, 120, 500), (2, 120, 500)',
            "INSERT INTO aggregate_graph_templates_item (aggregate_template_id, graph_templates_item_id, sequence, color_template, item_skip, item_total) VALUES (1, 5, 1, 0, '', ''), (1, 9, 2, 0, '', '')",
            "INSERT INTO aggregate_graphs (id, aggregate_template_id, template_propogation, local_graph_id, title_format, graph_template_id, gprint_prefix, gprint_format, graph_type, total, total_type, total_prefix, order_type, user_id) VALUES
                (1, 1, 'on', 20, 'Agg 20', 1, '', '', 0, 0, 0, '', 0, 1), (2, 1, '', 21, 'Agg 21', 1, 'keep', '', 0, 0, 0, '', 0, 1)",
            'INSERT INTO aggregate_graphs_items (aggregate_graph_id, local_graph_id, sequence) VALUES (1, 10, 1), (1, 11, 2), (2, 10, 1)',
        ] as $sql) {
            $this->admin->exec($sql);
        }
    }

    /** @return array<string, string> a valid editor post for template 1 with the items posted by the form */
    private function post(array $override = []): array
    {
        return array_merge([
            'save_component_template' => '1', 'id' => '1', 'name' => 'Agg A', 'graph_template_id_prev' => '1',
            'gprint_prefix' => '', 'graph_type' => '0', 'total' => '0', 'total_type' => '0', 'total_prefix' => '', 'order_type' => '0',
            'height' => '120', 'width' => '500', 'auto_scale_opts' => '0', 'image_format_id' => '0',
            't_height' => 'on', 't_width' => 'on',
            'agg_color_5' => '0', 'agg_color_9' => '0',
        ], $override);
    }

    public function testASaveWithoutTheEditorMarkerOnlyReopensTheEditor(): void
    {
        $before = $this->snapshot();
        $post = $this->post();
        unset($post['save_component_template']);
        $run = $this->page('aggregate_form_save', $post);

        self::assertSame($before, $run['tables']);
        self::assertSame(['Location: aggregate_templates.php?header=false&action=edit&id=1'], $run['redirects']);
        self::assertSame([], $run['messages']);
    }

    public function testARefusedFormWritesNothingAndReturnsToTheEditor(): void
    {
        $before = $this->snapshot();
        $run = $this->page('aggregate_form_save', $this->post(['name' => '']));

        self::assertSame($before, $run['tables']);
        self::assertSame(['Location: aggregate_templates.php?header=false&action=edit&id=1'], $run['redirects']);
        self::assertArrayHasKey('name', $run['errors']);
    }

    public function testAnItemFieldOutsideItsGrammarIsRefusedBeforeAnyWrite(): void
    {
        $before = $this->snapshot();
        foreach ([['agg_color_5' => 'red'], ['agg_color_5' => '4294967296'], ['agg_skip_9' => 'yes']] as $item) {
            $run = $this->page('aggregate_form_save', $this->post(['name' => 'Renamed'] + $item));

            self::assertSame($before, $run['tables'], json_encode($item));
            self::assertSame(['Location: aggregate_templates.php?header=false&action=edit&id=1'], $run['redirects']);
            self::assertSame(['aggregate_regeneration_failed'], array_keys($run['messages']));
        }
    }

    public function testAnUnknownTemplateIsRefusedAfterValidation(): void
    {
        $before = $this->snapshot();
        $run = $this->page('aggregate_form_save', $this->post(['id' => '99', 'name' => 'Ghost']));

        self::assertSame(['aggregate_not_found'], array_keys($run['messages']));
        self::assertSame([], $run['redirects']);
        // Nothing is written for the unknown template, under its name or in the other tables.
        self::assertSame($before, $run['tables']);
    }

    public function testASaveThatChangesNothingWritesNothingAndSkipsThePushOut(): void
    {
        // The first save brings the stored graph parameters to what the form posts; the second repeats it.
        $this->page('aggregate_form_save', $this->post());
        // A value only the push-out writes: it survives a save that changes nothing.
        $this->admin->exec("UPDATE aggregate_graphs SET gprint_prefix = 'dirty' WHERE id = 1");
        $before = $this->snapshot();
        $run = $this->page('aggregate_form_save', $this->post());

        self::assertSame($before, $run['tables']);
        self::assertSame('dirty', $run['tables']['aggregate_graphs'][0]['gprint_prefix']);
        self::assertSame(['Location: aggregate_templates.php?header=false&action=edit&id=1'], $run['redirects']);
        self::assertSame([1], array_keys($run['messages']));
    }

    public function testARenameSavesTheTemplateAndThePushOutRewritesEveryGraphOfTheTemplate(): void
    {
        $run = $this->page('aggregate_form_save', $this->post(['name' => 'Agg A2', 'gprint_prefix' => 'pfx', 'graph_type' => '1', 'total' => '2', 'total_prefix' => 'Total', 'order_type' => '3']));

        $template = $run['tables']['aggregate_graph_templates'][0];
        self::assertSame(['Agg A2', 'pfx', '1', '2', 'Total', '3', '1'], [$template['name'], $template['gprint_prefix'], $template['graph_type'], $template['total'], $template['total_prefix'], $template['order_type'], $template['user_id']]);
        // Every graph of the template takes the new values, including graph 21 that had stopped following it
        // (its propagation flag is switched back on), and the title format is rewritten to the template's, which is empty.
        foreach ($run['tables']['aggregate_graphs'] as $graph) {
            self::assertSame(['1', 'on', 'pfx', '1', '2', 'Total', '3', ''], [$graph['aggregate_template_id'], $graph['template_propogation'], $graph['gprint_prefix'], $graph['graph_type'], $graph['total'], $graph['total_prefix'], $graph['order_type'], $graph['title_format']], 'graph ' . $graph['id']);
        }
        self::assertSame(['Location: aggregate_templates.php?header=false&action=edit&id=1'], $run['redirects']);
        self::assertSame([1], array_keys($run['messages']));
    }

    public function testASavedTemplateIsPushedOutToItsAggregateGraphsByThePushOutFunction(): void
    {
        $before = $this->snapshot();
        $run = $this->page('aggregate_form_save', $this->post(['name' => 'Agg A2', 'agg_skip_9' => 'on']));

        $items = static fn(array $tables, string $graph): array => array_values(array_map(
            static fn(array $row): array => [$row['sequence'], $row['task_item_id']],
            array_filter($tables['graph_templates_item'], static fn(array $row): bool => $row['local_graph_id'] === $graph),
        ));
        // The item with sequence 2 (template item 9) is skipped, so each member graph contributes only its first item, in member order.
        self::assertSame([['1', '101'], ['2', '201']], $items($run['tables'], '20'));
        self::assertSame([['1', '101']], $items($run['tables'], '21'));
        self::assertSame($items($before, '10'), $items($run['tables'], '10'), 'Member graph items are untouched.');
        self::assertSame(['', 'on'], array_column($run['tables']['aggregate_graph_templates_item'], 'item_skip'));
        self::assertSame([1], array_keys($run['messages']));
    }

    public function testAChangedGraphParameterIsSavedAndPushedOutWithoutTouchingTheTemplateRow(): void
    {
        $this->page('aggregate_form_save', $this->post());
        $this->admin->exec("UPDATE aggregate_graphs SET gprint_prefix = 'dirty' WHERE id = 1");
        $before = $this->snapshot();
        $run = $this->page('aggregate_form_save', $this->post(['width' => '640']));

        self::assertSame($before['aggregate_graph_templates'], $run['tables']['aggregate_graph_templates']);
        self::assertSame('640', $run['tables']['aggregate_graph_templates_graph'][0]['width']);
        self::assertSame('500', $run['tables']['aggregate_graph_templates_graph'][1]['width']);
        // The push-out ran: it rewrote the value the template owns.
        self::assertSame('', $run['tables']['aggregate_graphs'][0]['gprint_prefix']);
        self::assertSame([1], array_keys($run['messages']));
    }

    public function testChangingOnlyAnItemSavesTheItemsAndPushesOutWithoutTouchingTheTemplateRow(): void
    {
        $this->page('aggregate_form_save', $this->post());
        $this->admin->exec("UPDATE aggregate_graphs SET gprint_prefix = 'dirty' WHERE id = 1");
        $before = $this->snapshot();
        $run = $this->page('aggregate_form_save', $this->post(['agg_skip_9' => 'on']));

        self::assertSame($before['aggregate_graph_templates'], $run['tables']['aggregate_graph_templates']);
        self::assertSame($before['aggregate_graph_templates_graph'], $run['tables']['aggregate_graph_templates_graph']);
        self::assertSame([['5', ''], ['9', 'on']], array_map(static fn(array $row): array => [$row['graph_templates_item_id'], $row['item_skip']], $run['tables']['aggregate_graph_templates_item']));
        self::assertSame('', $run['tables']['aggregate_graphs'][0]['gprint_prefix']);
        self::assertSame([1], array_keys($run['messages']));
    }

    public function testATemplateWithoutAggregateGraphsSavesButReportsTheRegenerationAsFailed(): void
    {
        $run = $this->page('aggregate_form_save', $this->post(['id' => '2', 'name' => 'Agg B2']));

        self::assertSame('Agg B2', $run['tables']['aggregate_graph_templates'][1]['name']);
        self::assertSame(['aggregate_regeneration_failed'], array_keys($run['messages']));
        self::assertSame(['Location: aggregate_templates.php?header=false&action=edit&id=2'], $run['redirects']);
    }

    public function testANewTemplateIsSavedWithItsGraphParametersAndItems(): void
    {
        $run = $this->page('aggregate_form_save', $this->post(['id' => '0', 'name' => 'Agg C', 'agg_skip_5' => 'on', 'agg_total_9' => 'on', 'agg_color_9' => '7']));

        $new = $run['tables']['aggregate_graph_templates'][2];
        self::assertSame(['3', 'Agg C', '1'], [$new['id'], $new['name'], $new['graph_template_id']]);
        self::assertSame(['3'], array_column(array_slice($run['tables']['aggregate_graph_templates_graph'], 2), 'aggregate_template_id'));
        $items = array_values(array_filter($run['tables']['aggregate_graph_templates_item'], static fn(array $row): bool => $row['aggregate_template_id'] === '3'));
        self::assertSame([['5', '1', '0', 'on', ''], ['9', '2', '7', '', 'on']], array_map(static fn(array $row): array => [$row['graph_templates_item_id'], $row['sequence'], $row['color_template'], $row['item_skip'], $row['item_total']], $items));
        // Nothing to regenerate for a new template, which the page reports as a failed regeneration.
        self::assertSame(['aggregate_regeneration_failed'], array_keys($run['messages']));
        self::assertSame(['Location: aggregate_templates.php?header=false&action=edit&id=3'], $run['redirects']);
    }

    public function testBulkDeleteRemovesTemplatesItemsAndGraphParametersAndDetachesTheirGraphs(): void
    {
        $run = $this->page('aggregate_form_actions', ['drp_action' => '1', 'selected_items' => serialize([1])]);

        self::assertSame(['2'], array_column($run['tables']['aggregate_graph_templates'], 'id'));
        self::assertSame(['2'], array_column($run['tables']['aggregate_graph_templates_graph'], 'aggregate_template_id'));
        self::assertSame([], $run['tables']['aggregate_graph_templates_item']);
        // The aggregate graphs stay and stop following a template.
        $graphs = array_column($run['tables']['aggregate_graphs'], null, 'id');
        self::assertSame([['0', ''], ['0', '']], [[$graphs[1]['aggregate_template_id'], $graphs[1]['template_propogation']], [$graphs[2]['aggregate_template_id'], $graphs[2]['template_propogation']]]);
        self::assertSame(['Location: aggregate_templates.php?header=false'], $run['redirects']);
    }

    public function testAnUnreadableOrUnknownSelectionAppliesNoDelete(): void
    {
        $before = $this->snapshot();
        foreach (['not serialized', serialize([[1]]), serialize(['x'])] as $selection) {
            $run = $this->page('aggregate_form_actions', ['drp_action' => '1', 'selected_items' => $selection]);

            self::assertSame($before, $run['tables'], $selection);
            self::assertSame(['Location: aggregate_templates.php?header=false'], $run['redirects']);
        }
        $other = $this->page('aggregate_form_actions', ['drp_action' => '2', 'selected_items' => serialize([1])]);
        self::assertSame($before, $other['tables']);
        // An empty selection and an unknown id delete nothing, and the graphs' member lists are never touched.
        foreach (['', serialize([]), serialize([99])] as $selection) {
            $run = $this->page('aggregate_form_actions', ['drp_action' => '1', 'selected_items' => $selection]);

            self::assertSame($before, $run['tables'], $selection);
            self::assertSame(['Location: aggregate_templates.php?header=false'], $run['redirects']);
        }
    }

    public function testBulkDeleteOfSeveralTemplatesDetachesEveryGraphAndKeepsTheirMembers(): void
    {
        $before = $this->snapshot();
        $run = $this->page('aggregate_form_actions', ['drp_action' => '1', 'selected_items' => serialize([1, 2])]);

        self::assertSame([], $run['tables']['aggregate_graph_templates']);
        self::assertSame([], $run['tables']['aggregate_graph_templates_graph']);
        self::assertSame($before['aggregate_graphs_items'], $run['tables']['aggregate_graphs_items']);
        self::assertSame($before['graph_templates_item'], $run['tables']['graph_templates_item']);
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
            'functions' => ['aggregate_form_save', 'aggregate_form_actions'],
            'post' => $post,
            'get' => [],
            'dump' => self::DUMP,
            'forms' => false,
            'require' => ['lib/api_aggregate.php', 'lib/aggregate.php'],
            'stub' => [],
        ];
        $file = $this->directory . '/scenario.json';
        file_put_contents($file, json_encode($scenario, JSON_THROW_ON_ERROR));
        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'log_errors=0', '-d', 'zend.exception_ignore_args=1', dirname(__DIR__) . '/Fixtures/template-writer-native.php', 'aggregate_templates.php', $file],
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
