<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

require_once __DIR__ . '/NativeWorkerCandidate.php';
require_once __DIR__ . '/UnremovableWorkerBuffer.php';

use Kadupul\Graphing\Domain\GraphCreationPreference;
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
    use UnremovableWorkerBuffer;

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

                function queryprobe_save(): void
                {
                    foreach (['api_data_source', 'api_graph', 'data_query', 'html_graph', 'sort', 'template', 'utility'] as $library) {
                        require_once $GLOBALS['config']['library_path'] . "/$library.php";
                    }
                    $_SESSION['sess_user_id'] = 9;
                    set_request_var('selected_graphs_array', serialize(['cg' => [5 => [5 => true]]]));
                    $saved = host_new_graphs_save(13);
                    unset_request_var('selected_graphs_array');
                    db_execute_prepared('INSERT INTO probe_queries (host_id, snmp_query_id) VALUES (13, ?)', [$saved === false ? 0 : 1]);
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

    public function testNothingIsSavedForADeniedDeviceWhoeverAsks(): void
    {
        $before = $this->state();
        // A caller that did not check the device, which the worker does before it saves.
        $this->db->exec("INSERT INTO plugin_hooks (name, hook, file, `function`, status) VALUES ('queryprobe', 'config_form', 'setup.php', 'queryprobe_save', 1)");
        self::assertSame('ok', $this->creator('catalog', ['host_explicit' => true], 12)[1]['status']);

        $state = $this->state();
        self::assertSame([['host_id' => '13', 'snmp_query_id' => '0']], $state['probe_queries']);
        self::assertSame($before, array_replace($state, ['probe_queries' => []]));
        self::assertStringContainsString('Graph creation rejected for a device the current user cannot access.', (string) file_get_contents(self::$candidate . '/log/cacti.log'));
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
     * state, the upper limit and the output of its item, and six values of data input 90, two of them credentials. The
     * device supplies the host name. Graph type 71 of data query 7 makes graphs of the same template and has suggested
     * values for the title, the name and the upper limit.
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
                (901, 'c1', 90, 'Path', 'path', 'in', '', 2, '', '^[^ ]+$', ''), (902, 'c2', 90, 'Community', 'community', 'in', '', 1, 'snmp_community', '^[a-z]+$', ''), (903, 'c3', 90, 'Index value', 'index', 'in', '', 1, 'index_value', '', 'on'),
                (904, 'c4', 90, 'Used', 'used', 'out', 'on', 3, '', '', ''), (905, 'c5', 90, 'Fixed', 'fixed', 'in', '', 4, '', '', 'on'), (906, 'c6', 90, 'Output type', 'output', 'in', '', 5, 'output_type', '', 'on'), (907, 'c7', 90, 'Host name', 'host', 'in', '', 6, 'hostname', '', ''), (908, 'c8', 90, 'Login', 'api_password', 'in', '', 7, '', '', 'on'), (909, 'c9', 90, 'Port', 'port', 'in', '', 8, 'snmp_port', '', 'on');
            INSERT INTO data_input_data (data_input_field_id, data_template_data_id, t_value, value) VALUES (901, 3, 'on', '/var'), (902, 3, 'on', 'hidden'), (903, 3, 'on', ''), (905, 3, '', 'of the template'), (906, 3, 'on', ''), (907, 3, '', ''), (908, 3, 'on', ''), (909, 3, 'on', '1161');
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
            'c_0_5_3_902' => ['Community (Source)', 'credential', ''],
            'c_0_5_3_903' => ['Index value (Source)', 'text', ''],
            'c_0_5_3_901' => ['Path (Source)', 'text', '/var'],
            'c_0_5_3_906' => ['Output type (Source)', 'text', ''],
            'c_0_5_3_908' => ['Login (Source)', 'credential', ''],
            'c_0_5_3_909' => ['Port (Source)', 'text', '1161'],
        ], array_map(static fn(array $prompt): array => [$prompt['label'], $prompt['kind'], $prompt['value']], $prompts));
        // The page says which credential the template has, and nothing more of it.
        self::assertSame(['c_0_5_3_902'], array_keys(array_filter($prompts, static fn(array $prompt): bool => $prompt['stored'])));
        self::assertStringNotContainsString('hidden', json_encode($prompts, JSON_THROW_ON_ERROR));
        self::assertSame(['0' => 'Not Selected', '904' => 'used - Used'], $prompts['di_0_5_3_601_data_input_field_id']['choices']);
        // A stored value that no list offers stays the selected one.
        self::assertSame(['#80', 'None'], [$prompts['gi_0_5_84_alpha']['choices']['80'], $prompts['gi_0_5_82_color_id']['choices']['0']]);
        self::assertSame([[], 255], [$prompts['g_0_5_title']['choices'], $prompts['g_0_5_title']['max_length']]);

    }

    public function testADataQueryFillsTheValuesItSuggestsItself(): void
    {
        $this->open();
        $selection = ['queries' => [7 => ['graph_type_id' => 71, 'indexes' => [md5('1')]]]];
        self::assertSame(['g_7_5_auto_scale', 'gi_7_5_84_alpha', 'gi_7_5_82_color_id', 'gi_7_5_81_text_format', 'd_7_5_3_active', 'di_7_5_3_601_data_input_field_id', 'c_7_5_3_902', 'c_7_5_3_901', 'c_7_5_3_908', 'c_7_5_3_909'], array_keys($this->prompts($selection)));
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
        self::assertSame([$names[0], 'on', '9', 'Used', '80', $names[1], 'on', $names[2], '904', '/var', 'of the template', 'hidden', 'b.invalid', '', '1161'], array_values($this->created()));

        // What the user enters is stored instead, and an unchecked box clears its field.
        $values = ["c_{$prefix}_5_3_902" => 'mine', "c_{$prefix}_5_3_908" => 'entered', "c_{$prefix}_5_3_909" => '',"g_{$prefix}_5_auto_scale" => '', "gi_{$prefix}_5_82_color_id" => '7', "gi_{$prefix}_5_81_text_format" => 'Mine', "d_{$prefix}_5_3_active" => '', "c_{$prefix}_5_3_901" => '/srv'] + $values;
        $this->db->exec('DELETE FROM graph_local; DELETE FROM data_local; DELETE FROM data_template_data WHERE local_data_id > 0; DELETE FROM data_template_rrd WHERE local_data_id > 0');
        [, $answer] = $this->creator('create', $selection + ['overrides' => $values, 'overrides_submitted' => true], 12);
        self::assertSame(['created' => 1, 'prompts' => []], $answer['result'], json_encode($answer, JSON_THROW_ON_ERROR));
        self::assertSame([$names[0], '', '7', 'Mine', '80', $names[1], '', $names[2], '904', '/srv', 'of the template', 'mine', 'b.invalid', 'entered', ''], array_values($this->created()));
    }

    /** @return array<string, ?string> the values of the graph created last that the templates leave open */
    private function created(): array
    {
        return $this->db->query('SELECT gtg.title, gtg.auto_scale, gti.color_id, gti.text_format, gti.alpha, dtd.name, dtd.active, dtr.rrd_maximum, dtr.data_input_field_id, path.value AS path, fixed.value AS fixed, community.value AS community, host.value AS host, login.value AS login, port.value AS port
            FROM graph_local gl INNER JOIN graph_templates_graph gtg ON gtg.local_graph_id = gl.id INNER JOIN graph_templates_item gti ON gti.local_graph_id = gl.id
            INNER JOIN data_template_rrd dtr ON dtr.id = gti.task_item_id INNER JOIN data_template_data dtd ON dtd.local_data_id = dtr.local_data_id
            INNER JOIN data_input_data path ON path.data_template_data_id = dtd.id AND path.data_input_field_id = 901 INNER JOIN data_input_data fixed ON fixed.data_template_data_id = dtd.id AND fixed.data_input_field_id = 905
            INNER JOIN data_input_data community ON community.data_template_data_id = dtd.id AND community.data_input_field_id = 902 INNER JOIN data_input_data host ON host.data_template_data_id = dtd.id AND host.data_input_field_id = 907
            INNER JOIN data_input_data login ON login.data_template_data_id = dtd.id AND login.data_input_field_id = 908 INNER JOIN data_input_data port ON port.data_template_data_id = dtd.id AND port.data_input_field_id = 909
            ORDER BY gl.id DESC LIMIT 1')->fetch(\PDO::FETCH_ASSOC);
    }

    public function testAValueTheDataInputRefusesCreatesNothingAndIsLoggedUnlessItIsACredential(): void
    {
        $this->open();
        $log = self::$candidate . '/log/refused-values.log';
        $this->db->prepare("REPLACE INTO settings (name, value) VALUES ('log_validation', 'on'), ('log_destination', '1'), ('path_cactilog', ?)")->execute([$log]);
        $asked = $this->prompts(['template_ids' => [5]]);
        $before = $this->state();
        foreach (['901' => ['no path', 'no path', []], '902' => ['SECRET 1', '', ['c_0_5_3_902']]] as $field => [$value, $shown, $retype]) {
            [$status, $answer] = $this->creator('create', ['template_ids' => [5], 'overrides' => ['g_0_5_title' => 'Chosen', "c_0_5_3_$field" => $value], 'overrides_submitted' => true], 12);
            self::assertSame([1, 'rejected', 'Unable to create Graphs with the submitted values.', ["c_0_5_3_$field"], $retype], [$status, $answer['status'], $answer['result']['message'], $answer['result']['refused'], $answer['result']['retype']], json_encode($answer, JSON_THROW_ON_ERROR));
            // The same values are asked for again, with the answers.
            $again = $asked;
            $again['g_0_5_title']['value'] = 'Chosen';
            $again["c_0_5_3_$field"]['value'] = $shown;
            self::assertSame($again, array_column($answer['result']['prompts'], null, 'key'));
            self::assertStringNotContainsString('SECRET', json_encode($answer, JSON_THROW_ON_ERROR));
        }
        // A credential is not sent back, so one that was answered has to be typed again; one left blank does not.
        [, $answer] = $this->creator('create', ['template_ids' => [5], 'overrides' => ['c_0_5_3_901' => 'no path', 'c_0_5_3_902' => 'typed', 'c_0_5_3_908' => ''], 'overrides_submitted' => true], 12);
        self::assertSame([['c_0_5_3_901'], ['c_0_5_3_902']], [$answer['result']['refused'], $answer['result']['retype']], json_encode($answer, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('typed', json_encode($answer, JSON_THROW_ON_ERROR));
        self::assertSame($before, $this->state());
        $logged = (string) file_get_contents($log);
        unlink($log);
        self::assertStringContainsString("Variable 'c_0_5_3_901' with Value 'no path'", $logged);
        self::assertStringContainsString("Variable 'c_0_5_3_902'", $logged);
        self::assertStringNotContainsString('SECRET', $logged);
    }

    public function testOnlyWhatTheTemplatesLeaveOpenIsTakenFromThePage(): void
    {
        $this->open();
        [$status, $answer] = $this->creator('create', ['template_ids' => [5], 'overrides' => ['c_0_5_3_909' => '1200', 'c_0_5_3_905' => 'posted', 'g_0_5_height' => '900', 'd_0_5_3_rrd_step' => '60', 'c_0_5_3_901' => ['/tmp']], 'overrides_submitted' => true], 12);
        self::assertSame([0, 1], [$status, $answer['result']['created'] ?? null], json_encode($answer, JSON_THROW_ON_ERROR));
        $created = $this->created();
        self::assertSame(['1200', 'of the template', '/var'], [$created['port'], $created['fixed'], $created['path']]);
        $settings = fn(string $graph, string $source): array => $this->db->query("SELECT gtg.height, dtd.rrd_step FROM graph_templates_graph gtg, data_template_data dtd WHERE gtg.$graph AND dtd.$source")->fetchAll(\PDO::FETCH_NUM);
        self::assertSame($settings('id = 5', 'id = 3'), $settings('local_graph_id > 0', 'local_data_id > 0'));
    }

    /** @return iterable<string, array{string, string, string, bool}> */
    public static function customFields(): iterable
    {
        yield 'type of an SNMP field' => ['Text', 'text', 'snmp_auth_passphrase', true];
        yield 'name of a token' => ['API Token', 'text', '', true];
        yield 'variable of a secret' => ['Text', 'client_secret', '', true];
        yield 'user name' => ['Text', 'snmp_username', '', true];
        yield 'name in two words' => ['Private Key', 'text', '', true];
        yield 'port' => ['Port', 'port', 'snmp_port', false];
    }

    #[DataProvider('customFields')]
    public function testACredentialIsKnownByItsTypeOrEitherName(string $name, string $variable, string $type, bool $credential): void
    {
        $this->open();
        $this->db->prepare('UPDATE data_input_fields SET name = ?, data_name = ?, type_code = ? WHERE id = 909')->execute([$name, $variable, $type]);
        $prompt = $this->prompts(['template_ids' => [5]])['c_0_5_3_909'];
        self::assertSame($credential ? ['credential', '', true] : ['text', '1161', false], [$prompt['kind'], $prompt['value'], $prompt['stored']]);
    }

    public function testTheTraceOfDataSourcesHoldsNoCredential(): void
    {
        $this->open();
        $log = self::$candidate . '/log/trace.log';
        $this->db->prepare("REPLACE INTO settings (name, value) VALUES ('data_source_trace', 'on'), ('log_destination', '1'), ('path_cactilog', ?)")->execute([$log]);
        $this->db->exec("UPDATE graph_templates SET test_source = 'on' WHERE id = 5; UPDATE data_template_rrd SET hash = 'r601' WHERE id = 601");
        $this->creator('create', ['template_ids' => [5], 'overrides' => ['c_0_5_3_902' => 'typed', 'c_0_5_3_908' => 'secret'], 'overrides_submitted' => true], 12);
        $logged = (string) file_get_contents($log);
        unlink($log);
        self::assertStringContainsString('DSTRACE Data source trace omitted, as it can hold credentials', $logged);
        self::assertDoesNotMatchRegularExpression('/hidden|typed|secret/', $logged);
    }

    /**
     * The page of device 12 with data query 7, whose definition is a copy of the interface one with another order.
     *
     * @param list<string> $indexes
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    private function page(array $filters = [], array $indexes = [], string $order = 'numeric'): array
    {
        if ($indexes !== []) {
            $xml = file_get_contents(self::$candidate . '/resource/snmp_queries/interface.xml');
            file_put_contents(self::$candidate . "/resource/snmp_queries/probe_$order.xml", str_replace('<index_order_type>numeric<', "<index_order_type>$order<", $xml, $replaced));
            self::assertSame(1, $replaced);
            $this->db->exec("UPDATE snmp_query SET xml_path = '<path_cacti>/resource/snmp_queries/probe_$order.xml' WHERE id = 7; DELETE FROM host_snmp_cache WHERE host_id = 12");
            $row = $this->db->prepare("INSERT INTO host_snmp_cache (host_id, snmp_query_id, field_name, field_value, snmp_index, oid) VALUES (12, 7, 'ifIndex', ?, ?, ''), (12, 7, 'ifDescr', ?, ?, '')");
            foreach ($indexes as $index) {
                $row->execute([$index, $index, "port $index", $index]);
            }
        }
        [$status, $answer] = $this->creator('catalog', ['host_explicit' => true] + $filters, 12);
        self::assertSame([0, 'ok'], [$status, $answer['status']], json_encode([$filters, $answer], JSON_THROW_ON_ERROR));

        return $answer['result'];
    }

    /** @return iterable<string, array{string, list<string>, list<string>}> */
    public static function indexOrders(): iterable
    {
        yield 'numeric' => ['numeric', ['10', '9', '100'], ['9', '10', '100']];
        yield 'alphabetic' => ['alphabetic', ['10', '9', '100'], ['10', '100', '9']];
        // By address, not by its text.
        yield 'natural' => ['natural', ['10.0.0.10', '10.0.0.9', '9.0.0.1'], ['9.0.0.1', '10.0.0.9', '10.0.0.10']];
        yield 'any other' => ['alphanumeric', ['b', 'a'], ['a', 'b']];
    }

    /**
     * @param list<string> $indexes
     * @param list<string> $expected
     */
    #[DataProvider('indexOrders')]
    public function testTheRowsOfADataQueryFollowItsOrder(string $order, array $indexes, array $expected): void
    {
        $query = $this->page([], $indexes, $order)['data_queries'][0];
        self::assertSame($expected, self::shown($query));
        self::assertSame(array_map(md5(...), $expected), array_column($query['rows'], 'encoded_index'));
    }

    /**
     * @param array<string, mixed> $query
     * @return list<string> the index in each row
     */
    private static function shown(array $query): array
    {
        return array_map(static fn(array $row): string => $row['cells'][0], $query['rows']);
    }

    public function testADataQueryIsListedByPageAndFilter(): void
    {
        $indexes = array_map(strval(...), range(1, 12));
        $seen = [];
        foreach ([[1, true], [2, true], [3, false]] as [$page, $next]) {
            $query = $this->page(['rows' => 5, 'query_pages' => [7 => $page]], $page === 1 ? $indexes : [])['data_queries'][0];
            self::assertSame([$page, $next], [$query['page'], $query['has_next']]);
            $seen = [...$seen, ...self::shown($query)];
        }
        self::assertSame($indexes, $seen);
        // Past the last page, for example after a reload with fewer rows, the list starts again.
        $query = $this->page(['rows' => 5, 'query_pages' => [7 => 9]])['data_queries'][0];
        self::assertSame([1, true, ['1', '2', '3', '4', '5']], [$query['page'], $query['has_next'], self::shown($query)]);
        $query = $this->page(['rows' => 5, 'filter' => 'nothing', 'query_pages' => [7 => 9]])['data_queries'][0];
        self::assertSame([1, false, []], [$query['page'], $query['has_next'], $query['rows']]);

        foreach ([['port 1', ['1', '10', '11', '12']], ['port 12', ['12']], ["' OR 1", []]] as [$filter, $expected]) {
            $page = $this->page(['filter' => $filter]);
            self::assertSame([$filter, $expected, false], [$page['filter'], self::shown($page['data_queries'][0]), $page['data_queries'][0]['xml_error']]);
        }
        // Without a number of rows the user's own page size counts, and without that the one of the installation.
        $this->db->exec("REPLACE INTO settings (name, value) VALUES ('num_rows_table', '11')");
        self::assertSame([11, true], [$this->page()['effective_rows'], $this->page()['data_queries'][0]['has_next']]);
        $this->db->exec("REPLACE INTO settings_user (user_id, name, value) VALUES (9, 'num_rows_table', '20')");
        self::assertSame([20, false], [$this->page()['effective_rows'], $this->page()['data_queries'][0]['has_next']]);
    }

    public function testTheListShowsWhatTheDeviceHasAndWhatIsCreated(): void
    {
        $this->open();
        $this->db->exec("INSERT INTO graph_templates (id, hash, name, multiple, test_source) VALUES (6, 'a6', 'Memory', '', ''), (8, 'a8', 'Many times', 'on', ''), (10, 'a10', 'Not on the device', '', '');
            INSERT INTO host_graph (host_id, graph_template_id) VALUES (12, 6), (12, 8);
            INSERT INTO host_template (id, hash, name) VALUES (4, 'h4', 'Router'); UPDATE host SET host_template_id = 4 WHERE id = 12;
            INSERT INTO snmp_query_graph (id, hash, snmp_query_id, name, graph_template_id) VALUES (72, 'd72', 7, 'Errors', 5);
            INSERT INTO graph_local (id, graph_template_id, host_id, snmp_query_id, snmp_query_graph_id, snmp_index) VALUES (301, 6, 12, 0, 0, ''), (302, 8, 12, 0, 0, ''), (303, 5, 12, 7, 71, '1'), (304, 5, 13, 7, 72, '1')");
        $page = $this->page([], ['1', '2']);
        self::assertSame(['New Graphs for [ B allowed device ] (b.invalid Router)', -2], [$page['header'], $page['graph_type']]);
        self::assertSame([0, 12], array_column($page['devices'], 'id'));
        self::assertSame([-2 => 'All', -1 => 'Graph Template Based', 7 => 'Probe query'], array_column($page['graph_types'], 'name', 'id'));
        // A template that a data query uses or that the device has already is not offered again, unless it may be used many times.
        self::assertSame(['Many times', 'Not on the device'], array_column($page['available_templates'], 'name'));
        self::assertSame([['id' => 8, 'name' => 'Many times', 'created' => false], ['id' => 6, 'name' => 'Memory', 'created' => true]], $page['host_templates']);
        $query = $page['data_queries'][0];
        self::assertSame([[['id' => 72, 'name' => 'Errors'], ['id' => 71, 'name' => 'In/Out Bits']], 72], [$query['graph_types'], $query['selected_graph_type']]);
        self::assertSame([false, false], array_column($query['rows'], 'created'), 'the other device has the graph of this type');

        // The type that the user made the default, and the rows that have a graph of it.
        foreach ([['71', 71, [true, false]], ['99', 72, [false, false]]] as [$stored, $selected, $created]) {
            $this->db->exec("REPLACE INTO settings_user (user_id, name, value) VALUES (9, 'default_sgg_7', '$stored')");
            $query = $this->page()['data_queries'][0];
            self::assertSame([$selected, $created], [$query['selected_graph_type'], array_column($query['rows'], 'created')], "default type $stored");
        }
        self::assertSame(['Memory'], array_column($this->page(['filter' => 'emo'])['host_templates'], 'name'));
    }

    public function testTheGraphTypeLimitsTheListAndIsRemembered(): void
    {
        $lists = fn(array $filters = []): array => array_map(static fn(mixed $value): mixed => is_array($value) ? $value !== [] : $value, array_intersect_key($this->page($filters), ['graph_type' => 0, 'available_templates' => 0, 'data_queries' => 0]));
        $all = ['graph_type' => -2, 'available_templates' => true, 'data_queries' => true];
        self::assertSame($all, $lists());
        self::assertSame(['graph_type' => -1, 'available_templates' => true, 'data_queries' => false], $lists(['graph_type' => -1]));
        self::assertSame(['graph_type' => 7, 'available_templates' => false, 'data_queries' => true], $lists(['graph_type' => 7]));
        self::assertSame($all, $lists(['graph_type' => 8]), 'a data query the device does not have');
        foreach (['7' => 7, '-1' => -1, '0' => -2, '-3' => -2] as $stored => $expected) {
            $this->db->exec("REPLACE INTO settings_user (user_id, name, value) VALUES (9, 'graph_type', '$stored')");
            self::assertSame($expected, $lists()['graph_type'], "stored graph type $stored");
        }
        // One query of two.
        $this->db->exec("INSERT INTO snmp_query (id, hash, xml_path, name, description, graph_template_id, data_input_id) VALUES (8, '8', '<path_cacti>/resource/snmp_queries/missing.xml', 'Broken query', '', 0, 90); INSERT INTO host_snmp_query (host_id, snmp_query_id) VALUES (12, 8)");
        self::assertSame([['Broken query', true, []], ['Probe query', false, ['unchanged']]], array_map(static fn(array $query): array => [$query['name'], $query['xml_error'], array_map(static fn(array $row): string => $row['cells'][1], $query['rows'])], $this->page(['graph_type' => -2])['data_queries']));
        self::assertSame(['Probe query'], array_column($this->page(['graph_type' => 7])['data_queries'], 'name'));
    }

    public function testEachSelectedRowOfADataQueryGetsItsGraph(): void
    {
        $this->open();
        $this->page([], ['1', '2', '3']);
        $selection = ['queries' => [7 => ['graph_type_id' => 71, 'indexes' => [md5('3'), md5('1')]]]];
        [, $answer] = $this->creator('create', $selection + ['overrides' => array_column($this->prompts($selection), 'value', 'key'), 'overrides_submitted' => true], 12);
        self::assertSame(['created' => 2, 'prompts' => []], $answer['result'], json_encode($answer, JSON_THROW_ON_ERROR));
        self::assertSame([['5', '12', '7', '71', '1'], ['5', '12', '7', '71', '3']], $this->db->query('SELECT graph_template_id, host_id, snmp_query_id, snmp_query_graph_id, snmp_index FROM graph_local ORDER BY snmp_index')->fetchAll(\PDO::FETCH_NUM));
        self::assertSame([true, false, true], array_column($this->page()['data_queries'][0]['rows'], 'created'));
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function refusedSelections(): iterable
    {
        $nothing = 'Select at least one Graph Template or Data Query row.';
        yield 'nothing' => [[], $nothing];
        yield 'template IDs that are none' => [['template_ids' => ['x', 0, -5]], $nothing];
        yield 'rows without a graph type, without an index and of no shape' => [['queries' => [7 => ['graph_type_id' => 0, 'indexes' => [md5('1')]], 8 => ['graph_type_id' => 71, 'indexes' => []], 9 => 'all']], $nothing];
        yield 'an index that is none' => [['queries' => [7 => ['graph_type_id' => 71, 'indexes' => ['1', ['1']]]]], $nothing];
        yield 'a missing template after a valid one' => [['template_ids' => [5, 99], 'overrides_submitted' => true], 'Select a valid Graph Template.'];
        yield 'a graph type of another data query' => [['template_ids' => [5], 'queries' => [8 => ['graph_type_id' => 71, 'indexes' => [md5('1')]]], 'overrides_submitted' => true], 'Select a valid Data Query Graph Type.'];
    }

    /** @param array<string, mixed> $selection */
    #[DataProvider('refusedSelections')]
    public function testARefusedSelectionCreatesNothing(array $selection, string $message): void
    {
        $this->open();
        $before = $this->state();
        [$status, $answer] = $this->creator('create', $selection, 12);
        self::assertSame([1, 'rejected', $message], [$status, $answer['status'], $answer['result']['message'] ?? null], json_encode($answer, JSON_THROW_ON_ERROR));
        self::assertSame($before, $this->state());
    }

    public function testTheChoicesOfThePageAreStoredForTheUserAlone(): void
    {
        $this->open();
        $this->db->exec("REPLACE INTO settings (name, value) VALUES ('num_rows_table', '40')");
        $stored = fn(): array => $this->db->query("SELECT CONCAT(user_id, ' ', name), value FROM settings_user ORDER BY name")->fetchAll(\PDO::FETCH_KEY_PAIR);
        $save = function (?GraphCreationPreference $choice): array {
            [$status, $answer] = $this->creator('preference', ['settings' => $choice->settings, 'query' => $choice->query, 'item' => $choice->item], 0);

            return [$status, $answer['status'], $answer['result']['message'] ?? null];
        };
        self::assertSame([0, 'ok', null], $save(GraphCreationPreference::filters(100, -1, [100])));
        self::assertSame(['9 graph_type' => '-1', '9 num_rows_table' => '100'], $stored());
        self::assertSame([0, 'ok', null], $save(GraphCreationPreference::filters(-1, 7, [100])));
        self::assertSame([0, 'ok', null], $save(GraphCreationPreference::query(7, 71)));
        $expected = ['9 default_sgg_7' => '71', '9 graph_type' => '7', '9 num_rows_table' => '40'];
        self::assertSame($expected, $stored());

        foreach ([GraphCreationPreference::filters(100, 8, [100]), GraphCreationPreference::query(7, 72), GraphCreationPreference::query(8, 71)] as $missing) {
            self::assertSame([1, 'rejected', 'Selected Data Query option does not exist.'], $save($missing));
        }
        self::assertSame($expected, $stored());
    }

    public function testAnAnswerThatCannotBeSeparatedFromOtherOutputIsNoSuccess(): void
    {
        [$status, $answer] = self::withUnremovableBuffer(fn(): array => $this->creator('catalog', ['host_explicit' => true], 12));
        self::assertSame([1, 'failed', []], [$status, $answer['status'], $answer['result']]);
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
            self::assertSame(['reloaded' => true], $answer['result']);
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
    public static function devicesThatAreNotAsked(): iterable
    {
        yield 'disabled' => ["disabled = 'on'"];
        yield 'down' => ['status = 1'];
    }

    #[DataProvider('devicesThatAreNotAsked')]
    public function testADataQueryThatWasLeftOutIsNotCalledReloaded(string $state): void
    {
        $this->db->exec("UPDATE host SET $state WHERE id = 12");
        $before = $this->state();
        [, $answer] = $this->creator('reload_query', ['query_id' => 7], 12);

        self::assertSame(['ok', ['reloaded' => false]], [$answer['status'], $answer['result']]);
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
