<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

require_once __DIR__ . '/DataEditorRequests.php';

use Kadupul\Graphing\Domain\DataSourceEdit;
use Kadupul\Graphing\Domain\DataSourceEditorState;
use Kadupul\Graphing\Domain\DataSourceRejected;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Runs the unchanged bin/legacy-data-source-editor.php for what the old
 * data_sources.php did: its list, its form, its save and its bulk actions. The
 * expected values are those of the old page, unless a test names a difference.
 *
 * Adding and removing an item is in DataItemChangeWorkerNativeTest.
 */
final class DataSourceEditorWorkerNativeTest extends TestCase
{
    use DataEditorRequests;

    private const string WORKER = 'bin/legacy-data-source-editor.php';
    private const string MARKER = 'KADUPUL_DATA_SOURCE_RESULT';
    private const array TABLES = [
        'data_local' => 'id', 'data_template_data' => 'id', 'data_template_rrd' => 'id', 'data_input_data' => 'data_template_data_id, data_input_field_id',
        'poller_item' => 'local_data_id, rrd_name', 'graph_local' => 'id', 'graph_templates_item' => 'id', 'probe_hooks' => 'code, sources',
    ];

    /** What the form of a data source without a template posts. */
    private const array SOURCE = ['name' => 'Fresh', 'data_source_path' => '', 'data_input_id' => '0', 'data_source_profile_id' => '1', 'rrd_step' => '300', 'active' => 'on'];
    private const array ITEM = ['data_source_name' => 'ds', 'rrd_minimum' => '0', 'rrd_maximum' => '100', 'data_source_type_id' => '1', 'rrd_heartbeat' => '600'];

    public static function setUpBeforeClass(): void
    {
        self::prepareCandidate('data-source-editor', self::WORKER);
        if (self::$candidate !== '') {
            // A plugin of the copy alone, which records the bulk action hook.
            mkdir(self::$candidate . '/plugins/sourceprobe', 0700, true);
            file_put_contents(self::$candidate . '/plugins/sourceprobe/setup.php', <<<'PHP'
                <?php
                function sourceprobe_bottom(array $action): array
                {
                    db_execute_prepared('INSERT INTO probe_hooks (code, sources) VALUES (?, ?)', [$action[0], implode(',', $action[1])]);

                    return $action;
                }
                PHP);
            // Stands in for RRDtool: it answers every "info" with the same file.
            file_put_contents(self::$candidate . '/rrdtool-probe', <<<'SH'
                #!/bin/sh
                cat > /dev/null
                cat <<'INFO'
                filename = "/fixture/plain.rrd"
                rrd_version = "0003"
                step = 60
                last_update = 1700000000
                ds[first].type = "COUNTER"
                ds[first].minimal_heartbeat = 120
                ds[first].min = 0.0000000000e+00
                ds[first].max = NaN
                rra[0].cf = "AVERAGE"
                rra[0].rows = 10
                rra[0].cur_row = 1
                rra[0].pdp_per_row = 1
                rra[0].xff = 5.0000000000e-01
                INFO
                SH);
            chmod(self::$candidate . '/rrdtool-probe', 0700);
        }
    }

    /**
     * User 9 may use the console, data sources and graphs, and manages devices
     * 12 (site 7) and 14 (disabled, no site) but not 13 (site 8).
     *
     * Data source 40 has no template and no device and reads SNMP, 41 has
     * template 3 on device 12 and is drawn by graph 71, 42 belongs to device 13,
     * 43 to the disabled device 14, 44 has lost its data query index and its
     * name, and 45 is stored outside the poller's profiles.
     */
    protected function setUp(): void
    {
        $this->createSchema('kadupul_graph_editor_');
        $this->db->exec("CREATE TABLE probe_hooks (code VARCHAR(20) NOT NULL, sources VARCHAR(200) NOT NULL);
            INSERT INTO plugin_config (directory, name, status, author, webpage, version) VALUES ('sourceprobe', 'Source probe', 1, 'Fixture', '', '1.0');
            INSERT INTO plugin_hooks (name, hook, file, `function`, status) VALUES ('sourceprobe', 'data_source_action_bottom', 'setup.php', 'sourceprobe_bottom', 1);
            REPLACE INTO settings (name, value) VALUES ('auth_method', '1'), ('graph_auth_method', '1');
            INSERT INTO user_auth (id, username, password, realm, full_name, enabled, policy_graphs, policy_hosts, policy_graph_templates) VALUES (9, 'operator', '', 0, 'Operator', 'on', 2, 2, 2);
            INSERT INTO user_auth_realm (user_id, realm_id) VALUES (9, 8), (9, 3), (9, 5);
            INSERT INTO user_auth_perms (user_id, type, item_id) VALUES (9, 3, 12), (9, 3, 14);
            DELETE FROM sites; DELETE FROM data_input_data; INSERT INTO sites (id, name) VALUES (7, 'Depot'), (8, 'Annex');
            INSERT INTO host (id, site_id, description, hostname, disabled, snmp_community, snmp_version) VALUES
                (12, 7, 'Allowed device', 'allowed.invalid', '', 'from-device', 2), (13, 8, 'Denied device', 'denied.invalid', '', 'other', 2), (14, 0, 'Paused device', 'paused.invalid', 'on', 'paused', 2);
            INSERT INTO data_template (id, hash, name) VALUES (3, REPEAT('3', 32), 'Partition'), (4, REPEAT('4', 32), 'Partition by mount'), (5, REPEAT('5', 32), 'Device value');
            INSERT INTO data_template_data (id, data_template_id, data_input_id, t_name, name, name_cache, active, rrd_step, data_source_profile_id) VALUES
                (3, 3, 3, 'on', 'Partition', 'Partition', 'on', 300, 1), (4, 4, 3, '', 'By mount', 'By mount', 'on', 300, 1), (5, 5, 1, '', 'Value', 'Value', 'on', 300, 1);
            INSERT INTO data_template_rrd (id, hash, data_template_id, data_source_name, t_rrd_maximum, rrd_maximum, rrd_heartbeat, data_source_type_id, data_input_field_id) VALUES
                (603, REPEAT('a', 32), 3, 'kilobytes', 'on', '500', 600, 1, 16), (604, REPEAT('b', 32), 4, 'kilobytes', '', '900', 600, 1, 16), (605, REPEAT('c', 32), 5, 'value', '', 'U', 600, 1, 0);
            INSERT INTO data_input_data (data_input_field_id, data_template_data_id, t_value, value) VALUES (15, 3, 'on', '/'), (15, 4, '', '/mnt'), (1, 5, '', ''), (2, 5, 'on', ''), (4, 5, '', ''), (6, 5, '', '.1.3.6.1.2.1.1.3.0');
            INSERT INTO data_local (id, host_id, data_template_id, snmp_query_id, snmp_index) VALUES (40, 0, 0, 0, ''), (41, 12, 3, 0, ''), (42, 13, 3, 0, ''), (43, 14, 5, 0, ''), (44, 0, 4, 1, ''), (45, 12, 0, 0, '');
            INSERT INTO data_template_data (id, local_data_template_data_id, local_data_id, data_template_id, data_input_id, name, name_cache, data_source_path, active, rrd_step, data_source_profile_id) VALUES
                (40, 0, 40, 0, 1, 'Plain', 'Plain', '<path_rra>/plain.rrd', 'on', 300, 1), (41, 3, 41, 3, 3, 'Templated', 'Templated', '<path_rra>/templated.rrd', 'on', 300, 1),
                (42, 3, 42, 3, 3, 'Forbidden', 'Forbidden', '', 'on', 300, 1), (43, 5, 43, 5, 1, 'Paused', 'Paused', '', 'on', 60, 3),
                (44, 4, 44, 4, 3, 'Lost', '', '', '', 30, 2), (45, 0, 45, 0, 0, 'Everlasting', 'Everlasting', '', 'on', 300, 0);
            INSERT INTO data_template_rrd (id, hash, local_data_template_rrd_id, local_data_id, data_template_id, data_source_name, rrd_maximum, rrd_heartbeat, data_source_type_id, data_input_field_id) VALUES
                (640, '', 0, 40, 0, 'first', '100', 600, 1, 0), (641, '', 0, 40, 0, 'second', '100', 600, 2, 0), (651, '', 603, 41, 3, 'kilobytes', '500', 600, 1, 16),
                (652, '', 603, 42, 3, 'kilobytes', '500', 600, 1, 16), (653, '', 605, 43, 5, 'value', 'U', 600, 1, 0), (654, '', 604, 44, 4, 'kilobytes', '900', 600, 1, 16), (655, '', 0, 45, 0, 'ds', '100', 600, 1, 0);
            INSERT INTO data_input_data (data_input_field_id, data_template_data_id, t_value, value) VALUES (1, 40, '', 'plain.invalid'), (2, 40, '', 'public'), (4, 40, '', 'kept secret'), (6, 40, '', '.1.3.6'), (15, 41, '', '/var');
            INSERT INTO graph_local (id, host_id, graph_template_id, snmp_query_id, snmp_index) VALUES (71, 12, 0, 0, '');
            INSERT INTO graph_templates_graph (id, local_graph_id, graph_template_id, title, title_cache) VALUES (71, 71, 0, 'Drawing', 'Drawing');
            INSERT INTO graph_templates_item (id, hash, local_graph_id, graph_template_id, task_item_id, graph_type_id, sequence) VALUES (701, '', 71, 0, 651, 4, 1), (702, '', 71, 0, 0, 4, 2)");
    }

    /** @return iterable<string, array{array<string, mixed>, list<int>, string}> filters, data sources in order, heading */
    private static function lists(): iterable
    {
        $all = 'Data Sources [ All Devices ]';
        yield 'no filter, a device out of reach left out' => [[], [44, 45, 43, 40, 41], $all];
        yield 'a device' => [['host_id' => 12], [45, 41], 'Data Sources [ Allowed device ]'];
        yield 'no device' => [['host_id' => 0], [44, 40], 'Data Sources [ Non Device Based ]'];
        yield 'a device out of reach' => [['host_id' => 13], [], $all];
        yield 'a site' => [['site_id' => 7], [45, 41], $all];
        yield 'no site' => [['site_id' => 0], [44, 43, 40], $all];
        yield 'a template' => [['template_id' => 3], [41], $all];
        yield 'no template' => [['template_id' => 0], [45, 40], $all];
        yield 'a profile' => [['profile' => 3], [43], $all];
        // The old page left out a data source without a device here.
        yield 'enabled' => [['status' => 1], [45, 40, 41], $all];
        yield 'disabled, itself or by its device' => [['status' => 2], [44, 43], $all];
        yield 'bad index' => [['status' => 3], [44], $all];
        // The old page left out a data source without a template here.
        yield 'orphans' => [['orphans' => true], [44, 45, 43, 40], $all];
        yield 'orphans of a site' => [['orphans' => true, 'site_id' => 7], [45], $all];
        yield 'orphans of a device out of reach' => [['orphans' => true, 'host_id' => 13], [], $all];
        yield 'text in the name' => [['rfilter' => 'Templ'], [41], $all];
        yield 'text in the template name' => [['rfilter' => 'Partition'], [44, 41], $all];
        yield 'an id' => [['rfilter' => '43'], [43], $all];
        yield 'last id first' => [['sort_column' => 'local_data_id', 'sort_direction' => 'DESC'], [45, 44, 43, 41, 40], $all];
        yield 'by state' => [['sort_column' => 'active'], [44, 40, 41, 43, 45], $all];
        yield 'by template' => [['sort_column' => 'data_template_name', 'sort_direction' => 'DESC'], [44, 41, 43, 40, 45], $all];
        yield 'an unknown column' => [['sort_column' => 'dtd.name_cache; --', 'sort_direction' => 'sideways'], [44, 45, 43, 40, 41], $all];
    }

    public function testTheListAnswersEachFilterOfTheOldPage(): void
    {
        foreach (self::lists() as $case => [$filters, $ids, $heading]) {
            $list = $this->ok('list', $filters);
            self::assertSame([$ids, $heading, false], [array_column($list['records'], 'id'), $list['header'], $list['has_next']], $case);
        }

        foreach ([1 => [[44, 45], true], 2 => [[43, 40], true], 3 => [[41], false], 4 => [[], false]] as $page => $expected) {
            $list = $this->ok('list', ['rows' => 2, 'page' => $page]);
            self::assertSame($expected, [array_column($list['records'], 'id'), $list['has_next']], 'page ' . $page);
        }
    }

    public function testEachRowOfTheListTellsWhatUsesTheDataSource(): void
    {
        $this->db->exec("INSERT INTO graph_local (id, host_id) VALUES (72, 12);
            INSERT INTO aggregate_graphs (id, aggregate_template_id, local_graph_id, title_format, graph_template_id, gprint_prefix, graph_type, total, total_type, total_prefix, order_type, user_id) VALUES (1, 0, 72, 'Sum', 0, '', 0, 0, 0, '', 0, 9);
            INSERT INTO graph_templates_item (id, hash, local_graph_id, graph_template_id, task_item_id, graph_type_id, sequence) VALUES (703, '', 72, 0, 651, 4, 1);
            REPLACE INTO settings (name, value) VALUES ('grds_creation_method', '1')");
        $list = $this->ok('list', []);
        $rows = array_column($list['records'], null, 'id');

        self::assertSame(
            ['id' => 41, 'name' => 'Templated', 'graphs' => 1, 'aggregates' => 1, 'graph_ids' => '71', 'aggregate_ids' => '72', 'poller_interval' => '5 Minutes', 'deletable' => false, 'active' => true, 'template_name' => 'Partition'],
            $rows[41],
        );
        self::assertSame(
            ['id' => 44, 'name' => 'Damaged Data Source Name', 'graphs' => 0, 'aggregates' => 0, 'graph_ids' => '', 'aggregate_ids' => '', 'poller_interval' => '30 Seconds', 'deletable' => true, 'active' => false, 'template_name' => 'Partition by mount'],
            $rows[44],
        );
        self::assertSame(['1 Minute', 'External'], [$rows[43]['poller_interval'], $rows[45]['poller_interval']]);
        self::assertTrue($list['can_create']);
        // Only what the user may see is offered as a filter: data source 42 is the only other user of template 3.
        self::assertSame(['Device value', 'Partition', 'Partition by mount'], array_column($list['templates'], 'name'));
        self::assertSame(['1 Minute Collection', '30 Second Collection', '5 Minute Collection'], array_column($list['profiles'], 'name'));

        $this->db->exec("REPLACE INTO settings (name, value) VALUES ('grds_creation_method', '0'); UPDATE data_local SET host_id = 13 WHERE id = 41");
        $list = $this->ok('list', []);
        self::assertSame([false, ['Device value', 'Partition by mount']], [$list['can_create'], array_column($list['templates'], 'name')]);
    }

    public function testTheFormOfANewDataSource(): void
    {
        $state = $this->ok('find', ['host_id' => 12]);
        self::assertSame([0, 12, 'Allowed device (allowed.invalid)', false, [], [], ''], [$state['id'], $state['host_id'], $state['host_label'], $state['untemplated'], $state['editable_source_fields'], $state['rrd_items'], $state['revision']]);
        self::assertSame([0 => 'None', 5 => 'Device value', 3 => 'Partition', 4 => 'Partition by mount'], $state['templates']);
        self::assertSame([0 => 'None', 12 => 'Allowed device (allowed.invalid)', 14 => 'Paused device (paused.invalid)'], $state['devices']);
        self::assertSame([1 => 'GAUGE', 2 => 'COUNTER', 3 => 'DERIVE', 4 => 'ABSOLUTE'], array_intersect_key($state['data_source_types'], [1 => 1, 2 => 1, 3 => 1, 4 => 1]));

        // Without a template the form asks for the fields themselves.
        $state = $this->ok('find', ['host_id' => 0, 'untemplated' => true]);
        self::assertSame(['name', 'data_source_path', 'data_input_id', 'data_source_profile_id', 'rrd_step', 'active'], array_keys(array_filter($state['editable_source_fields'])));
        // Profile 1 is the one marked as the default.
        self::assertSame(['name' => '', 'data_source_path' => '', 'data_input_id' => '0', 'data_source_profile_id' => '1', 'rrd_step' => '300', 'active' => 'on'], $state['source_values']);
        self::assertSame(['data_source_name' => 'ds', 'rrd_minimum' => '0', 'rrd_maximum' => 'U', 'data_source_type_id' => '1', 'rrd_heartbeat' => '600'], $state['rrd_items'][0]['values']);

        foreach ([13, 999, -1] as $device) {
            $this->refused('denied', 'find', ['host_id' => $device]);
        }
    }

    public function testTheFormOffersOnlyWhatTheTemplateLeavesOpen(): void
    {
        $state = $this->ok('find', [], 41);
        self::assertSame(['Templated', 3, 'Partition', 12, 'Allowed device (allowed.invalid)', true, false, 651], [$state['title'], $state['data_template_id'], $state['data_template_name'], $state['host_id'], $state['host_label'], $state['active'], $state['untemplated'], $state['view_rrd']]);
        // Template 3 leaves the name open. A path belongs to one data source, so no template holds it.
        self::assertSame(['name', 'data_source_path'], array_keys(array_filter($state['editable_source_fields'])));
        self::assertSame(['rrd_maximum'], array_keys(array_filter($state['rrd_items'][0]['editable'])));
        self::assertSame(['data_source_name' => 'kilobytes', 'rrd_minimum' => '0', 'rrd_maximum' => '500', 'data_source_type_id' => '1', 'rrd_heartbeat' => '600', 'data_input_field_id' => '16'], $state['rrd_items'][0]['values']);
        self::assertSame([[15, 'Disk Partition', true, '/var']], $this->fields($state));
        self::assertSame([0 => 'Not Selected', 16 => 'kilobytes - Kilobytes Free'], $state['output_fields']);
        self::assertSame([['id' => 71, 'title' => 'Drawing']], $state['related_graphs']);
        // Only a template with the same item names can take over.
        self::assertSame([3 => 'Partition', 4 => 'Partition by mount'], $state['templates']);

        // Template 4 fixes the partition as well.
        self::assertSame([[15, 'Disk Partition', false, '']], $this->fields($this->ok('find', [], 44)));

        // A template whose items are gone matches no other, so every template is offered.
        $this->db->exec('DELETE FROM data_template_rrd WHERE data_template_id = 3');
        self::assertSame([5 => 'Device value', 3 => 'Partition', 4 => 'Partition by mount'], $this->ok('find', [], 41)['templates']);
    }

    public function testTheFormOfADataSourceWithoutATemplateOffersEveryField(): void
    {
        $state = $this->ok('find', [], 40);
        self::assertSame([true, 640, [0 => 'Not Selected']], [$state['untemplated'], $state['view_rrd'], $state['output_fields']]);
        self::assertSame(['name', 'data_source_path', 'data_input_id', 'data_source_profile_id', 'rrd_step', 'active'], array_keys(array_filter($state['editable_source_fields'])));
        // SNMP has no output field to choose.
        self::assertSame(['data_source_name', 'rrd_minimum', 'rrd_maximum', 'data_source_type_id', 'rrd_heartbeat'], array_keys(array_filter($state['rrd_items'][1]['editable'])));
        self::assertSame([0 => 'None', 5 => 'Device value', 3 => 'Partition', 4 => 'Partition by mount'], $state['templates']);

        $custom = array_column($state['custom_fields'], null, 'id');
        self::assertSame(['public', true, false], [$custom[2]['value'], $custom[2]['editable'], $custom[2]['secret']]);
        // A credential is never sent to the browser; the form says only that one is stored.
        self::assertSame(['', true, true, true], [$custom[4]['value'], $custom[4]['editable'], $custom[4]['secret'], $custom[4]['has_stored_value']]);
        self::assertStringNotContainsString('kept secret', json_encode($state, JSON_THROW_ON_ERROR));

        self::assertSame(641, $this->ok('find', ['view_rrd' => 641], 40)['view_rrd']);
        self::assertSame('Data Source item not found.', $this->refused('not_found', 'find', ['view_rrd' => 651], 40)['message']);

        // What the device gives is shown as such and is not offered.
        $this->db->exec('UPDATE data_local SET host_id = 12 WHERE id = 40');
        $custom = array_column($this->ok('find', [], 40)['custom_fields'], null, 'id');
        self::assertSame([false, true, 'allowed.invalid'], [$custom[2]['editable'], $custom[2]['host_derived'], $custom[2]['host_label']]);
        self::assertSame([true, false], [$custom[6]['editable'], $custom[6]['host_derived']]);
    }

    public function testAnAbsentOrForbiddenDataSourceIsNotOpened(): void
    {
        $this->db->exec('INSERT INTO data_local (id) VALUES (46)');
        foreach ([999 => 'not_found', 46 => 'not_found', 42 => 'denied'] as $id => $status) {
            $answer = $this->refused($status, 'find', [], $id);
            self::assertStringNotContainsString('Forbidden', json_encode($answer, JSON_THROW_ON_ERROR));
        }
    }

    public function testTheDebugAndInfoModesShowTheRrdFile(): void
    {
        $this->db->exec("REPLACE INTO settings (name, value) VALUES ('path_rrdtool', '" . self::$candidate . "/rrdtool-probe')");
        $state = $this->ok('find', ['debug' => true, 'info' => true], 40);

        self::assertStringContainsString('rrdtool-probe create', $state['debug_output']);
        self::assertStringContainsString('DS:first:GAUGE:600:0:100', $state['debug_output']);
        self::assertStringContainsString('/fixture/plain.rrd', $state['info_output']);
        self::assertStringContainsString("The required RRDfile step size is '300' but observed step is '60'", $state['info_output']);
        self::assertStringContainsString('rrdtool-probe tune /fixture/plain.rrd --heartbeat first:600', $state['info_output']);
        self::assertStringNotContainsString('<', $state['info_output']);

        // No answer from RRDtool, and a path that RRDtool would never be given.
        $this->db->exec("REPLACE INTO settings (name, value) VALUES ('path_rrdtool', '/nonexistent/rrdtool'); UPDATE data_template_data SET data_source_path = '/etc/passwd' WHERE id = 45");
        self::assertSame('', $this->ok('find', ['info' => true], 40)['info_output']);
        $state = $this->ok('find', ['debug' => true, 'info' => true], 45);
        self::assertSame(['', ''], [$state['debug_output'], $state['info_output']]);
    }

    public function testATemplateGivesANewDataSourceItsFieldsAndItsDeviceTheRest(): void
    {
        $saved = $this->ok('save', $this->settings(5, 12));
        self::assertSame([true, false, 12], [$saved['changed'], $saved['untemplated_step'], $saved['host_id']]);
        $id = $saved['id'];

        self::assertSame(['host_id' => '12', 'data_template_id' => '5'], $this->row("SELECT host_id, data_template_id FROM data_local WHERE id = $id"));
        self::assertSame(['5', '1', 'Value', 'Value', 'on', '300'], array_values($this->row("SELECT local_data_template_data_id, data_input_id, name, name_cache, active, rrd_step FROM data_template_data WHERE local_data_id = $id")));
        self::assertSame(['605', 'value', 'U'], array_values($this->row("SELECT local_data_template_rrd_id, data_source_name, rrd_maximum FROM data_template_rrd WHERE local_data_id = $id")));
        // The address comes from the device; template 5 lets a data source set its own community.
        self::assertSame(['1' => 'allowed.invalid', '2' => '', '4' => '', '6' => '.1.3.6.1.2.1.1.3.0'], $this->custom($id));
        self::assertSame(['12', '.1.3.6.1.2.1.1.3.0'], array_values($this->row("SELECT host_id, arg1 FROM poller_item WHERE local_data_id = $id")));
        self::assertGreaterThan(time() - 300, (int) $this->db->query("SELECT value FROM settings WHERE name = 'time_last_change_data_source'")->fetchColumn());

        $id = $this->ok('save', $this->settings(3, 0))['id'];
        self::assertSame(['0', '1'], array_values($this->row("SELECT host_id, (SELECT COUNT(*) FROM poller_item WHERE local_data_id = data_local.id) FROM data_local WHERE id = $id")));
    }

    public function testADataSourceWithoutATemplateIsAskedForItsFieldsFirst(): void
    {
        $before = $this->state();
        self::assertSame(['id' => 0, 'changed' => false, 'untemplated_step' => true, 'host_id' => 12], $this->ok('save', $this->settings(0, 12)));
        self::assertSame($before, $this->state());

        $item = ['data_source_name' => 'in-octets', 'rrd_minimum' => 'U', 'rrd_maximum' => '|query_ifSpeed|', 'data_source_type_id' => '2', 'rrd_heartbeat' => '900'];
        $id = $this->ok('save', $this->settings(0, 12, ['name' => ' Fresh ', 'data_input_id' => '4', 'active' => ''], [$item]))['id'];
        self::assertSame(['12', '0'], array_values($this->row("SELECT host_id, data_template_id FROM data_local WHERE id = $id")));
        $data = $this->row("SELECT data_input_id, name, name_cache, active, rrd_step, data_source_profile_id, data_source_path FROM data_template_data WHERE local_data_id = $id");
        self::assertSame(['4', 'Fresh', 'Fresh', '', '300', '1'], array_slice(array_values($data), 0, 6));
        self::assertStringStartsWith('<path_rra>/', $data['data_source_path']);
        self::assertSame(array_values($item), array_values($this->row("SELECT data_source_name, rrd_minimum, rrd_maximum, data_source_type_id, rrd_heartbeat FROM data_template_rrd WHERE local_data_id = $id")));

        $id = $this->ok('save', $this->settings(0, 0, ['data_source_path' => '<path_rra>/chosen.rrd', 'data_input_id' => '4'], [self::ITEM]))['id'];
        self::assertSame(['<path_rra>/chosen.rrd', 'on'], array_values($this->row("SELECT data_source_path, active FROM data_template_data WHERE local_data_id = $id")));
        self::assertSame('1', $this->db->query("SELECT COUNT(*) FROM poller_item WHERE local_data_id = $id")->fetchColumn());
    }

    public function testAPathMayNameTheRraFolderOrTheFolderItLinksTo(): void
    {
        $root = (string) realpath(self::$candidate);
        [$folder, $disk] = [$root . '/rra', $root . '/rra-disk'];
        self::assertTrue(rename($folder, $disk) && symlink($disk, $folder));
        try {
            foreach (['bare.rrd', $disk . '/linked.rrd', $folder . '/configured.rrd'] as $path) {
                $id = $this->ok('save', $this->settings(0, 0, ['data_source_path' => $path, 'data_input_id' => '4'], [self::ITEM]))['id'];
                self::assertSame($path, $this->db->query("SELECT data_source_path FROM data_template_data WHERE local_data_id = $id")->fetchColumn());
            }
            $before = $this->state();
            foreach (['two\\folders.rrd', 'prefix<path_rra>/fresh.rrd', $root . '/beside.rrd'] as $path) {
                self::assertSame('ds_data_source_path', $this->refused('rejected', 'save', $this->settings(0, 0, ['data_source_path' => $path], [self::ITEM]))['field'], $path);
            }
            self::assertSame($before, $this->state());
        } finally {
            unlink($folder);
            rename($disk, $folder);
        }
    }

    public function testARefusedNewDataSourceStoresNothing(): void
    {
        $before = $this->state();
        foreach ([
            'no name' => [['name' => ' '], [], 'ds_name'],
            'a path elsewhere' => [['data_source_path' => '/etc/passwd'], [], 'ds_data_source_path'],
            'a repeated placeholder' => [['data_source_path' => '<path_rra>/<path_rra>/fresh.rrd'], [], 'ds_data_source_path'],
            'no step' => [['rrd_step' => '0'], [], 'ds_rrd_step'],
            'an unknown profile' => [['data_source_profile_id' => '99'], [], 'ds_data_source_profile_id'],
            'an item name with a space' => [[], ['data_source_name' => 'in octets'], 'rrd_0_data_source_name'],
            'an item name of 20 characters' => [[], ['data_source_name' => str_repeat('a', 20)], 'rrd_0_data_source_name'],
            'a minimum in words' => [[], ['rrd_minimum' => 'none'], 'rrd_0_rrd_minimum'],
            'a maximum in words' => [[], ['rrd_maximum' => '|query_ifName|'], 'rrd_0_rrd_maximum'],
            'a maximum below the minimum' => [[], ['rrd_minimum' => '10', 'rrd_maximum' => '9'], 'rrd_0_rrd_maximum'],
            'no heartbeat' => [[], ['rrd_heartbeat' => '0'], 'rrd_0_rrd_heartbeat'],
        ] as $case => [$source, $item, $field]) {
            $answer = $this->refused('rejected', 'save', $this->settings(0, 0, $source, [array_replace(self::ITEM, $item)]));
            self::assertSame($field, $answer['field'], $case);
        }
        self::assertSame('data_template_id', $this->refused('rejected', 'save', $this->settings(99, 0))['field']);
        $this->refused('denied', 'save', $this->settings(3, 13));
        $this->refused('rejected', 'save', ['settings' => 'all of them']);
        self::assertSame($before, $this->state());
    }

    public function testASaveStoresTheFieldsThatWereOfferedAndKeepsTheOthers(): void
    {
        $revision = $this->revision(41);
        $saved = $this->ok('save', $this->settings(3, 12, ['name' => 'Renamed', 'data_source_path' => ''], [651 => ['rrd_maximum' => '750']], [15 => ['submitted' => true, 'value' => '/srv'], 16 => ['submitted' => true, 'value' => 'an output field'], 2 => 'not a field']) + ['revision' => $revision], 41);
        self::assertSame(['id' => 41, 'changed' => true, 'untemplated_step' => false, 'host_id' => 12], $saved);

        $data = $this->row('SELECT name, name_cache, active, rrd_step, data_input_id, data_source_path FROM data_template_data WHERE local_data_id = 41');
        self::assertSame(['Renamed', 'Renamed', 'on', '300', '3'], array_slice(array_values($data), 0, 5));
        // An emptied path is generated again, as it was by the old page.
        self::assertStringStartsWith('<path_rra>/', $data['data_source_path']);
        self::assertSame(['kilobytes', '750', '600', '603', '16'], array_values($this->row('SELECT data_source_name, rrd_maximum, rrd_heartbeat, local_data_template_rrd_id, data_input_field_id FROM data_template_rrd WHERE id = 651')));
        self::assertSame(['15' => '/srv'], $this->custom(41));
        self::assertStringEndsWith("diskfree.sh '/srv'", (string) $this->row('SELECT arg1 FROM poller_item WHERE local_data_id = 41')['arg1']);

        // The same values again change nothing, and the form says so.
        $again = $this->settings(3, 12, ['name' => 'Renamed'], [], [15 => ['submitted' => false, 'value' => '']]);
        self::assertFalse($this->ok('save', $again + ['revision' => $this->revision(41)], 41)['changed']);
        self::assertSame(['15' => '/srv'], $this->custom(41));
    }

    public function testASaveCanChangeTheTemplateAndTheDevice(): void
    {
        $this->ok('save', $this->settings(4, 14) + ['revision' => $this->revision(41)], 41);
        self::assertSame(['host_id' => '14', 'data_template_id' => '4'], $this->row('SELECT host_id, data_template_id FROM data_local WHERE id = 41'));
        // Template 4 fixes the name and the partition.
        self::assertSame(['4', '4', 'By mount'], array_values($this->row('SELECT local_data_template_data_id, data_template_id, name FROM data_template_data WHERE local_data_id = 41')));
        self::assertSame('/mnt', $this->custom(41)['15']);

        // Data source 43 reads its address from its device, so a move brings the new one.
        $this->ok('save', $this->settings(5, 12) + ['revision' => $this->revision(43)], 43);
        self::assertSame('allowed.invalid', $this->custom(43)['1']);
        self::assertSame(['12', 'allowed.invalid'], array_values($this->row('SELECT host_id, hostname FROM poller_item WHERE local_data_id = 43')));

        // Without a template every field is the user's.
        $this->ok('save', $this->settings(0, 0, ['name' => 'Own', 'data_input_id' => '4', 'active' => '', 'rrd_step' => '60', 'data_source_profile_id' => '3'], [641 => ['data_source_name' => 'load', 'data_source_type_id' => '3', 'data_input_field_id' => '18']]) + ['revision' => $this->revision(40)], 40);
        self::assertSame(['Own', '4', '', '60', '3'], array_values($this->row('SELECT name, data_input_id, active, rrd_step, data_source_profile_id FROM data_template_data WHERE local_data_id = 40')));
        self::assertSame([['first', '1', '0'], ['load', '3', '18']], array_map(array_values(...), $this->db->query('SELECT data_source_name, data_source_type_id, data_input_field_id FROM data_template_rrd WHERE local_data_id = 40 ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC)));
    }

    public function testARefusedSaveStoresNothing(): void
    {
        $this->db->exec("UPDATE data_input_fields SET regexp_match = '^/' WHERE id = 15; INSERT INTO data_local (id) VALUES (46)");
        $revision = $this->revision(41);
        $before = $this->state();
        foreach ([
            'no name' => [['name' => ''], [], [], 'ds_name'],
            'a path elsewhere' => [['data_source_path' => '../escape.rrd'], [], [], 'ds_data_source_path'],
            'no step' => [['rrd_step' => '3e2'], [], [], 'ds_rrd_step'],
            'an item of another data source' => [[], [652 => ['rrd_maximum' => '1']], [], null],
            'an item that is no item' => [[], [651 => '750'], [], null],
            'an item name with a dot' => [[], [651 => ['data_source_name' => 'a.b']], [], 'rrd_651_data_source_name'],
            'a minimum in words' => [[], [651 => ['rrd_minimum' => 'none']], [], 'rrd_651_rrd_minimum'],
            'a maximum in words' => [[], [651 => ['rrd_maximum' => 'all']], [], 'rrd_651_rrd_maximum'],
            'a maximum below the minimum' => [[], [651 => ['rrd_minimum' => '10', 'rrd_maximum' => '10']], [], 'rrd_651_rrd_maximum'],
            'a heartbeat in words' => [[], [651 => ['rrd_heartbeat' => 'often']], [], 'rrd_651_rrd_heartbeat'],
            'an empty field that the template requires' => [[], [], [15 => ['submitted' => true, 'value' => '']], 'custom_15'],
            'a value against the pattern of its field' => [[], [], [15 => ['submitted' => true, 'value' => 'var']], 'custom_15'],
        ] as $case => [$source, $items, $custom, $field]) {
            $answer = $this->refused('rejected', 'save', $this->settings(3, 12, $source + ['name' => 'Changed'], $items, $custom) + ['revision' => $revision], 41, $case);
            self::assertSame($field, $answer['field'], $case);
        }
        $this->refused('denied', 'save', $this->settings(3, 13) + ['revision' => $revision], 41);
        $this->refused('denied', 'save', $this->settings(3, 12) + ['revision' => $revision], 42);
        $this->refused('not_found', 'save', $this->settings(3, 12) + ['revision' => $revision], 999);
        // Data source 46 has lost its data row; the form cannot be opened for it, so the revision is made here.
        $damaged = DataSourceEdit::revision(['local' => $this->row('SELECT id, host_id, data_template_id, snmp_query_id, snmp_index, orphan FROM data_local WHERE id = 46'), 'data' => [], 'rrds' => [], 'custom' => []]);
        $this->refused('not_found', 'save', $this->settings(0, 0) + ['revision' => $damaged], 46);
        self::assertSame($before, $this->state());

        // Someone else saves first.
        $this->db->exec("UPDATE data_template_rrd SET rrd_maximum = '600' WHERE id = 651");
        $before = $this->state();
        $this->refused('conflict', 'save', $this->settings(3, 12, ['name' => 'Changed']) + ['revision' => $revision], 41);
        $this->refused('conflict', 'save', $this->settings(3, 12, ['name' => 'Changed']), 41);
        self::assertSame($before, $this->state());
    }

    public function testADataSourceIsTurnedOffAndOn(): void
    {
        $polled = fn(): string => $this->db->query('SELECT COUNT(*) FROM poller_item WHERE local_data_id = 41')->fetchColumn();
        foreach ([[true, 'on', '1'], [false, '', '0'], [true, 'on', '1']] as [$enable, $active, $items]) {
            self::assertSame(['active' => $enable], $this->ok('toggle', ['enable' => $enable, 'revision' => $this->revision(41)], 41));
            self::assertSame([$active, $items], [$this->row('SELECT active FROM data_template_data WHERE local_data_id = 41')['active'], $polled()]);
        }
        // The old page told plugins of bulk actions only.
        self::assertSame([], $this->state()['probe_hooks']);

        $before = $this->state();
        $this->refused('conflict', 'toggle', ['enable' => false, 'revision' => str_repeat('0', 64)], 41);
        $this->refused('denied', 'toggle', ['enable' => false], 42);
        $this->refused('not_found', 'toggle', ['enable' => false], 999);
        self::assertSame($before, $this->state());
    }

    public function testAnItemOfADataSourceIsRemovedFromTheGraphsThatDrewIt(): void
    {
        $this->db->exec('UPDATE graph_templates_item SET task_item_id = 641 WHERE id = 702');
        $before = $this->state();
        self::assertSame('Data Source item not found.', $this->refused('not_found', 'rrd_remove', ['rrd_id' => 651, 'revision' => $this->revision(40)], 40)['message']);
        self::assertSame('A Data Source must retain at least one Data Source item.', $this->refused('rejected', 'rrd_remove', ['rrd_id' => 655, 'revision' => $this->revision(45)], 45)['message']);
        $this->refused('denied', 'rrd_remove', ['rrd_id' => 652], 42);
        self::assertSame($before, $this->state());

        self::assertSame(['removed' => 641], $this->ok('rrd_remove', ['rrd_id' => 641, 'revision' => $this->revision(40)], 40));
        self::assertSame(['0', '651'], array_values($this->row('SELECT (SELECT task_item_id FROM graph_templates_item WHERE id = 702), (SELECT task_item_id FROM graph_templates_item WHERE id = 701)')));
    }

    public function testTheConfirmationNamesTheSelectionAndTheGraphsThatDependOnIt(): void
    {
        $selection = $this->ok('select', ['operation' => 'delete', 'ids' => [41, 40]]);
        self::assertSame([[41, 'Templated'], [40, 'Plain']], array_map(static fn(array $item): array => [$item['id'], $item['name']], $selection['items']));
        self::assertSame([['Drawing'], [1, 2, 3], 3], [$selection['dependent_graphs'], array_keys($selection['delete_modes']), $selection['default_delete_mode']]);

        // No graph uses it, so there is nothing to choose.
        $selection = $this->ok('select', ['operation' => 'delete', 'ids' => [40]]);
        self::assertSame([[], [], 1], [$selection['dependent_graphs'], $selection['delete_modes'], $selection['default_delete_mode']]);

        $selection = $this->ok('select', ['operation' => 'change-device', 'ids' => [40]]);
        self::assertSame([[0, 12, 14], []], [array_keys($selection['devices']), $selection['delete_modes']]);
        self::assertSame([], $this->ok('select', ['operation' => 'enable', 'ids' => [40]])['devices']);

        // Without the right to graphs their titles stay hidden and only the data source can go.
        $this->db->exec('DELETE FROM user_auth_realm WHERE realm_id = 5');
        $selection = $this->ok('select', ['operation' => 'delete', 'ids' => [41]]);
        self::assertSame([[], [], 1], [$selection['dependent_graphs'], $selection['delete_modes'], $selection['default_delete_mode']]);

        foreach (['delete', 'enable'] as $operation) {
            $this->refused('denied', 'select', ['operation' => $operation, 'ids' => [40, 42]]);
            $this->refused('rejected', 'select', ['operation' => $operation, 'ids' => []]);
            $this->refused('rejected', 'select', ['operation' => $operation, 'ids' => range(1, 101)]);
        }
        $this->refused('not_found', 'select', ['operation' => 'enable', 'ids' => [40, 999]]);
        // Permissions that cannot be read permit nothing.
        $this->db->exec('RENAME TABLE user_auth_perms TO unreadable');
        $this->refused('denied', 'select', ['operation' => 'enable', 'ids' => [40]]);
        $this->db->exec('RENAME TABLE unreadable TO user_auth_perms');
        $this->refused('not_found', 'select', ['operation' => 'delete', 'ids' => [40, 40]]);
    }

    /** @return iterable<string, array{int, list<string>, list<string>}> mode, graphs and graph items that remain */
    public static function deletions(): iterable
    {
        yield 'leave the graph' => [1, ['71'], ['701', '702']];
        yield 'remove its items' => [2, ['71'], ['702']];
        yield 'remove the graph' => [3, [], []];
    }

    /**
     * @param list<string> $graphs
     * @param list<string> $items
     */
    #[DataProvider('deletions')]
    public function testADeletionTreatsTheDependentGraphsAsChosen(int $mode, array $graphs, array $items): void
    {
        $revisions = $this->revisions([41, 40]);
        self::assertSame(['applied' => 2], $this->apply('delete', $revisions, ['delete_type' => $mode]));

        self::assertSame(['42', '43', '44', '45'], $this->column('SELECT id FROM data_local ORDER BY id'));
        self::assertSame([], $this->column('SELECT id FROM data_template_data WHERE local_data_id IN (40, 41)'));
        self::assertSame([], $this->column('SELECT id FROM data_template_rrd WHERE local_data_id IN (40, 41)'));
        self::assertSame([$graphs, $items], [$this->column('SELECT id FROM graph_local'), $this->column('SELECT id FROM graph_templates_item WHERE local_graph_id > 0 ORDER BY id')]);
    }

    public function testEachBulkActionChangesEverySelectedDataSource(): void
    {
        self::assertSame(['applied' => 2], $this->apply('disable', $this->revisions([40, 41])));
        self::assertSame(['', ''], $this->column('SELECT active FROM data_template_data WHERE local_data_id IN (40, 41)'));
        self::assertSame(['applied' => 2], $this->apply('enable', $this->revisions([40, 41])));
        self::assertSame(['on', 'on'], $this->column('SELECT active FROM data_template_data WHERE local_data_id IN (40, 41)'));
        // SNMP needs a device, so data source 40 is active and still not polled.
        self::assertSame(['41'], $this->column('SELECT local_data_id FROM poller_item'));

        self::assertSame(['applied' => 2], $this->apply('change-device', $this->revisions([41, 43]), ['host_id' => 12]));
        self::assertSame(['12', '12'], $this->column('SELECT host_id FROM data_local WHERE id IN (41, 43)'));
        self::assertSame('allowed.invalid', $this->custom(43)['1']);

        // Data source 41 belongs to a data query whose suggested name is used again.
        $this->db->exec("UPDATE data_local SET snmp_query_id = 1, snmp_index = '3' WHERE id = 41;
            INSERT INTO data_input_data (data_input_field_id, data_template_data_id, t_value, value) VALUES (14, 41, '', '2');
            DELETE FROM snmp_query_graph_rrd_sv WHERE snmp_query_graph_id = 2;
            INSERT INTO snmp_query_graph_rrd_sv (hash, snmp_query_graph_id, data_template_id, sequence, field_name, text) VALUES ('', 2, 3, 1, 'name', '|host_description| suggested')");
        self::assertSame(['applied' => 2], $this->apply('reapply-names', $this->revisions([40, 41])));
        self::assertSame(['Plain', 'Allowed device suggested'], $this->column('SELECT name_cache FROM data_template_data WHERE local_data_id IN (40, 41) ORDER BY local_data_id'));
    }

    public function testARefusedBulkActionChangesNothing(): void
    {
        $revisions = $this->revisions([40, 41]);
        $before = $this->state();
        foreach (['delete', 'enable'] as $operation) {
            $this->refused('conflict', 'apply', ['operation' => $operation, 'revisions' => [41 => str_repeat('0', 64)] + $revisions]);
            $this->refused('denied', 'apply', ['operation' => $operation, 'revisions' => $revisions + [42 => '']]);
            $this->refused('not_found', 'apply', ['operation' => $operation, 'revisions' => $revisions + [999 => '']]);
            $this->refused('rejected', 'apply', ['operation' => $operation, 'revisions' => []]);
            $this->refused('rejected', 'apply', ['operation' => $operation, 'revisions' => array_fill(1, 101, '')]);
        }
        $this->refused('denied', 'apply', ['operation' => 'change-device', 'revisions' => $revisions, 'options' => ['host_id' => 13]]);
        self::assertSame('delete_type', $this->refused('rejected', 'apply', ['operation' => 'delete', 'revisions' => $revisions, 'options' => ['delete_type' => 4]])['field']);
        self::assertSame('Unsupported Data Source action.', $this->refused('rejected', 'apply', ['operation' => 'explode', 'revisions' => $revisions])['message']);
        // Deleting the graph as well needs the right to it.
        $this->db->exec('DELETE FROM user_auth_realm WHERE realm_id = 5');
        $this->refused('denied', 'apply', ['operation' => 'delete', 'revisions' => $revisions, 'options' => ['delete_type' => 3]]);
        self::assertSame($before, $this->state());
    }

    public function testPluginsAndTheSnmpAgentLearnOfEachBulkActionOnceItIsSaved(): void
    {
        $this->db->exec("REPLACE INTO settings (name, value) VALUES ('enable_snmp_agent', 'on');
            INSERT INTO snmpagent_cache (oid, name, mib, value) VALUES ('.1', 'cactiStatsTotalsDataSources', 'CACTI-MIB', '6')");
        $expected = [];
        // The codes are those of the old page's action menu.
        foreach (['disable' => '7', 'enable' => '6', 'change-device' => '3', 'reapply-names' => '8', 'delete' => '1'] as $operation => $code) {
            $this->apply($operation, $this->revisions([41, 40]), ['host_id' => 12, 'delete_type' => 1]);
            $expected[] = ['code' => $code, 'sources' => '41,40'];
            self::assertEqualsCanonicalizing($expected, $this->state()['probe_hooks'], $operation);
        }
        self::assertSame('4', $this->row('SELECT value FROM snmpagent_cache')['value']);
    }

    public function testAFailingPluginDoesNotReportASavedActionAsFailed(): void
    {
        // The probe plugin's own statement now fails, after the change is committed.
        $this->db->exec('DROP TABLE probe_hooks');
        self::assertSame(['applied' => 1], $this->apply('disable', $this->revisions([41])));
        self::assertSame('', $this->row('SELECT active FROM data_template_data WHERE local_data_id = 41')['active']);
        self::assertSame(['applied' => 1], $this->apply('delete', $this->revisions([41]), ['delete_type' => 1]));
        self::assertSame([], $this->column('SELECT id FROM data_local WHERE id = 41'));
        self::assertSame(2, substr_count((string) file_get_contents(self::$candidate . '/log/cacti.log'), 'The plugin listener failed after a Data Source action was saved'));
    }

    public function testADataSourceMayHaveNoProfile(): void
    {
        $state = $this->ok('find', [], 45);
        self::assertSame([0 => 'External', 3 => '1 Minute Collection', 2 => '30 Second Collection', 1 => '5 Minute Collection'], $state['profiles']);
        self::assertSame('0', $state['source_values']['data_source_profile_id']);
        $this->ok('save', $this->post(45, ['ds_name' => 'Renamed']), 45);
        self::assertSame(['Renamed', '0'], array_values($this->row('SELECT name, data_source_profile_id FROM data_template_data WHERE local_data_id = 45')));

        $id = $this->ok('save', $this->post(0, ['ds_name' => 'Fed', 'ds_data_source_profile_id' => 0], ['untemplated' => true]))['id'];
        self::assertSame(['Fed', '0'], array_values($this->row("SELECT name, data_source_profile_id FROM data_template_data WHERE local_data_id = $id")));
    }

    public function testAnEmptyFieldIsRefusedOnlyWhereATemplateAsksForIt(): void
    {
        // Data source 40 reads SNMP without a device; most of its SNMP fields are empty, and none may stay empty by itself.
        self::assertSame([true], array_values(array_unique(array_column($this->ok('find', [], 40)['custom_fields'], 'allow_nulls'))));
        $this->ok('save', $this->post(40, ['custom_2' => '']), 40);
        self::assertSame(['', 'kept secret'], [$this->custom(40)['2'], $this->custom(40)['4']]);

        self::assertSame([false], array_column($this->ok('find', [], 41)['custom_fields'], 'allow_nulls'));
        self::assertSame('custom_15', $this->refused('rejected', 'save', $this->post(41, ['custom_15' => '']), 41)['field']);
        $this->db->exec("UPDATE data_input_fields SET allow_nulls = 'on' WHERE id = 15");
        $this->ok('save', $this->post(41, ['custom_15' => '']), 41);
        self::assertSame('', $this->custom(41)['15']);
    }

    public function testAnItemNameMayHaveAHyphen(): void
    {
        $this->ok('save', $this->post(40, ['rrd_640_data_source_name' => 'in-octets']), 40);
        self::assertSame('in-octets', $this->row('SELECT data_source_name FROM data_template_rrd WHERE id = 640')['data_source_name']);

        $before = $this->state();
        foreach (['in octets', 'in.octets', ''] as $name) {
            try {
                $this->post(40, ['rrd_640_data_source_name' => $name]);
                self::fail($name . ' was accepted');
            } catch (DataSourceRejected $error) {
                self::assertSame('rrd_640_data_source_name', $error->field, $name);
            }
        }
        self::assertSame($before, $this->state());
    }

    public function testATemplateCanLeaveADeviceFieldToItsDataSources(): void
    {
        $this->db->exec('UPDATE data_local SET host_id = 12 WHERE id = 43');
        $fields = array_column($this->ok('find', [], 43)['custom_fields'], null, 'id');
        self::assertSame([[false, true], [true, false]], array_map(static fn(int $id): array => [$fields[$id]['editable'], $fields[$id]['host_derived']], [1, 2]));

        $this->ok('save', $this->post(43, ['custom_2' => 'own community']), 43);
        self::assertSame(['own community', 'allowed.invalid'], [$this->custom(43)['2'], $this->row('SELECT hostname FROM host WHERE id = 12')['hostname']]);
        self::assertSame('own community', $this->row('SELECT snmp_community FROM poller_item WHERE local_data_id = 43')['snmp_community']);
    }

    public function testASaveThatATableCannotTakeStoresNothing(): void
    {
        $before = $this->state();
        // sql_save() reports a missing column by its return value only. A table restored from another version lacks one.
        foreach (['data_local' => 'data_template_id', 'data_template_data' => 'data_source_profile_id', 'data_template_rrd' => 'data_source_type_id'] as $table => $column) {
            $this->db->exec("ALTER TABLE $table RENAME COLUMN $column TO other");
            $this->refused('failed', 'save', $this->settings(0, 0, [], [self::ITEM]), 0, 'create, ' . $table);
            if ($table !== 'data_local') {
                $this->refused('failed', 'save', $this->post(40, ['ds_name' => 'Changed', 'rrd_640_rrd_maximum' => '900']), 40, 'edit, ' . $table);
            }
            $this->db->exec("ALTER TABLE $table RENAME COLUMN other TO $column");
            self::assertSame($before, $this->state(), $table);
        }

        // A data template is copied by the library, which does not say that a table took nothing.
        foreach (['data_template_data' => 'data_source_path', 'data_template_rrd' => 'local_data_template_rrd_id'] as $table => $column) {
            $this->db->exec("ALTER TABLE $table RENAME COLUMN $column TO other");
            $this->refused('failed', 'save', $this->settings(3, 0), 0, 'from a template, ' . $table);
            $this->db->exec("ALTER TABLE $table RENAME COLUMN other TO $column");
            self::assertSame($before, $this->state(), $table);
        }

        // A trigger of the installation removes a data source once it has its new title; the save has nothing to confirm then.
        $this->db->exec("CREATE TRIGGER own_cleaning AFTER UPDATE ON data_template_data FOR EACH ROW
            IF NEW.name_cache <> OLD.name_cache THEN DELETE FROM data_local WHERE id = OLD.local_data_id; END IF");
        $this->refused('not_found', 'save', $this->post(40, ['ds_name' => 'Changed']), 40, 'removed by a trigger');
        $this->db->exec('DROP TRIGGER own_cleaning');
        self::assertSame($before, $this->state());
    }

    public function testTheWorkerServesOnlyItsOwnActorsAndCommands(): void
    {
        $before = $this->state();
        $this->refused('rejected', 'explode', []);
        [$exit, $answer] = $this->runWorker(self::WORKER, self::MARKER, 9, 'list', [], 0, '2');
        self::assertSame([1, 'failed'], [$exit, $answer['status']]);
        foreach ([8, 3] as $realm) {
            $this->db->exec("DELETE FROM user_auth_realm WHERE realm_id = $realm");
            foreach (['list' => 0, 'find' => 40, 'save' => 40, 'toggle' => 40] as $action => $id) {
                self::assertSame([], $this->refused('denied', $action, [], $id));
            }
            $this->db->exec("INSERT INTO user_auth_realm (user_id, realm_id) VALUES (9, $realm)");
        }
        self::assertSame([], self::withUnremovableBuffer(fn(): array => $this->refused('failed', 'find', [], 40)));
        self::assertSame($before, $this->state());
    }

    /**
     * The payload of a save, as DataSourceEdit::toArray() gives it.
     *
     * @param array<string, string> $source
     * @param array<int, mixed> $items
     * @param array<int, mixed> $custom
     * @return array{settings: array<string, mixed>}
     */
    private function settings(int $template, int $device, array $source = [], array $items = [], array $custom = []): array
    {
        $new = $items !== [] && array_key_first($items) === 0;

        return ['settings' => ['data_template_id' => $template, 'host_id' => $device, 'untemplated' => $new, 'source_fields' => $new ? array_replace(self::SOURCE, $source) : $source, 'rrd_fields' => $items, 'custom_values' => $custom]];
    }

    /**
     * What the form of a data source posts after these changes to it.
     *
     * @param array<string, mixed> $change
     * @param array<string, mixed> $options of the form
     * @return array{settings: array<string, mixed>, revision: string}
     */
    private function post(int $id, array $change, array $options = []): array
    {
        $state = DataSourceEditorState::fromArray($this->ok('find', $options, $id));

        return ['settings' => $state->edit(array_replace($state->formData(), $change))->toArray(), 'revision' => $state->revision];
    }

    /**
     * @param array<string, mixed> $state
     * @return list<array{int, string, bool, string}> id, name, editable, value of each custom field
     */
    private function fields(array $state): array
    {
        return array_map(static fn(array $field): array => [$field['id'], $field['name'], $field['editable'], $field['value']], $state['custom_fields']);
    }

    /** The revision the confirmation page is given. */
    private function revision(int $id): string
    {
        return $this->revisions([$id])[$id];
    }

    /**
     * @param list<int> $ids
     * @return array<int, string>
     */
    private function revisions(array $ids): array
    {
        return array_column($this->ok('select', ['operation' => 'enable', 'ids' => $ids])['items'], 'revision', 'id');
    }

    /**
     * @param array<int, string> $revisions
     * @param array<string, int> $options
     * @return array<string, mixed>
     */
    private function apply(string $operation, array $revisions, array $options = []): array
    {
        return $this->ok('apply', ['operation' => $operation, 'revisions' => $revisions, 'options' => $options]);
    }

    /** @return array<int, ?string> the custom values of a data source by field */
    private function custom(int $id): array
    {
        return $this->db->query("SELECT did.data_input_field_id, did.value FROM data_input_data did INNER JOIN data_template_data dtd ON dtd.id = did.data_template_data_id WHERE dtd.local_data_id = $id ORDER BY did.data_input_field_id")->fetchAll(\PDO::FETCH_KEY_PAIR);
    }
}
