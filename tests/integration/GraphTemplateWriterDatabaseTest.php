<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

$applicationLoader = require dirname(__DIR__, 2) . '/include/vendor/autoload.php';
// Keep the database matrix's PHPUnit ahead of application dev dependencies.
$applicationLoader->unregister();
$applicationLoader->register(false);

use Kadupul\Graphing\Application\Port\GraphTemplateAccess;
use Kadupul\Graphing\Infrastructure\Symfony\Controller\LegacyGraphTemplateItemsController;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The old graph item move and remove actions of graph_templates_items.php, which now forwards to
 * LegacyGraphTemplateItemsController, are refused and write nothing to a disposable schema made from cacti.sql: the
 * graph template worker is the only writer (see GraphTemplateEditorWorkerNativeTest, which characterizes what the old
 * page wrote). graph_templates.php itself is a forwarder (GraphTemplateLegacyRoutesTest).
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
    /** @var array<string, list<array<string, string>>> */
    private array $seeded = [];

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
    }

    protected function tearDown(): void
    {
        if (isset($this->schema)) {
            $this->admin->exec('DROP DATABASE IF EXISTS `' . $this->schema . '`');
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
     * Moving and removing items run at /templates/graphs/{id}/items/... through the worker, which checks a revision of
     * the items and the template of the item that this form cannot carry, so the old actions answer 409 and write
     * nothing. What each writes is proved through the worker by GraphTemplateEditorWorkerNativeTest on this same seed.
     */
    public function testTheOldItemActionsAreRefusedBeforeAnyWrite(): void
    {
        $this->seedItems();
        $actor = new Actor(1, 'admin');
        $console = $this->createStub(ConsoleAccess::class);
        $console->method('consoleActor')->willReturn($actor);
        $access = $this->createStub(GraphTemplateAccess::class);
        $access->method('authorize')->willReturn($actor);
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);
        $urls = $this->createMock(UrlGeneratorInterface::class);
        $urls->expects(self::never())->method('generate');
        $controller = new LegacyGraphTemplateItemsController();
        $call = static fn(Request $request) => $controller($request, $console, $access, $urls, $translator);

        foreach (['item_remove', 'item_movedown', 'item_moveup'] as $action) {
            $parameters = ['action' => $action, 'id' => '40', 'graph_template_id' => '4'];
            $post = $call(Request::create('/templates/graphs/items/legacy', 'POST', $parameters));
            self::assertSame(409, $post->getStatusCode(), $action);
            self::assertSame('This Graph Template form has expired. Open Graph Templates again and use the editor.', $post->getContent(), $action);
            self::assertTrue($post->headers->hasCacheControlDirective('private'), $action);
            self::assertTrue($post->headers->hasCacheControlDirective('no-store'), $action);

            $get = $call(Request::create('/templates/graphs/items/legacy', 'GET', $parameters));
            self::assertSame([405, 'GET, HEAD'], [$get->getStatusCode(), $get->headers->get('Allow')], $action);
        }

        self::assertSame($this->seeded, $this->snapshot());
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
}
