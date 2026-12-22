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
 * Runs the unchanged bin/legacy-graph-create.php for New Graphs, and the graph
 * editor's direct creation. These are the device-access cases the removed
 * DeviceGraphCallerNativeTest ran against graphs_new.php and graphs.php, on
 * stored rows: the refusal of a device must leave nothing behind.
 */
final class GraphCreationWorkerNativeTest extends TestCase
{
    use NativeWorkerCandidate;

    private const array TABLES = [
        'graph_local' => 'id', 'graph_templates_graph' => 'id', 'graph_templates_item' => 'id', 'data_local' => 'id', 'data_template_data' => 'id',
        'data_template_rrd' => 'id', 'host_snmp_query' => 'host_id, snmp_query_id', 'host_snmp_cache' => 'host_id, snmp_query_id, field_name, snmp_index',
        'probe_queries' => 'host_id, snmp_query_id',
    ];

    public static function setUpBeforeClass(): void
    {
        self::prepareCandidate('graph-create', 'bin/legacy-graph-create.php');
        if (self::$candidate !== '') {
            // A plugin of the copy alone. A data input of no built-in type hands its
            // re-index to this hook, which records that the query ran. The hook is
            // called once more after a complete run, then without a result to give.
            mkdir(self::$candidate . '/plugins/queryprobe', 0700, true);
            file_put_contents(self::$candidate . '/plugins/queryprobe/setup.php', <<<'PHP'
                <?php
                function queryprobe_run(array $arguments): array
                {
                    if (array_key_exists('result', $arguments)) {
                        db_execute_prepared('INSERT INTO probe_queries (host_id, snmp_query_id) VALUES (?, ?)', [$arguments['host_id'], $arguments['snmp_query_id']]);
                        $arguments['result'] = true;
                    }

                    return $arguments;
                }
                PHP);
        }
    }

    protected function setUp(): void
    {
        $this->createSchema('kadupul_graph_create_');
        // User 9 may use the console and Graphs and, of the three devices, only the second by name.
        $this->db->exec("CREATE TABLE probe_queries (host_id INT NOT NULL, snmp_query_id INT NOT NULL);
            INSERT INTO plugin_config (directory, name, status, author, webpage, version) VALUES ('queryprobe', 'Query probe', 1, 'Fixture', '', '1.0');
            INSERT INTO plugin_hooks (name, hook, file, `function`, status) VALUES ('queryprobe', 'run_data_query', 'setup.php', 'queryprobe_run', 1);
            REPLACE INTO settings (name, value) VALUES ('auth_method', '1'), ('graph_auth_method', '3');
            INSERT INTO user_auth (id, username, password, realm, full_name, enabled, policy_graphs, policy_hosts, policy_graph_templates) VALUES (9, 'operator', '', 0, 'Operator', 'on', 2, 2, 2);
            INSERT INTO user_auth_realm (user_id, realm_id) VALUES (9, 8), (9, 5);
            INSERT INTO user_auth_perms (user_id, type, item_id) VALUES (9, 3, 12);
            INSERT INTO host (id, description, hostname) VALUES (11, 'A denied device', 'a.invalid'), (12, 'B allowed device', 'b.invalid'), (13, 'C denied device', 'c.invalid');
            INSERT INTO data_input (id, hash, name, input_string, type_id) VALUES (90, '90909090909090909090909090909090', 'Probe input', '', 99);
            INSERT INTO snmp_query (id, hash, xml_path, name, description, graph_template_id, data_input_id) VALUES (7, '77777777777777777777777777777777', '<path_cacti>/resource/snmp_queries/interface.xml', 'Probe query', '', 0, 90);
            INSERT INTO host_snmp_query (host_id, snmp_query_id, reindex_method) VALUES (12, 7, 0), (13, 7, 0);
            INSERT INTO host_snmp_cache (host_id, snmp_query_id, field_name, field_value, snmp_index, oid) VALUES (12, 7, 'ifDescr', 'unchanged', '1', ''), (12, 7, 'ifIndex', '1', '1', ''), (13, 7, 'ifDescr', 'unchanged', '1', ''), (13, 7, 'ifIndex', '1', '1', '');
            INSERT INTO graph_templates (id, hash, name, multiple, test_source) VALUES (5, '55555555555555555555555555555555', 'Native template', '', '');
            INSERT INTO graph_templates_graph (id, local_graph_id, graph_template_id, title, title_cache, height, width, base_value, image_format_id) VALUES (5, 0, 5, 'Template', '', 120, 500, 1000, 1);
            INSERT INTO data_template (id, hash, name) VALUES (3, '33333333333333333333333333333333', 'Source');
            INSERT INTO data_template_data (id, local_data_id, data_template_id, name, name_cache, data_input_id) VALUES (3, 0, 3, 'Source', 'Source', 0);
            INSERT INTO data_template_rrd (id, hash, local_data_id, data_template_id, data_source_name) VALUES (601, '', 0, 3, 'value');
            INSERT INTO graph_templates_item (id, hash, local_graph_id, graph_template_id, task_item_id, graph_type_id, sequence) VALUES (501, '', 0, 5, 601, 4, 1)");
    }

    private function policy(string $case): void
    {
        $change = match ($case) {
            'user' => '',
            'group' => "DELETE FROM user_auth_perms; INSERT INTO user_auth_group (id, name, description, enabled, policy_graphs, policy_hosts, policy_graph_templates) VALUES (1, 'Operators', '', 'on', 2, 2, 2); INSERT INTO user_auth_group_members (group_id, user_id) VALUES (1, 9); INSERT INTO user_auth_group_perms (group_id, type, item_id) VALUES (1, 3, 12)",
            'allow all but two' => 'UPDATE user_auth SET policy_hosts = 1, policy_graphs = 1, policy_graph_templates = 1; DELETE FROM user_auth_perms; INSERT INTO user_auth_perms (user_id, type, item_id) VALUES (9, 3, 11), (9, 3, 13)',
            'no device' => 'DELETE FROM user_auth_perms',
        };
        if ($change !== '') {
            $this->db->exec($change);
        }
    }

    /** @return iterable<string, array{string, int, string}> policy, default device, heading */
    public static function defaultPages(): iterable
    {
        yield 'the alphabetically first device is denied' => ['user', 12, 'B allowed device'];
        yield 'no permitted device' => ['no device', 0, 'New Graphs for None Host Type'];
    }

    #[DataProvider('defaultPages')]
    public function testTheDefaultPageChoosesAPermittedDeviceAndNamesNoOther(string $policy, int $device, string $heading): void
    {
        $this->policy($policy);
        [$status, $answer] = $this->creator('catalog', ['host_explicit' => false], 0);

        self::assertSame([0, 'ok', $device], [$status, $answer['status'], $answer['result']['host_id'] ?? null], json_encode($answer, JSON_THROW_ON_ERROR));
        self::assertStringContainsString($heading, $answer['result']['header']);
        self::assertStringNotContainsString('denied device', json_encode($answer, JSON_THROW_ON_ERROR));
    }

    public function testThePageOfADeniedDeviceIsRefused(): void
    {
        [$status, $answer] = $this->creator('catalog', ['host_explicit' => true], 13);

        self::assertSame([1, 'denied', []], [$status, $answer['status'], $answer['result']], json_encode($answer, JSON_THROW_ON_ERROR));
    }

    /**
     * The old pages served an installation without authentication (auth_method 0)
     * and offered it every device. The migrated workers serve no such actor.
     */
    public function testWithoutAuthenticationNothingIsServedOrCreated(): void
    {
        $this->db->exec("UPDATE settings SET value = '0' WHERE name = 'auth_method'");
        $before = $this->state();
        self::assertSame('denied', $this->creator('catalog', ['host_explicit' => false], 0)[1]['status']);
        self::assertSame('denied', $this->creator('create', ['template_ids' => [5]], 12)[1]['status']);
        self::assertSame($before, $this->state());
    }

    /** @return iterable<string, array{string, int, bool}> policy, device, allowed */
    public static function creations(): iterable
    {
        yield 'permitted device' => ['user', 12, true];
        yield 'foreign device' => ['user', 13, false];
        yield 'None' => ['user', 0, true];
        yield 'permitted through a group' => ['group', 12, true];
        yield 'permitted by an allow-all policy' => ['allow all but two', 12, true];
    }

    #[DataProvider('creations')]
    public function testATemplateGraphIsCreatedOnlyOnAPermittedDevice(string $policy, int $device, bool $allowed): void
    {
        $this->policy($policy);
        $before = $this->state();
        [$status, $answer] = $this->creator('create', ['template_ids' => [5]], $device);

        if (!$allowed) {
            self::assertSame([1, 'denied', []], [$status, $answer['status'], $answer['result']], json_encode($answer, JSON_THROW_ON_ERROR));
            self::assertSame($before, $this->state());

            return;
        }
        self::assertSame([0, 'ok', ['created' => 1, 'prompts' => []]], [$status, $answer['status'], $answer['result']], json_encode($answer, JSON_THROW_ON_ERROR));
        $this->assertCreatedOn($device);
    }

    public function testADeviceBelowZeroIsNoCommand(): void
    {
        $before = $this->state();
        [$status, $answer] = $this->creator('create', ['template_ids' => [5]], -1);

        self::assertSame([1, 'rejected'], [$status, $answer['status']]);
        self::assertSame($before, $this->state());
    }

    public function testATemplateWithPromptsCreatesNothingUntilTheyAreSubmitted(): void
    {
        $this->db->exec("UPDATE graph_templates_graph SET t_title = 'on' WHERE id = 5");
        $before = $this->state();
        [$status, $answer] = $this->creator('create', ['template_ids' => [5]], 12);
        self::assertSame([0, 'ok', 0, ['g_0_5_title']], [$status, $answer['status'], $answer['result']['created'], array_column($answer['result']['prompts'], 'key')], json_encode($answer, JSON_THROW_ON_ERROR));
        self::assertSame($before, $this->state());

        [, $answer] = $this->creator('create', ['template_ids' => [5], 'overrides' => ['g_0_5_title' => 'Chosen'], 'overrides_submitted' => true], 12);
        self::assertSame(1, $answer['result']['created'], json_encode($answer, JSON_THROW_ON_ERROR));
        self::assertSame('Chosen', $this->db->query('SELECT title FROM graph_templates_graph WHERE local_graph_id > 0')->fetchColumn());
    }

    /**
     * Graph template 5 leaves two fields and three inputs of its item to each graph, and data template 3 its name, its
     * state, the upper limit and the output of its item, and four values of data input 90. Graph type 71 of data query 7
     * makes graphs of the same template and has suggested values for the title, the name and the upper limit.
     */
    private function open(): void
    {
        $this->db->exec("UPDATE graph_templates_graph SET t_title = 'on', t_auto_scale = 'on', auto_scale = 'on' WHERE id = 5;
            UPDATE graph_templates_item SET hash = 'a501', color_id = 9, text_format = 'Used', alpha = '80' WHERE id = 501;
            INSERT INTO graph_template_input (id, hash, graph_template_id, name, column_name) VALUES (81, 'b81', 5, 'Text', 'text_format'), (82, 'b82', 5, 'Line color', 'color_id'), (83, 'b83', 5, 'Source', 'task_item_id'), (84, 'b84', 5, 'Opacity', 'alpha'), (85, 'b85', 5, 'Of no item', 'value');
            INSERT INTO graph_template_input_defs (graph_template_input_id, graph_template_item_id) VALUES (81, 501), (82, 501), (83, 501), (84, 501);
            UPDATE data_template_data SET data_input_id = 90, t_name = 'on', name = 'Disk', t_active = 'on', active = 'on', t_rrd_step = 'on' WHERE id = 3;
            UPDATE data_template_rrd SET t_rrd_maximum = 'on', rrd_maximum = '100', t_data_input_field_id = 'on', data_input_field_id = 904, t_rrd_heartbeat = 'on' WHERE id = 601;
            INSERT INTO data_input_fields (id, hash, data_input_id, name, data_name, input_output, update_rra, sequence, type_code, regexp_match, allow_nulls) VALUES
                (901, 'c1', 90, 'Path', 'path', 'in', '', 2, '', '^[^ ]+$', ''), (902, 'c2', 90, 'Community', 'community', 'in', '', 1, 'snmp_community', '', 'on'), (903, 'c3', 90, 'Index value', 'index', 'in', '', 1, 'index_value', '', 'on'),
                (904, 'c4', 90, 'Used', 'used', 'out', 'on', 3, '', '', ''), (905, 'c5', 90, 'Fixed', 'fixed', 'in', '', 4, '', '', 'on'), (906, 'c6', 90, 'Output type', 'output', 'in', '', 5, 'output_type', '', 'on');
            INSERT INTO data_input_data (data_input_field_id, data_template_data_id, t_value, value) VALUES (901, 3, 'on', '/var'), (902, 3, 'on', 'hidden'), (903, 3, 'on', ''), (905, 3, '', 'of the template'), (906, 3, 'on', '');
            INSERT INTO snmp_query_graph (id, hash, snmp_query_id, name, graph_template_id) VALUES (71, 'd71', 7, 'In/Out Bits', 5);
            INSERT INTO snmp_query_graph_rrd (snmp_query_graph_id, data_template_id, data_template_rrd_id, snmp_field_name) VALUES (71, 3, 601, 'ifDescr');
            INSERT INTO snmp_query_graph_sv (hash, snmp_query_graph_id, sequence, field_name, text) VALUES ('e1', 71, 1, 'title', 'Suggested title');
            INSERT INTO snmp_query_graph_rrd_sv (hash, snmp_query_graph_id, data_template_id, sequence, field_name, text) VALUES ('f1', 71, 3, 1, 'name', 'Suggested name'), ('f2', 71, 3, 1, 'rrd_maximum', '1000')");
    }

    /**
     * What New Graphs asks for before it creates the selection.
     *
     * @param array<string, mixed> $selection
     * @return array<string, array<string, mixed>> the prompts, by the key their value is sent back under
     */
    private function prompts(array $selection): array
    {
        $before = $this->state();
        [$status, $answer] = $this->creator('create', $selection, 12);
        self::assertSame([0, 'ok', 0], [$status, $answer['status'], $answer['result']['created'] ?? null], json_encode($answer, JSON_THROW_ON_ERROR));
        self::assertSame($before, $this->state());

        return array_column($answer['result']['prompts'], null, 'key');
    }

    public function testEachValueTheTemplatesLeaveOpenIsOfferedAsTheyHaveIt(): void
    {
        $this->open();
        $prompts = $this->prompts(['template_ids' => [5]]);
        self::assertSame([
            'g_0_5_title' => ['Title (--title) (Native template)', 'text', 'Template'],
            'g_0_5_auto_scale' => ['Auto Scale (Native template)', 'checkbox', 'on'],
            'gi_0_5_84_alpha' => ['Opacity (Native template)', 'choice', '80'],
            'gi_0_5_82_color_id' => ['Line color (Native template)', 'choice', '9'],
            'gi_0_5_81_text_format' => ['Text (Native template)', 'text', 'Used'],
            'd_0_5_3_name' => ['Name (Source)', 'text', 'Disk'],
            'd_0_5_3_active' => ['Data Source Active (Source)', 'checkbox', 'on'],
            'di_0_5_3_601_rrd_maximum' => ['Maximum Value ("U" for No Maximum) (value)', 'text', '100'],
            'di_0_5_3_601_data_input_field_id' => ['Output Field (value)', 'choice', '904'],
            'c_0_5_3_903' => ['Index value (Source)', 'text', ''],
            'c_0_5_3_901' => ['Path (Source)', 'text', '/var'],
            'c_0_5_3_906' => ['Output type (Source)', 'text', ''],
        ], array_map(static fn(array $prompt): array => [$prompt['label'], $prompt['kind'], $prompt['value']], $prompts));
        self::assertSame(['0' => 'Not Selected', '904' => 'used - Used'], $prompts['di_0_5_3_601_data_input_field_id']['choices']);
        // A stored value that no list offers stays the selected one.
        self::assertSame(['#80', 'None'], [$prompts['gi_0_5_84_alpha']['choices']['80'], $prompts['gi_0_5_82_color_id']['choices']['0']]);
        self::assertSame([[], 255], [$prompts['g_0_5_title']['choices'], $prompts['g_0_5_title']['max_length']]);
        self::assertStringNotContainsString('hidden', json_encode($prompts, JSON_THROW_ON_ERROR), 'the community of the device');
    }

    public function testADataQueryFillsTheValuesItSuggestsItself(): void
    {
        $this->open();
        $selection = ['queries' => [7 => ['graph_type_id' => 71, 'indexes' => [md5('1')]]]];
        self::assertSame(['g_7_5_auto_scale', 'gi_7_5_84_alpha', 'gi_7_5_82_color_id', 'gi_7_5_81_text_format', 'd_7_5_3_active', 'di_7_5_3_601_data_input_field_id', 'c_7_5_3_901'], array_keys($this->prompts($selection)));
    }

    /** @return iterable<string, array{string, array<string, mixed>, array{string, string, string}}> key prefix, selection, the title, name and upper limit of the new graph */
    public static function untouchedForms(): iterable
    {
        yield 'a template' => ['0', ['template_ids' => [5]], ['Template', 'Disk', '100']];
        yield 'a data query' => ['7', ['queries' => [7 => ['graph_type_id' => 71, 'indexes' => [md5('1')]]]], ['Suggested title', 'Suggested name', '1000']];
    }

    /**
     * @param array<string, mixed> $selection
     * @param array{string, string, string} $names
     */
    #[DataProvider('untouchedForms')]
    public function testAnUntouchedFormKeepsTheValuesOfTheTemplates(string $prefix, array $selection, array $names): void
    {
        $this->open();
        $values = array_column($this->prompts($selection), 'value', 'key');
        [$status, $answer] = $this->creator('create', $selection + ['overrides' => $values, 'overrides_submitted' => true], 12);
        self::assertSame([0, ['created' => 1, 'prompts' => []]], [$status, $answer['result']], json_encode($answer, JSON_THROW_ON_ERROR));
        self::assertSame([$names[0], 'on', '9', 'Used', '80', $names[1], 'on', $names[2], '904', '/var', 'of the template'], array_values($this->created()));

        // What the user enters is stored instead, and an unchecked box clears its field.
        $values = ["g_{$prefix}_5_auto_scale" => '', "gi_{$prefix}_5_82_color_id" => '7', "gi_{$prefix}_5_81_text_format" => 'Mine', "d_{$prefix}_5_3_active" => '', "c_{$prefix}_5_3_901" => '/srv'] + $values;
        $this->db->exec('DELETE FROM graph_local; DELETE FROM data_local; DELETE FROM data_template_data WHERE local_data_id > 0; DELETE FROM data_template_rrd WHERE local_data_id > 0');
        [, $answer] = $this->creator('create', $selection + ['overrides' => $values, 'overrides_submitted' => true], 12);
        self::assertSame(['created' => 1, 'prompts' => []], $answer['result'], json_encode($answer, JSON_THROW_ON_ERROR));
        self::assertSame([$names[0], '', '7', 'Mine', '80', $names[1], '', $names[2], '904', '/srv', 'of the template'], array_values($this->created()));
    }

    /** @return array<string, ?string> the values of the graph created last that the templates leave open */
    private function created(): array
    {
        return $this->db->query('SELECT gtg.title, gtg.auto_scale, gti.color_id, gti.text_format, gti.alpha, dtd.name, dtd.active, dtr.rrd_maximum, dtr.data_input_field_id, path.value AS path, fixed.value AS fixed
            FROM graph_local gl INNER JOIN graph_templates_graph gtg ON gtg.local_graph_id = gl.id INNER JOIN graph_templates_item gti ON gti.local_graph_id = gl.id
            INNER JOIN data_template_rrd dtr ON dtr.id = gti.task_item_id INNER JOIN data_template_data dtd ON dtd.local_data_id = dtr.local_data_id
            INNER JOIN data_input_data path ON path.data_template_data_id = dtd.id AND path.data_input_field_id = 901 INNER JOIN data_input_data fixed ON fixed.data_template_data_id = dtd.id AND fixed.data_input_field_id = 905
            ORDER BY gl.id DESC LIMIT 1')->fetch(\PDO::FETCH_ASSOC);
    }

    public function testAValueTheDataInputRefusesCreatesNothing(): void
    {
        $this->open();
        $before = $this->state();
        [$status, $answer] = $this->creator('create', ['template_ids' => [5], 'overrides' => ['c_0_5_3_901' => 'no path'], 'overrides_submitted' => true], 12);
        self::assertSame([1, 'rejected', 'Unable to create Graphs with the submitted values.'], [$status, $answer['status'], $answer['result']['message'] ?? null], json_encode($answer, JSON_THROW_ON_ERROR));
        self::assertSame($before, $this->state());
    }

    /** @return iterable<string, array{int, string}> */
    public static function queryReloads(): iterable
    {
        yield 'permitted device' => [12, 'ok'];
        yield 'foreign device' => [13, 'denied'];
        yield 'None' => [0, 'denied'];
        yield 'below zero' => [-1, 'rejected'];
    }

    #[DataProvider('queryReloads')]
    public function testADataQueryRunsOnlyForAPermittedDevice(int $device, string $expected): void
    {
        $before = $this->state();
        [, $answer] = $this->creator('reload_query', ['query_id' => 7], $device);

        self::assertSame($expected, $answer['status'], json_encode($answer, JSON_THROW_ON_ERROR));
        if ($expected === 'ok') {
            self::assertSame([['host_id' => '12', 'snmp_query_id' => '7']], $this->state()['probe_queries']);
            // The interfaces are sorted by their number. The other device's query and cache are left alone.
            self::assertSame(['ifIndex', ''], array_column($this->state()['host_snmp_query'], 'sort_field'));
            $other = static fn(array $state): array => array_map(static fn(string $table): array => array_values(array_filter($state[$table], static fn(array $row): bool => $row['host_id'] === '13')), ['host_snmp_query', 'host_snmp_cache']);
            self::assertSame([1, 2], array_map(count(...), $other($before)));
            self::assertSame($other($before), $other($this->state()));

            return;
        }
        self::assertSame($before, $this->state());
    }

    /** @return iterable<string, array{string}> */
    public static function failedQueryRuns(): iterable
    {
        // The library catches the refusal, writes it to the log and answers false.
        yield 'the database refuses a statement' => ["CREATE TRIGGER refuse_reindex BEFORE UPDATE ON host_snmp_query FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused'"];
        yield 'nothing answers the query' => ["UPDATE plugin_hooks SET status = 0 WHERE name = 'queryprobe'"];
    }

    #[DataProvider('failedQueryRuns')]
    public function testADataQueryRunThatDidNotCompleteIsNoSuccess(string $change): void
    {
        $this->db->exec($change);
        $before = $this->state();
        [$status, $answer] = $this->creator('reload_query', ['query_id' => 7], 12);

        self::assertSame([1, 'failed'], [$status, $answer['status']], json_encode($answer, JSON_THROW_ON_ERROR));
        self::assertSame($before, $this->state());
    }

    public function testADataQueryTheDeviceDoesNotHaveIsNotRun(): void
    {
        $this->db->exec('DELETE FROM host_snmp_query WHERE host_id = 12');
        [$status, $answer] = $this->creator('reload_query', ['query_id' => 7], 12);

        self::assertSame([1, 'not_found', ['message' => 'Data Query is not associated with the selected Device.']], [$status, $answer['status'], $answer['result']]);
        self::assertSame([], $this->state()['probe_queries']);
    }

    /** @return iterable<string, array{int, bool}> */
    public static function directCreations(): iterable
    {
        yield 'permitted device' => [12, true];
        yield 'foreign device' => [13, false];
        yield 'None' => [0, true];
        yield 'below zero' => [-1, false];
    }

    #[DataProvider('directCreations')]
    public function testTheGraphEditorCreatesFromATemplateOnlyOnAPermittedDevice(int $device, bool $allowed): void
    {
        $before = $this->state();
        [$status, $answer] = $this->runWorker('bin/legacy-graph-editor.php', 'KADUPUL_GRAPH_EDITOR_RESULT', 9, 'save', ['settings' => ['template_spec' => '5', 'host_id' => $device], 'revision' => ''], 0);

        if (!$allowed) {
            self::assertSame([1, 'denied', []], [$status, $answer['status'], $answer['result']], json_encode($answer, JSON_THROW_ON_ERROR));
            self::assertSame($before, $this->state());

            return;
        }
        self::assertSame([0, 'ok', $device], [$status, $answer['status'], $answer['result']['host_id'] ?? null], json_encode($answer, JSON_THROW_ON_ERROR));
        $this->assertCreatedOn($device);
    }

    /** One graph and its one data source, both on the device. */
    private function assertCreatedOn(int $device): void
    {
        $state = $this->state();
        self::assertSame([(string) $device], array_column($state['graph_local'], 'host_id'));
        self::assertSame([(string) $device], array_column($state['data_local'], 'host_id'));
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{int, array<string, mixed>}
     */
    private function creator(string $action, array $payload, int $device): array
    {
        return $this->runWorker('bin/legacy-graph-create.php', 'KADUPUL_GRAPH_CREATE_RESULT', 9, $action, $payload, $device);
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
