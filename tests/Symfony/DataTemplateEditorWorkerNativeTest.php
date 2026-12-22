<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

require_once __DIR__ . '/DataEditorRequests.php';

use Kadupul\Graphing\Domain\DataTemplateEditorState;
use PHPUnit\Framework\TestCase;

/**
 * Runs the unchanged bin/legacy-data-template-editor.php for what the old
 * data_templates.php did: its form, its save and its bulk actions. The expected
 * values are those of the old page, unless a test names a difference. A save is
 * built from the form's own state, so it posts what an unchanged form posts.
 *
 * The list of data templates is part of the administration catalog.
 */
final class DataTemplateEditorWorkerNativeTest extends TestCase
{
    use DataEditorRequests;

    private const string WORKER = 'bin/legacy-data-template-editor.php';
    private const string MARKER = 'KADUPUL_DATA_TEMPLATE_RESULT';
    private const array TABLES = [
        'data_template' => 'id', 'data_template_data' => 'id', 'data_template_rrd' => 'id', 'data_input_data' => 'data_template_data_id, data_input_field_id', 'poller_item' => 'local_data_id, rrd_name',
        'graph_templates_item' => 'id', 'snmp_query_graph_rrd' => 'data_template_rrd_id', 'snmp_query_graph_rrd_sv' => 'id', 'poller_data_template_field_mappings' => 'data_template_id, data_name, data_source_names',
    ];

    public static function setUpBeforeClass(): void
    {
        self::prepareCandidate('data-template-editor', self::WORKER);
    }

    /**
     * Template 3 is used by data source 41 on device 12 and by data source 44,
     * which has no device. Template 4 has two items and no user, template 5
     * reads SNMP, template 6 reads a data query and template 7 is drawn by a
     * graph template only.
     */
    protected function setUp(): void
    {
        $this->createSchema('kadupul_graph_template_');
        $this->db->exec("REPLACE INTO settings (name, value) VALUES ('auth_method', '1');
            INSERT INTO user_auth (id, username, password, realm, full_name, enabled) VALUES (9, 'operator', '', 0, 'Operator', 'on');
            INSERT INTO user_auth_realm (user_id, realm_id) VALUES (9, 8), (9, 11);
            DELETE FROM data_input_data; INSERT INTO host (id, description, hostname, snmp_community, snmp_version) VALUES (12, 'Device', 'device.invalid', 'from-device', 2);
            INSERT INTO data_template (id, hash, name) VALUES (3, REPEAT('3', 32), 'Partition'), (4, REPEAT('4', 32), 'Load'), (5, REPEAT('5', 32), 'Value'), (6, REPEAT('6', 32), 'Interface'), (7, REPEAT('7', 32), 'Drawn');
            INSERT INTO data_template_data (id, data_template_id, data_input_id, name, active, rrd_step, data_source_profile_id) VALUES (3, 3, 3, 'Free', 'on', 300, 1), (4, 4, 4, 'Load', '', 300, 1), (5, 5, 1, 'Value', 'on', 300, 1), (6, 6, 2, 'Octets', 'on', 300, 1), (7, 7, 3, 'Drawn', 'on', 300, 1);
            INSERT INTO data_template_rrd (id, hash, data_template_id, data_source_name, rrd_minimum, rrd_maximum, rrd_heartbeat, data_source_type_id, data_input_field_id) VALUES
                (603, REPEAT('a', 32), 3, 'kilobytes', '0', '500', 600, 1, 16), (604, REPEAT('b', 32), 4, 'one', '0', '500', 600, 1, 17), (605, REPEAT('c', 32), 4, 'five', '0', 'U', 600, 1, 18),
                (606, REPEAT('d', 32), 5, 'value', '0', 'U', 600, 2, 0), (607, REPEAT('e', 32), 6, 'octets', '0', 'U', 600, 2, 0), (608, REPEAT('f', 32), 7, 'kilobytes', '0', 'U', 600, 1, 16);
            INSERT INTO data_input_data (data_input_field_id, data_template_data_id, t_value, value) VALUES (15, 3, '', '/'), (2, 5, 'on', 'public'), (4, 5, '', 'kept secret'), (6, 5, '', '.1.3.6'), (12, 6, 'on', 'kept type'), (15, 7, 'on', '');
            INSERT INTO data_local (id, host_id, data_template_id) VALUES (41, 12, 3), (44, 0, 3);
            INSERT INTO data_template_data (id, local_data_template_data_id, local_data_id, data_template_id, data_input_id, name, name_cache, active, rrd_step, data_source_profile_id) VALUES (41, 3, 41, 3, 3, 'Own', 'Own', 'on', 300, 1), (44, 3, 44, 3, 3, 'Free', 'Free', 'on', 300, 1);
            INSERT INTO data_template_rrd (id, hash, local_data_template_rrd_id, local_data_id, data_template_id, data_source_name, rrd_maximum, rrd_heartbeat, data_source_type_id, data_input_field_id) VALUES (651, '', 603, 41, 3, 'kilobytes', '700', 600, 1, 16), (654, '', 603, 44, 3, 'kilobytes', '500', 600, 1, 16);
            INSERT INTO data_input_data (data_input_field_id, data_template_data_id, t_value, value) VALUES (15, 41, '', '/'), (15, 44, '', '/');
            INSERT INTO graph_templates_item (id, hash, local_graph_id, graph_template_id, task_item_id, graph_type_id, sequence) VALUES (801, REPEAT('8', 32), 0, 1, 603, 4, 1), (802, REPEAT('9', 32), 0, 1, 608, 4, 2)");
    }

    public function testTheFormShowsTheStoredTemplate(): void
    {
        $state = $this->ok('find', [], 3);
        self::assertSame([['id' => 3, 'name' => 'Partition'], 3, 603, 603, true, 2, false, 3, 'Unix - Get Free Disk Space', true], array_values(array_intersect_key($state, array_flip(['template', 'data_template_data_id', 'data_template_rrd_id', 'view_rrd', 'in_use', 'data_sources', 'is_snmp_get', 'nonsystem_data_input_id', 'data_input_name', 'has_output_field_selector']))));
        self::assertSame([
            'data_input_id' => 3, 't_name' => false, 'name' => 'Free', 't_active' => false, 'active' => true, 't_data_source_profile_id' => false, 'data_source_profile_id' => 1,
            't_rrd_maximum' => false, 'rrd_maximum' => '500', 't_rrd_minimum' => false, 'rrd_minimum' => '0', 't_data_source_type_id' => false, 'data_source_type_id' => 1,
            't_data_source_name' => false, 'data_source_name' => 'kilobytes', 't_data_input_field_id' => false, 'data_input_field_id' => 16,
        ], $state['values']);
        self::assertSame([['partition', 'Disk Partition', '/', false, false]], $this->fields($state));
        self::assertSame([0 => 'Not Selected', 16 => 'kilobytes - Kilobytes Free'], $state['choices']['output_fields']);
        self::assertSame([3 => '1 Minute Collection', 2 => '30 Second Collection', 1 => '5 Minute Collection'], $state['choices']['profiles']);
        self::assertSame([], $state['missing_output_warnings']);

        // The first item by name, or the one that is asked for.
        self::assertSame([[['id' => 605, 'name' => 'five'], ['id' => 604, 'name' => 'one']], 605], [$this->ok('find', [], 4)['rrd_tabs'], $this->ok('find', [], 4)['data_template_rrd_id']]);
        self::assertSame(['one', false, false, 0], (static fn(array $state): array => [$state['values']['data_source_name'], $state['values']['active'], $state['in_use'], $state['data_sources']])($this->ok('find', ['view_rrd' => 604], 4)));

        // An item without its output field collects nothing, so the form says which.
        $this->db->exec('UPDATE data_template_rrd SET data_input_field_id = 0 WHERE id = 604');
        self::assertSame(['one'], $this->ok('find', [], 4)['missing_output_warnings']);
    }

    public function testTheFormTellsWhereAFieldOfTheInputMethodComesFrom(): void
    {
        $state = $this->ok('find', [], 5);
        self::assertSame([true, 0, false, [0 => 'Not Selected']], [$state['is_snmp_get'], $state['nonsystem_data_input_id'], $state['has_output_field_selector'], $state['choices']['output_fields']]);
        $fields = array_column($state['custom_fields'], null, 'data_name');
        self::assertSame(['public', true, false], [$fields['snmp_community']['value'], $fields['snmp_community']['override'], $fields['snmp_community']['derived_hint']]);
        self::assertTrue($fields['management_ip']['derived_hint']);
        self::assertStringContainsString('hostname', $fields['management_ip']['help']);
        // A credential is never sent to the browser; the form says only that one is stored.
        self::assertSame(['', true, true], [$fields['snmp_password']['value'], $fields['snmp_password']['secret'], $fields['snmp_password']['has_stored_secret']]);
        self::assertStringNotContainsString('kept secret', json_encode($state, JSON_THROW_ON_ERROR));

        // The data query fills its own fields and the device its id.
        $this->db->exec("INSERT INTO data_input_fields (id, hash, data_input_id, name, data_name, input_output, type_code) VALUES (90, REPEAT('0', 32), 2, 'Device', 'device', 'in', 'host_id')");
        $fields = array_column($this->ok('find', [], 6)['custom_fields'], null, 'data_name');
        self::assertSame(['kept type', true, true], [$fields['index_type']['value'], $fields['index_type']['disabled'], $fields['index_type']['override']]);
        self::assertSame([true, false], [$fields['device']['disabled'], $fields['device']['override']]);
        self::assertFalse($fields['snmp_community']['disabled']);
    }

    public function testTheFormOfANewTemplate(): void
    {
        $state = $this->ok('find', []);
        self::assertSame([null, 0, 0, 0, false, 0, '', [], [], []], array_values(array_intersect_key($state, array_flip(['template', 'data_template_data_id', 'data_template_rrd_id', 'view_rrd', 'in_use', 'data_sources', 'revision', 'rrd_tabs', 'custom_fields', 'missing_output_warnings']))));
        // No input method is chosen yet, and profile 1 is the one marked as the default.
        self::assertSame([0, 1, true, 'ds', '0', 'U', 1], array_map(static fn(string $field): mixed => $state['values'][$field], ['data_input_id', 'data_source_profile_id', 'active', 'data_source_name', 'rrd_minimum', 'rrd_maximum', 'data_source_type_id']));
        self::assertSame([0 => 'None', 11 => 'Get Script Data (Indexed)'], array_slice($state['choices']['data_inputs'], 0, 2, true));
        self::assertSame('GAUGE', $state['choices']['source_types'][1]);
    }

    public function testAnAbsentTemplateOrItemIsNotOpened(): void
    {
        $this->db->exec('DELETE FROM data_template_rrd WHERE id = 607');
        foreach ([[999, 0, 'Data Template not found.'], [4, 603, 'Data Template item not found.'], [6, 607, 'Data Template item not found.'], [0, 603, 'Data Template item not found.']] as [$id, $item, $message]) {
            self::assertSame($message, $this->refused('not_found', 'find', ['view_rrd' => $item], $id)['message']);
        }
        self::assertSame([[], 0], [$this->ok('find', [], 6)['rrd_tabs'], $this->ok('find', [], 6)['data_template_rrd_id']]);
        foreach ([-1, '603', 4294967296] as $item) {
            $this->refused('invalid', 'find', ['view_rrd' => $item], 4);
        }
    }

    public function testANewTemplateIsStoredWithItsFirstItem(): void
    {
        $saved = $this->save(0, ['template_name' => ' New ', 't_name' => true, 'name' => '|host_description| - New', 'data_input_id' => '4', 'data_source_profile_id' => '3', 'active' => false, 'rrd_maximum' => '100', 'data_source_name' => 'load']);
        $id = $saved['id'];

        self::assertSame('New', $this->row("SELECT name FROM data_template WHERE id = $id AND hash REGEXP '^[0-9a-f]{32}$'")['name']);
        self::assertSame(['0', '0', '4', 'on', '|host_description| - New', '', '', '60', '3'], array_values($this->row("SELECT local_data_id, local_data_template_data_id, data_input_id, t_name, name, t_active, active, rrd_step, data_source_profile_id FROM data_template_data WHERE data_template_id = $id")));
        // The output field is asked for once the template has its input method.
        self::assertSame([(string) $saved['rrd_id'], '0', 'load', '0', '100', '600', '1', '0'], array_values($this->row("SELECT id, local_data_id, data_source_name, rrd_minimum, rrd_maximum, rrd_heartbeat, data_source_type_id, data_input_field_id FROM data_template_rrd WHERE data_template_id = $id AND hash REGEXP '^[0-9a-f]{32}$'")));
    }

    public function testASaveReachesTheDataSourcesOfTheTemplate(): void
    {
        self::assertSame(['id' => 3, 'rrd_id' => 603], $this->save(3, ['template_name' => 'Partitions', 'name' => 'Space', 'data_source_profile_id' => '3', 'rrd_maximum' => '900', 'custom_partition' => ' /srv ']));

        self::assertSame(['Partitions', '33333333333333333333333333333333'], array_values($this->row('SELECT name, hash FROM data_template WHERE id = 3')));
        foreach ([0, 41, 44] as $source) {
            self::assertSame(['Space', '3'], array_values($this->row("SELECT name, data_source_profile_id FROM data_template_data WHERE data_template_id = 3 AND local_data_id = $source")), 'data source ' . $source);
            self::assertSame(['900', 'kilobytes', '16'], array_values($this->row("SELECT rrd_maximum, data_source_name, data_input_field_id FROM data_template_rrd WHERE data_template_id = 3 AND local_data_id = $source")), 'data source ' . $source);
        }
        self::assertSame(['/srv', '/srv', '/srv'], $this->column('SELECT value FROM data_input_data WHERE data_input_field_id = 15 AND data_template_data_id IN (3, 41, 44)'));
        self::assertSame(['Space', 'Space'], $this->column('SELECT name_cache FROM data_template_data WHERE local_data_id > 0'));
        // The step belongs to the profile of the template; the RRDfiles of its data sources keep theirs.
        self::assertSame('60', $this->row('SELECT rrd_step FROM data_template_data WHERE id = 3')['rrd_step']);
        // The poller runs the script for both, with a device or without one.
        foreach ([41, 44] as $source) {
            self::assertStringEndsWith("diskfree.sh '/srv'", (string) $this->row("SELECT MAX(arg1) AS arg1 FROM poller_item WHERE local_data_id = $source")['arg1'], 'data source ' . $source);
        }
        self::assertSame([['3', 'kilobytes', 'kilobytes']], array_map(array_values(...), $this->db->query('SELECT data_template_id, data_name, data_source_names FROM poller_data_template_field_mappings')->fetchAll(\PDO::FETCH_ASSOC)));
    }

    public function testAnOpenFieldKeepsTheValueOfEachDataSource(): void
    {
        $this->save(3, ['t_name' => true, 'name' => '', 't_active' => true, 'active' => false, 't_data_source_profile_id' => true, 'data_source_profile_id' => '2', 't_rrd_maximum' => true, 'rrd_maximum' => '', 't_rrd_minimum' => true, 'rrd_minimum' => '', 't_data_input_field_id' => true, 't_custom_partition' => true, 'custom_partition' => '']);

        self::assertSame(['on', '', 'on', '', 'on', '2'], array_values($this->row('SELECT t_name, name, t_active, active, t_data_source_profile_id, data_source_profile_id FROM data_template_data WHERE id = 3')));
        self::assertSame(['Own', 'on', '1'], array_values($this->row('SELECT name, active, data_source_profile_id FROM data_template_data WHERE id = 41')));
        self::assertSame(['on', '', 'on', '', 'on'], array_values($this->row('SELECT t_rrd_maximum, rrd_maximum, t_rrd_minimum, rrd_minimum, t_data_input_field_id FROM data_template_rrd WHERE id = 603')));
        self::assertSame('700', $this->row('SELECT rrd_maximum FROM data_template_rrd WHERE id = 651')['rrd_maximum']);
        // The template needs no output field of its own while every data source chooses one.
        $chosen = $this->column('SELECT data_input_field_id FROM data_template_rrd WHERE id IN (651, 654) ORDER BY id');
        $this->save(3, ['data_input_field_id' => '0']);
        self::assertSame(['on', '0'], array_values($this->row('SELECT t_data_input_field_id, data_input_field_id FROM data_template_rrd WHERE id = 603')));
        self::assertSame(['16', '16'], $chosen);
        self::assertSame($chosen, $this->column('SELECT data_input_field_id FROM data_template_rrd WHERE id IN (651, 654) ORDER BY id'));
        self::assertSame([['3', 'on', ''], ['41', '', '/'], ['44', '', '/']], array_map(array_values(...), $this->db->query('SELECT data_template_data_id, t_value, value FROM data_input_data WHERE data_input_field_id = 15 AND data_template_data_id IN (3, 41, 44) ORDER BY data_template_data_id')->fetchAll(\PDO::FETCH_ASSOC)));
    }

    public function testATemplateMayHaveNoInputMethodAndNoOutputField(): void
    {
        $id = $this->save(0, ['template_name' => 'Empty', 'name' => 'Empty'])['id'];
        self::assertSame(['0', '1'], array_values($this->row("SELECT data_input_id, data_source_profile_id FROM data_template_data WHERE data_template_id = $id")));

        // A save of something else chooses neither for the user.
        $this->save($id, ['template_name' => 'Still empty']);
        self::assertSame('0', $this->row("SELECT data_input_id FROM data_template_data WHERE data_template_id = $id")['data_input_id']);
        $this->db->exec('UPDATE data_template_rrd SET data_input_field_id = 0 WHERE id = 605');
        $this->save(4, ['template_name' => 'Renamed']);
        self::assertSame('0', $this->row('SELECT data_input_field_id FROM data_template_rrd WHERE id = 605')['data_input_field_id']);
    }

    public function testAnotherInputMethodBringsItsOwnFields(): void
    {
        // The form of template 4 cannot show the partition yet, so a missing one is no error of the user.
        $this->save(4, ['data_input_id' => '3']);
        self::assertSame(['3', '0'], array_values($this->row('SELECT data_input_id, (SELECT data_input_field_id FROM data_template_rrd WHERE id = 605) FROM data_template_data WHERE id = 4')));
        self::assertSame([], $this->column('SELECT value FROM data_input_data WHERE data_template_data_id = 4'));

        self::assertSame([['partition', 'Disk Partition', '', false, false]], $this->fields($this->ok('find', [], 4)));
        self::assertSame('custom_partition', $this->refused('invalid', 'save', $this->edit(4, []), 4)['field']);
        $this->save(4, ['custom_partition' => '/srv']);
        self::assertSame(['/srv'], $this->column('SELECT value FROM data_input_data WHERE data_template_data_id = 4'));
    }

    public function testACredentialIsKeptReplacedOrCleared(): void
    {
        $stored = fn(): ?string => $this->row('SELECT value FROM data_input_data WHERE data_input_field_id = 4 AND data_template_data_id = 5')['value'];
        foreach ([[[], 'kept secret'], [['custom_snmp_password' => ' new secret '], 'new secret'], [['clear_custom_snmp_password' => true, 'custom_snmp_password' => 'ignored'], '']] as [$change, $expected]) {
            $this->save(5, $change);
            self::assertSame($expected, $stored());
        }
        self::assertSame(['on', 'public'], array_values($this->row('SELECT t_value, value FROM data_input_data WHERE data_input_field_id = 2 AND data_template_data_id = 5')));
    }

    public function testTheFieldsOfADataQueryAreNotTheUsers(): void
    {
        $this->db->exec("INSERT INTO data_input_fields (id, hash, data_input_id, name, data_name, input_output, type_code) VALUES (90, REPEAT('0', 32), 2, 'Device', 'device', 'in', 'host_id')");
        $payload = $this->edit(6, []);
        foreach (['index_type', 'device'] as $field) {
            $payload['settings']['custom_data'][$field] = ['override' => $field === 'device', 'value' => 'forged', 'clear' => false];
        }
        $this->ok('save', $payload, 6);
        self::assertSame([['12', 'on', 'kept type'], ['90', '', '']], array_map(array_values(...), $this->db->query('SELECT data_input_field_id, t_value, value FROM data_input_data WHERE data_template_data_id = 6 AND data_input_field_id IN (12, 90) ORDER BY 1')->fetchAll(\PDO::FETCH_ASSOC)));

        // Another plugin's method may use the same names without their hashes; a used template keeps them.
        $this->db->exec("INSERT INTO data_input_fields (id, hash, data_input_id, name, data_name, input_output, type_code) VALUES (91, REPEAT('0', 32), 3, 'Index', 'index_value', 'in', '');
            INSERT INTO data_input_data (data_input_field_id, data_template_data_id, t_value, value) VALUES (91, 3, '', 'kept value')");
        $payload = $this->edit(3, []);
        $payload['settings']['custom_data']['index_value'] = ['override' => true, 'value' => 'forged', 'clear' => false];
        $this->ok('save', $payload, 3);
        self::assertSame(['', 'kept value'], array_values($this->row('SELECT t_value, value FROM data_input_data WHERE data_input_field_id = 91 AND data_template_data_id = 3')));
    }

    public function testARefusedSaveStoresNothing(): void
    {
        $this->db->exec("UPDATE data_input_fields SET regexp_match = '^[^s]' WHERE id = 15; INSERT INTO data_source_profiles (id, hash, name, step, heartbeat) VALUES (9, REPEAT('9', 32), 'Broken', 0, 600)");
        $before = $this->state();
        foreach ([
            'no name' => [3, ['template_name' => ' '], 'template_name'],
            'no data source name' => [3, ['name' => ''], 'name'],
            'no maximum' => [3, ['rrd_maximum' => ''], 'rrd_maximum'],
            'a minimum in words' => [3, ['rrd_minimum' => 'none'], 'rrd_minimum'],
            'a maximum below the minimum' => [3, ['rrd_minimum' => '10', 'rrd_maximum' => '10'], 'rrd_maximum'],
            'an unknown profile' => [3, ['data_source_profile_id' => '99'], 'data_source_profile_id'],
            'a profile without a step' => [3, ['data_source_profile_id' => '9'], 'data_source_profile_id'],
            'an unknown input method' => [4, ['data_input_id' => '99'], 'data_input_id'],
            'an unknown data source type' => [4, ['data_source_type_id' => '99'], 'data_source_type_id'],
            'an output field of another method' => [4, ['data_input_field_id' => '16'], 'data_input_field_id'],
            'an item name with a space' => [4, ['data_source_name' => 'a b'], 'data_source_name'],
            'the name of the other item' => [4, ['data_source_name' => 'ONE'], 'data_source_name'],
            'an empty field that the data source cannot fill' => [3, ['custom_partition' => ''], 'custom_partition'],
            'a value against the pattern of its field' => [3, ['custom_partition' => 'srv'], 'custom_partition'],
            // Data sources and their RRDfiles depend on these.
            'the input method of a used template' => [3, ['data_input_id' => '4'], 'data_input_id'],
            'the item name of a used template' => [3, ['data_source_name' => 'other'], 'data_source_name'],
            'an open item name of a used template' => [3, ['t_data_source_name' => true], 'data_source_name'],
            'the type of a used template' => [3, ['data_source_type_id' => 2], 'data_source_type_id'],
            'the data row of another template' => [3, ['data_template_data_id' => 4], 'data_template_data_id'],
            'the item of another template' => [3, ['data_template_rrd_id' => 604], 'data_template_rrd_id'],
        ] as $case => [$id, $change, $field]) {
            // The form keeps some of these from being posted, so they are changed after it.
            $payload = $this->edit($id, []);
            foreach ($change as $name => $value) {
                if (str_starts_with($name, 'custom_')) {
                    $payload['settings']['custom_data'][substr($name, 7)]['value'] = $value;
                } else {
                    $payload['settings'][$name] = $value;
                }
            }
            self::assertSame($field, $this->refused('invalid', 'save', $payload, $id, $case)['field'], $case);
        }
        $payload = $this->edit(3, []);
        $this->refused('not_found', 'save', $payload, 999);
        $this->refused('invalid', 'save', $payload);
        $this->refused('invalid', 'save', ['settings' => 'all of them'], 3);
        self::assertSame($before, $this->state());

        // A template whose items are gone names none, and a claimed one is refused.
        $this->db->exec('DELETE FROM data_template_rrd WHERE id = 607');
        $payload = $this->edit(6, []);
        $payload['settings']['data_template_rrd_id'] = 607;
        self::assertSame('data_template_rrd_id', $this->refused('invalid', 'save', $payload, 6)['field']);

        // Someone else saves first.
        $payload = $this->edit(3, ['template_name' => 'Changed']);
        $this->db->exec("UPDATE data_template_rrd SET rrd_maximum = '600' WHERE id = 603");
        $before = $this->state();
        $this->refused('conflict', 'save', $payload, 3);
        $this->refused('conflict', 'save', ['revision' => null] + $payload, 3);
        self::assertSame($before, $this->state());
    }

    public function testASaveThatIsNotStoredAsGivenStoresNothing(): void
    {
        $new = $this->edit(0, ['template_name' => 'Fresh', 'name' => 'Fresh']);
        $before = $this->state();
        // sql_save() reports a missing column by its return value only. A table restored from another version lacks one.
        foreach (['data_template' => 'name', 'data_template_data' => 'rrd_step', 'data_template_rrd' => 'rrd_heartbeat'] as $table => $column) {
            $this->db->exec("ALTER TABLE $table RENAME COLUMN $column TO other");
            $this->refused('failed', 'save', $new, 0, $table);
            $this->db->exec("ALTER TABLE $table RENAME COLUMN other TO $column");
        }

        // A trigger of the installation names every template itself.
        $this->db->exec("CREATE TRIGGER own_name BEFORE INSERT ON data_template FOR EACH ROW SET NEW.name = 'Named by a trigger'");
        $this->refused('failed', 'save', $new, 0, 'renamed');
        $this->refused('failed', 'duplicate', ['revisions' => $this->revisions([4, 7]), 'title_format' => '<template_title> (1)'], 0, 'renamed copy');
        $this->db->exec('DROP TRIGGER own_name');

        // Or one removes a template together with its settings, so there is none left to delete.
        $this->db->exec('CREATE TRIGGER own_cleaning AFTER DELETE ON data_template_data FOR EACH ROW DELETE FROM data_template WHERE id = OLD.data_template_id');
        $this->refused('conflict', 'delete', ['revisions' => $this->revisions([4])], 0, 'already deleted');
        $this->db->exec('DROP TRIGGER own_cleaning');
        self::assertSame($before, $this->state());

        // A table that lost its AUTO_INCREMENT in a restore gives every new row the id 0.
        $revision = $this->ok('find', [], 4)['revision'];
        $this->db->exec('ALTER TABLE data_template_rrd MODIFY id int(10) unsigned NOT NULL DEFAULT 0');
        $this->refused('failed', 'rrd_add', ['revision' => $revision], 4);
        self::assertSame($before, $this->state());
    }

    public function testATemplateWithoutSettingsIsCompletedByASave(): void
    {
        $this->db->exec('DELETE FROM data_template_data WHERE id = 4');
        $state = $this->ok('find', [], 4);
        self::assertSame([0, []], [$state['data_template_data_id'], $state['custom_fields']]);
        $this->save(4, ['name' => 'Repaired']);
        self::assertSame(['Repaired', '0', '4'], array_values($this->row('SELECT name, local_data_id, data_template_id FROM data_template_data WHERE data_template_id = 4 AND local_data_id = 0')));
    }

    public function testAnItemIsAddedUnderAFreeName(): void
    {
        $add = fn(int $id): array => $this->ok('rrd_add', ['revision' => $this->ok('find', [], $id)['revision']], $id);
        $first = $add(4)['rrd_id'];
        $second = $add(4)['rrd_id'];
        self::assertSame([['ds', '0', 'U', '600', '1'], ['ds_1', '0', 'U', '600', '1']], array_map(array_values(...), $this->db->query("SELECT data_source_name, rrd_minimum, rrd_maximum, rrd_heartbeat, data_source_type_id FROM data_template_rrd WHERE id IN ($first, $second) AND hash REGEXP '^[0-9a-f]{32}$' ORDER BY id")->fetchAll(\PDO::FETCH_ASSOC)));

        // The heartbeat is that of the profile.
        $this->db->exec('UPDATE data_template_data SET data_source_profile_id = 2 WHERE id = 7');
        self::assertSame('1200', $this->row('SELECT rrd_heartbeat FROM data_template_rrd WHERE id = ' . $add(7)['rrd_id'])['rrd_heartbeat']);

        $before = $this->state();
        self::assertSame('Data Templates in use cannot add Data Source Items.', $this->refused('invalid', 'rrd_add', ['revision' => $this->ok('find', [], 3)['revision']], 3)['message']);
        self::assertSame('SNMP Get Data Templates support only one Data Source Item.', $this->refused('invalid', 'rrd_add', ['revision' => $this->ok('find', [], 5)['revision']], 5)['message']);
        $this->refused('conflict', 'rrd_add', ['revision' => str_repeat('0', 64)], 4);
        $this->refused('not_found', 'rrd_add', ['revision' => str_repeat('0', 64)], 999);
        $this->refused('invalid', 'rrd_add', ['revision' => 'none'], 4);
        self::assertSame($before, $this->state());
    }

    public function testAnItemIsRemovedFromTheGraphTemplatesThatDrewIt(): void
    {
        $this->db->exec('UPDATE graph_templates_item SET task_item_id = 604 WHERE id = 802; INSERT INTO snmp_query_graph_rrd (snmp_query_graph_id, data_template_id, data_template_rrd_id, snmp_field_name) VALUES (1, 4, 604, \'x\'), (1, 4, 605, \'y\')');
        $before = $this->state();
        $remove = fn(int $id, mixed $item): array => ['item' => $item, 'revision' => $this->ok('find', [], $id)['revision']];
        self::assertSame('Data Template item not found.', $this->refused('not_found', 'rrd_remove', $remove(4, 603), 4)['message']);
        self::assertSame('Data Templates in use cannot remove Data Source Items.', $this->refused('invalid', 'rrd_remove', $remove(3, 603), 3)['message']);
        self::assertSame('A Data Template must retain at least one Data Source Item.', $this->refused('invalid', 'rrd_remove', $remove(5, 606), 5)['message']);
        $this->refused('invalid', 'rrd_remove', $remove(4, '604'), 4);
        $this->refused('conflict', 'rrd_remove', ['item' => 604, 'revision' => str_repeat('0', 64)], 4);
        self::assertSame($before, $this->state());

        self::assertSame(['item' => 604], $this->ok('rrd_remove', $remove(4, 604), 4));
        self::assertSame(['605'], $this->column('SELECT id FROM data_template_rrd WHERE data_template_id = 4'));
        self::assertSame(['605'], $this->column('SELECT data_template_rrd_id FROM snmp_query_graph_rrd'));
        self::assertSame(['603', '0'], $this->column('SELECT task_item_id FROM graph_templates_item WHERE id IN (801, 802) ORDER BY id'));

        // A data source that lost its template still has items made from this one.
        $this->db->exec("INSERT INTO data_template_rrd (id, hash, data_template_id, data_source_name) VALUES (609, REPEAT('1', 32), 4, 'spare'); UPDATE data_template_rrd SET local_data_template_rrd_id = 609, data_template_id = 0 WHERE id = 651");
        self::assertSame('Data Templates in use cannot remove Data Source Items.', $this->refused('invalid', 'rrd_remove', $remove(4, 609), 4)['message']);
    }

    public function testTheConfirmationNamesTheSelection(): void
    {
        $selection = $this->ok('select', ['ids' => [7, 3, 3, 4]]);
        // Data sources and graph template items both use a template.
        self::assertSame([[3, 'Partition', 3], [4, 'Load', 0], [7, 'Drawn', 1]], array_map(static fn(array $found): array => [$found['id'], $found['name'], $found['usage']], $selection['templates']));
        self::assertSame([3 => '1 Minute Collection', 2 => '30 Second Collection', 1 => '5 Minute Collection'], $selection['profiles']);

        $this->refused('not_found', 'select', ['ids' => [4, 999]]);
        foreach ([[], range(1, 101), ['x'], 'all'] as $ids) {
            $this->refused('invalid', 'select', ['ids' => $ids]);
        }
    }

    public function testADeletedTemplateLeavesNothingBehind(): void
    {
        $this->db->exec("INSERT INTO snmp_query_graph_rrd (snmp_query_graph_id, data_template_id, data_template_rrd_id, snmp_field_name) VALUES (1, 5, 606, 'x'), (1, 3, 603, 'y'); DELETE FROM snmp_query_graph_rrd_sv;
            INSERT INTO snmp_query_graph_rrd_sv (id, hash, snmp_query_graph_id, data_template_id, sequence, field_name, text) VALUES (1, '', 1, 5, 1, 'name', 'x'), (2, '', 1, 3, 1, 'name', 'y');
            INSERT INTO poller_data_template_field_mappings (data_template_id, data_name, data_source_names) VALUES (5, 'x', 'x'), (3, 'y', 'y')");
        self::assertSame([], $this->ok('delete', ['revisions' => $this->revisions([4, 5])]));

        self::assertSame(['3', '6', '7'], $this->column('SELECT id FROM data_template ORDER BY id'));
        foreach (['data_template_data', 'data_template_rrd', 'snmp_query_graph_rrd', 'snmp_query_graph_rrd_sv', 'poller_data_template_field_mappings'] as $table) {
            self::assertSame([], $this->column("SELECT data_template_id FROM $table WHERE data_template_id IN (4, 5)"), $table);
            self::assertContains('3', $this->column("SELECT data_template_id FROM $table"), $table);
        }
        self::assertSame(['3', '6', '7', '41', '44'], $this->column('SELECT DISTINCT data_template_data_id FROM data_input_data ORDER BY 1'));
    }

    public function testATemplateIsDuplicatedWithItsItemsAndValues(): void
    {
        $created = $this->ok('duplicate', ['revisions' => $this->revisions([3, 4]), 'title_format' => ' Copy of <template_title> '])['ids'];
        self::assertSame(['Copy of Partition', 'Copy of Load'], $this->column('SELECT name FROM data_template WHERE id IN (' . implode(',', $created) . ') ORDER BY id'));
        self::assertSame(['0', '3', 'Free', '300', '1'], array_values($this->row('SELECT local_data_id, data_input_id, name, rrd_step, data_source_profile_id FROM data_template_data WHERE data_template_id = ' . $created[0])));
        self::assertSame(['one', 'five'], $this->column('SELECT data_source_name FROM data_template_rrd WHERE data_template_id = ' . $created[1] . ' ORDER BY id'));
        self::assertSame(['/'], $this->column('SELECT did.value FROM data_input_data did INNER JOIN data_template_data dtd ON dtd.id = did.data_template_data_id WHERE dtd.data_template_id = ' . $created[0]));
        // The data sources stay with the original.
        self::assertSame(['3', '3'], $this->column('SELECT data_template_id FROM data_local'));
    }

    public function testANewProfileChangesTheTemplatesAndNotTheirDataSources(): void
    {
        self::assertSame([], $this->ok('change_profile', ['revisions' => $this->revisions([3, 4]), 'profile_id' => 2]));
        self::assertSame([['2', '30'], ['2', '30'], ['1', '300'], ['1', '300'], ['1', '300'], ['1', '300'], ['1', '300']], array_map(array_values(...), $this->db->query('SELECT data_source_profile_id, rrd_step FROM data_template_data ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC)));
        self::assertSame(['603', '604', '605'], $this->column('SELECT id FROM data_template_rrd WHERE rrd_heartbeat = 1200 ORDER BY id'));
    }

    public function testARefusedBulkActionChangesNothing(): void
    {
        $this->db->exec("INSERT INTO data_source_profiles (id, hash, name, step, heartbeat) VALUES (9, REPEAT('9', 32), 'Broken', 0, 600)");
        $revisions = $this->revisions([4, 5]);
        $before = $this->state();
        $options = ['delete' => [], 'duplicate' => ['title_format' => 'Copy of <template_title>'], 'change_profile' => ['profile_id' => 2]];
        foreach ($options as $action => $option) {
            $this->refused('conflict', $action, ['revisions' => [5 => str_repeat('0', 64)] + $revisions] + $option);
            $this->refused('not_found', $action, ['revisions' => $revisions + [999 => str_repeat('0', 64)]] + $option);
            foreach ([[], [4 => 'none'], 'all'] as $selection) {
                $this->refused('invalid', $action, ['revisions' => $selection] + $option);
            }
        }
        // Used by data sources, or only by a graph template.
        foreach ([3, 7] as $used) {
            self::assertStringContainsString('in use', $this->refused('invalid', 'delete', ['revisions' => $this->revisions([4, $used])])['message']);
        }
        foreach ([null, ' ', "two\nlines", str_repeat('x', 256), str_repeat('x', 140) . '<template_title> again'] as $format) {
            self::assertSame('title_format', $this->refused('invalid', 'duplicate', ['revisions' => $revisions, 'title_format' => $format])['field']);
        }
        foreach ([null, 0, 9, 99, '2'] as $profile) {
            self::assertSame('data_source_profile_id', $this->refused('invalid', 'change_profile', ['revisions' => $revisions, 'profile_id' => $profile])['field']);
        }
        self::assertSame($before, $this->state());
    }

    public function testTheWorkerServesOnlyItsOwnActorsAndCommands(): void
    {
        $before = $this->state();
        foreach ([['explode', 0], ['select', 3], ['delete', 3], ['rrd_add', 0], ['rrd_remove', 0]] as [$action, $id]) {
            self::assertSame('Invalid command.', $this->refused('invalid', $action, [], $id)['message']);
        }
        [$exit, $answer] = $this->runWorker(self::WORKER, self::MARKER, 9, 'find', [], 3, '2');
        self::assertSame([1, 'failed'], [$exit, $answer['status']]);
        foreach ([8, 11] as $realm) {
            $this->db->exec("DELETE FROM user_auth_realm WHERE realm_id = $realm");
            foreach (['find' => 3, 'save' => 3, 'rrd_add' => 4, 'rrd_remove' => 4, 'select' => 0, 'delete' => 0, 'duplicate' => 0, 'change_profile' => 0] as $action => $id) {
                self::assertSame([], $this->refused('denied', $action, [], $id));
            }
            $this->db->exec("INSERT INTO user_auth_realm (user_id, realm_id) VALUES (9, $realm)");
        }
        self::assertSame([], self::withUnremovableBuffer(fn(): array => $this->refused('failed', 'find', [], 3)));
        self::assertSame($before, $this->state());
    }

    /**
     * What the form of a template posts after these changes to it.
     *
     * @param array<string, bool|string> $change
     * @return array{settings: array<string, mixed>, revision: string}
     */
    private function edit(int $id, array $change): array
    {
        $state = DataTemplateEditorState::fromArray($this->ok('find', [], $id));

        return ['settings' => $state->edit(array_replace($state->formData(), $change))->toArray(), 'revision' => $state->revision];
    }

    /**
     * @param array<string, bool|string> $change
     * @return array<string, mixed>
     */
    private function save(int $id, array $change): array
    {
        return $this->ok('save', $this->edit($id, $change), $id);
    }

    /**
     * @param list<int> $ids
     * @return array<int, string> the revisions the confirmation page is given
     */
    private function revisions(array $ids): array
    {
        return array_column($this->ok('select', ['ids' => $ids])['templates'], 'revision', 'id');
    }

    /**
     * @param array<string, mixed> $state
     * @return list<array{string, string, string, bool, bool}> data name, name, value, override, disabled
     */
    private function fields(array $state): array
    {
        return array_map(static fn(array $field): array => [$field['data_name'], $field['name'], $field['value'], $field['override'], $field['disabled']], $state['custom_fields']);
    }
}
