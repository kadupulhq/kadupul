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
 * Runs the unchanged bin/legacy-graph-editor.php for Graph saves and bulk device
 * changes. The cases are those of the removed GraphSaveDependentCallerNativeTest,
 * which ran the old graphs.php: a move carries the Graph's data sources and poller
 * items with it, and a move that may not touch every one of them changes nothing.
 *
 * The old form also posted host_id_prev, and two cases forged it. The payload has
 * no such field: the worker reads the stored device. Those cases send it anyway
 * and expect it to make no difference.
 */
final class GraphEditorDeviceWorkerNativeTest extends TestCase
{
    use NativeWorkerCandidate;

    private const array TABLES = [
        'graph_local' => 'id', 'graph_templates_graph' => 'id', 'graph_templates_item' => 'id', 'data_local' => 'id',
        'data_template_data' => 'id', 'data_template_rrd' => 'id', 'poller_item' => 'local_data_id, rrd_name', 'probe_hooks' => 'code, graphs',
    ];

    public static function setUpBeforeClass(): void
    {
        self::prepareCandidate('graph-editor', 'bin/legacy-graph-editor.php');
        if (self::$candidate !== '') {
            // A plugin of the copy alone, which records the bulk action hook.
            mkdir(self::$candidate . '/plugins/graphprobe', 0700, true);
            file_put_contents(self::$candidate . '/plugins/graphprobe/setup.php', <<<'PHP'
                <?php
                function graphprobe_bottom(array $action): array
                {
                    db_execute_prepared('INSERT INTO probe_hooks (code, graphs) VALUES (?, ?)', [$action[0], implode(',', $action[1])]);

                    return $action;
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
    private function graph(int $graph, int $data, int $rrd, int $item): void
    {
        $this->db->exec("INSERT INTO graph_local (id, host_id, graph_template_id, snmp_query_id, snmp_index) VALUES ($graph, 12, 0, 0, '');
            INSERT INTO graph_templates_graph (id, local_graph_id, graph_template_id, title, title_cache, height, width, base_value, image_format_id) VALUES ($graph + 100, $graph, 0, 'Before', 'Before', 100, 300, 1000, 1);
            INSERT INTO graph_templates_item (id, hash, local_graph_id, graph_template_id, task_item_id, graph_type_id, sequence) VALUES ($item, '', $graph, 0, $rrd, 4, 1);
            INSERT INTO data_local (id, host_id) VALUES ($data, 12);
            INSERT INTO data_template_data (local_data_id, name, name_cache) VALUES ($data, 'Source', 'Source');
            INSERT INTO data_template_rrd (id, hash, local_data_id, data_source_name) VALUES ($rrd, '', $data, 'value');
            INSERT INTO poller_item (local_data_id, host_id, rrd_name, rrd_path) VALUES ($data, 12, 'value', '/fixture/$data.rrd');");
    }

    /** The Graph's revision, with the case applied around the read that the editor made. */
    private function arrange(string $case): string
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
        // Passes the review before the save and fails the one repeated after it.
        yield 'refused on the second review' => ['visible only through its device', 0, null, false];
    }

    #[DataProvider('saves')]
    public function testASaveMovesTheGraphAndItsSourcesTogetherOrNotAtAll(string $case, int $destination, ?int $forged, bool $allowed): void
    {
        $revision = $this->arrange($case);
        $before = $this->state();
        $settings = ['template_spec' => '0', 'host_id' => $destination, 'untemplated' => false, 'graph_fields' => ['title' => 'After'], 'input_values' => []];
        if ($forged !== null) {
            $settings['host_id_prev'] = $forged;
        }
        [$status, $answer] = $this->worker('save', ['settings' => $settings, 'revision' => $revision], 101);

        if (!$allowed) {
            self::assertSame([1, 'denied', []], [$status, $answer['status'], $answer['result']], json_encode($answer, JSON_THROW_ON_ERROR));
            self::assertSame($before, $this->state());

            return;
        }
        self::assertSame([0, 'ok'], [$status, $answer['status']], json_encode($answer, JSON_THROW_ON_ERROR));
        self::assertSame([101, true, $destination], [$answer['result']['id'], $answer['result']['changed'], $answer['result']['host_id']]);
        $this->assertOwners(101, $destination, $destination, 'After');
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

    #[DataProvider('bulkChanges')]
    public function testABulkDeviceChangeKeepsOwnershipOrRefuses(string $case, ?int $destination, bool $allowed): void
    {
        $revision = $this->arrange($case);
        $before = $this->state();
        [$status, $answer] = $this->changeDevice([101 => $revision], $destination);

        if (!$allowed) {
            self::assertSame([1, 'denied', []], [$status, $answer['status'], $answer['result']], json_encode($answer, JSON_THROW_ON_ERROR));
            self::assertSame($before, $this->state());

            return;
        }
        self::assertSame([0, 'ok', ['applied' => 1]], [$status, $answer['status'], $answer['result']], json_encode($answer, JSON_THROW_ON_ERROR));
        $this->assertOwners(101, $destination, $destination, 'Before');
        // Action code 5 is Change Device, as the old page told plugins.
        self::assertSame([['code' => '5', 'graphs' => '101']], $this->state()['probe_hooks']);
    }

    public function testABatchWithOneRefusedGraphChangesNothing(): void
    {
        $this->graph(102, 302, 402, 502);
        $this->db->exec('UPDATE data_local SET host_id = 13 WHERE id = 302; UPDATE poller_item SET host_id = 13 WHERE local_data_id = 302');
        $revisions = [101 => $this->revision(101), 102 => $this->revision(102)];
        $before = $this->state();
        [$status, $answer] = $this->changeDevice($revisions, 0);

        self::assertSame([1, 'denied'], [$status, $answer['status']], json_encode($answer, JSON_THROW_ON_ERROR));
        self::assertSame($before, $this->state());
    }

    public function testAnAllowedBatchMovesEveryGraph(): void
    {
        // The control for the refusal above: the same two Graphs, neither foreign.
        $this->graph(102, 302, 402, 502);
        [$status, $answer] = $this->changeDevice([101 => $this->revision(101), 102 => $this->revision(102)], 0);

        self::assertSame([0, 'ok', ['applied' => 2]], [$status, $answer['status'], $answer['result']], json_encode($answer, JSON_THROW_ON_ERROR));
        $this->assertOwners(101, 0, 0, 'Before');
        $this->assertOwners(102, 0, 0, 'Before');
        self::assertSame([['code' => '5', 'graphs' => '101,102']], $this->state()['probe_hooks']);
    }

    public function testAFailingPluginDoesNotReportASavedChangeAsFailed(): void
    {
        $revision = $this->revision(101);
        // The probe plugin's own statement now fails, after the change is committed.
        $this->db->exec('DROP TABLE probe_hooks');
        [$status, $answer] = $this->changeDevice([101 => $revision], 0);

        self::assertSame([0, 'ok', ['applied' => 1]], [$status, $answer['status'], $answer['result']], json_encode($answer, JSON_THROW_ON_ERROR));
        $this->assertOwners(101, 0, 0, 'Before');
        self::assertStringContainsString('The plugin listener failed after a Graph action was saved', (string) file_get_contents(self::$candidate . '/log/cacti.log'));
    }

    private function assertOwners(int $graph, int $graphDevice, int $sourceDevice, string $title): void
    {
        $data = $graph + 200;
        $row = $this->db->query("SELECT gl.host_id, gtg.title, gtg.title_cache, dl.host_id AS data_host, pi.host_id AS poller_host
            FROM graph_local gl INNER JOIN graph_templates_graph gtg ON gtg.local_graph_id = gl.id
            INNER JOIN data_local dl ON dl.id = $data INNER JOIN poller_item pi ON pi.local_data_id = dl.id
            WHERE gl.id = $graph")->fetch(\PDO::FETCH_ASSOC);
        self::assertSame([(string) $graphDevice, $title, $title, (string) $sourceDevice, (string) $sourceDevice], array_values($row));
    }

    /** The revision the confirmation page is given, read while the Graph is still permitted. */
    private function revision(int $graph): string
    {
        [, $answer] = $this->worker('select', ['operation' => 'change-device', 'ids' => [$graph]]);
        self::assertSame('ok', $answer['status'], json_encode($answer, JSON_THROW_ON_ERROR));

        return $answer['result']['items'][0]['revision'];
    }

    /**
     * @param array<int, string> $revisions
     * @return array{int, array<string, mixed>}
     */
    private function changeDevice(array $revisions, ?int $destination): array
    {
        return $this->worker('apply', ['operation' => 'change-device', 'revisions' => $revisions, 'options' => $destination === null ? [] : ['host_id' => $destination]]);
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
        foreach (self::TABLES as $table => $order) {
            $state[$table] = $this->db->query("SELECT * FROM $table ORDER BY $order")->fetchAll(\PDO::FETCH_ASSOC);
        }

        return $state;
    }
}
