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
 * Runs the unchanged bin/legacy-aggregate-graph-editor.php and refuses one of its
 * writes in the database. The old aggregate_graphs.php reported a refused item
 * save and left whatever it had written; the worker must report the refusal and
 * keep every row.
 */
final class AggregateGraphEditorWorkerNativeTest extends TestCase
{
    use NativeWorkerCandidate;

    private const array TABLES = [
        'graph_local' => 'id', 'graph_templates_graph' => 'id', 'graph_templates_item' => 'id', 'aggregate_graphs' => 'id',
        'aggregate_graphs_items' => 'aggregate_graph_id, local_graph_id', 'aggregate_graphs_graph_item' => 'aggregate_graph_id, graph_templates_item_id',
    ];

    public static function setUpBeforeClass(): void
    {
        self::prepareCandidate('aggregate-graph', 'bin/legacy-aggregate-graph-editor.php');
    }

    protected function setUp(): void
    {
        $this->createSchema('kadupul_aggregate_graph_');
        // Aggregate Graph 20 of Graph Template 1 over member Graph 21; template item 5 has no stored settings yet.
        $this->db->exec("REPLACE INTO settings (name, value) VALUES ('auth_method', '1');
            INSERT INTO user_auth (id, username, password, realm, full_name, enabled, policy_graphs, policy_hosts, policy_graph_templates) VALUES (9, 'operator', '', 0, 'Operator', 'on', 1, 1, 1);
            INSERT INTO user_auth_realm (user_id, realm_id) VALUES (9, 8), (9, 5);
            INSERT INTO graph_templates (id, hash, name, multiple, test_source) VALUES (1, '11111111111111111111111111111111', 'Traffic', '', '');
            INSERT INTO graph_local (id, graph_template_id, host_id, snmp_query_id, snmp_index) VALUES (20, 0, 0, 0, ''), (21, 1, 0, 0, '');
            INSERT INTO graph_templates_graph (id, local_graph_id, graph_template_id, title, title_cache, height, width, base_value, image_format_id) VALUES
                (1, 0, 1, 'Traffic', '', 120, 500, 1000, 1), (20, 20, 0, 'Combined', 'Combined', 120, 500, 1000, 1), (21, 21, 1, 'Member', 'Member', 120, 500, 1000, 1);
            INSERT INTO graph_templates_item (id, hash, local_graph_id, graph_template_id, local_graph_template_item_id, task_item_id, graph_type_id, consolidation_function_id, text_format, sequence) VALUES
                (5, '', 0, 1, 0, 0, 4, 1, 'In', 1), (15, '', 21, 1, 5, 0, 4, 1, 'In', 1), (25, '', 20, 0, 0, 0, 4, 1, 'In', 1);
            INSERT INTO aggregate_graphs (id, aggregate_template_id, local_graph_id, title_format, graph_template_id, gprint_prefix, graph_type, total, total_type, total_prefix, order_type, user_id) VALUES (30, 0, 20, 'Combined', 1, '', 0, 1, 0, '', 1, 9);
            INSERT INTO aggregate_graphs_items (aggregate_graph_id, local_graph_id, sequence) VALUES (30, 21, 1)");
    }

    /** @return iterable<string, array{string, string}> the refusing trigger and the worker's answer */
    public static function refusedWrites(): iterable
    {
        // The old page's aggregate_items_save_failed case.
        yield 'the item replacement' => ['BEFORE INSERT ON aggregate_graphs_graph_item', 'regeneration_failed'];
        yield 'the graph header' => ['BEFORE UPDATE ON graph_templates_graph', 'failed'];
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
    private function worker(string $action, array $payload): array
    {
        return $this->runWorker('bin/legacy-aggregate-graph-editor.php', 'KADUPUL_AGGREGATE_GRAPH_RESULT', 9, $action, $payload, 20);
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
