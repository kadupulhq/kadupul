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
abstract class DataTemplateEditorWorkerNativeFixture extends TestCase
{
    use DataEditorRequests;

    protected const string WORKER = 'bin/legacy-data-template-editor.php';

    protected const string MARKER = 'KADUPUL_DATA_TEMPLATE_RESULT';

    protected const array TABLES = [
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

    /**
     * What the form of a template posts after these changes to it.
     *
     * @param array<string, bool|string> $change
     * @return array{settings: array<string, mixed>, revision: string}
     */
    protected function edit(int $id, array $change): array
    {
        $state = DataTemplateEditorState::fromArray($this->ok('find', [], $id));

        return ['settings' => $state->edit(array_replace($state->formData(), $change))->toArray(), 'revision' => $state->revision];
    }

    /**
     * @param array<string, bool|string> $change
     * @return array<string, mixed>
     */
    protected function save(int $id, array $change): array
    {
        return $this->ok('save', $this->edit($id, $change), $id);
    }

    /**
     * @param list<int> $ids
     * @return array<int, string> the revisions the confirmation page is given
     */
    protected function revisions(array $ids): array
    {
        return array_column($this->ok('select', ['ids' => $ids])['templates'], 'revision', 'id');
    }

    /**
     * @param array<string, mixed> $state
     * @return list<array{string, string, string, bool, bool}> data name, name, value, override, disabled
     */
    protected function fields(array $state): array
    {
        return array_map(static fn(array $field): array => [$field['data_name'], $field['name'], $field['value'], $field['override'], $field['disabled']], $state['custom_fields']);
    }
}

pest()->extend(DataTemplateEditorWorkerNativeFixture::class);

test('the form shows the stored template', function (): void {
    $state = $this->ok('find', [], 3);
    expect(array_values(array_intersect_key($state, array_flip(['template', 'data_template_data_id', 'data_template_rrd_id', 'view_rrd', 'in_use', 'data_sources', 'is_snmp_get', 'nonsystem_data_input_id', 'data_input_name', 'has_output_field_selector']))))->toBe([['id' => 3, 'name' => 'Partition'], 3, 603, 603, true, 2, false, 3, 'Unix - Get Free Disk Space', true]);
    expect($state['values'])->toBe([
        'data_input_id' => 3, 't_name' => false, 'name' => 'Free', 't_active' => false, 'active' => true, 't_data_source_profile_id' => false, 'data_source_profile_id' => 1,
        't_rrd_maximum' => false, 'rrd_maximum' => '500', 't_rrd_minimum' => false, 'rrd_minimum' => '0', 't_data_source_type_id' => false, 'data_source_type_id' => 1,
        't_data_source_name' => false, 'data_source_name' => 'kilobytes', 't_data_input_field_id' => false, 'data_input_field_id' => 16,
    ]);
    expect($this->fields($state))->toBe([['partition', 'Disk Partition', '/', false, false]]);
    expect($state['choices']['output_fields'])->toBe([0 => 'Not Selected', 16 => 'kilobytes - Kilobytes Free']);
    expect($state['choices']['profiles'])->toBe([3 => '1 Minute Collection', 2 => '30 Second Collection', 1 => '5 Minute Collection']);
    expect($state['missing_output_warnings'])->toBe([]);

    // The first item by name, or the one that is asked for.
    expect([$this->ok('find', [], 4)['rrd_tabs'], $this->ok('find', [], 4)['data_template_rrd_id']])->toBe([[['id' => 605, 'name' => 'five'], ['id' => 604, 'name' => 'one']], 605]);
    expect((static fn(array $state): array => [$state['values']['data_source_name'], $state['values']['active'], $state['in_use'], $state['data_sources']])($this->ok('find', ['view_rrd' => 604], 4)))->toBe(['one', false, false, 0]);

    // An item without its output field collects nothing, so the form says which.
    $this->db->exec('UPDATE data_template_rrd SET data_input_field_id = 0 WHERE id = 604');
    expect($this->ok('find', [], 4)['missing_output_warnings'])->toBe(['one']);
});

test('the form tells where a field of the input method comes from', function (): void {
    $state = $this->ok('find', [], 5);
    expect([$state['is_snmp_get'], $state['nonsystem_data_input_id'], $state['has_output_field_selector'], $state['choices']['output_fields']])->toBe([true, 0, false, [0 => 'Not Selected']]);
    $fields = array_column($state['custom_fields'], null, 'data_name');
    expect([$fields['snmp_community']['value'], $fields['snmp_community']['override'], $fields['snmp_community']['derived_hint']])->toBe(['public', true, false]);
    expect($fields['management_ip']['derived_hint'])->toBeTrue();
    expect($fields['management_ip']['help'])->toContain('hostname');
    // A credential is never sent to the browser; the form says only that one is stored.
    expect([$fields['snmp_password']['value'], $fields['snmp_password']['secret'], $fields['snmp_password']['has_stored_secret']])->toBe(['', true, true]);
    self::assertStringNotContainsString('kept secret', json_encode($state, JSON_THROW_ON_ERROR));

    // The data query fills its own fields and the device its id.
    $this->db->exec("INSERT INTO data_input_fields (id, hash, data_input_id, name, data_name, input_output, type_code) VALUES (90, REPEAT('0', 32), 2, 'Device', 'device', 'in', 'host_id')");
    $fields = array_column($this->ok('find', [], 6)['custom_fields'], null, 'data_name');
    expect([$fields['index_type']['value'], $fields['index_type']['disabled'], $fields['index_type']['override']])->toBe(['kept type', true, true]);
    expect([$fields['device']['disabled'], $fields['device']['override']])->toBe([true, false]);
    expect($fields['snmp_community']['disabled'])->toBeFalse();
});

test('the form of a new template', function (): void {
    $state = $this->ok('find', []);
    expect(array_values(array_intersect_key($state, array_flip(['template', 'data_template_data_id', 'data_template_rrd_id', 'view_rrd', 'in_use', 'data_sources', 'revision', 'rrd_tabs', 'custom_fields', 'missing_output_warnings']))))->toBe([null, 0, 0, 0, false, 0, '', [], [], []]);
    // No input method is chosen yet, and profile 1 is the one marked as the default.
    expect(array_map(static fn(string $field): mixed => $state['values'][$field], ['data_input_id', 'data_source_profile_id', 'active', 'data_source_name', 'rrd_minimum', 'rrd_maximum', 'data_source_type_id']))->toBe([0, 1, true, 'ds', '0', 'U', 1]);
    expect(array_slice($state['choices']['data_inputs'], 0, 2, true))->toBe([0 => 'None', 11 => 'Get Script Data (Indexed)']);
    expect($state['choices']['source_types'][1])->toBe('GAUGE');
});

test('an absent template or item is not opened', function (): void {
    $this->db->exec('DELETE FROM data_template_rrd WHERE id = 607');
    foreach ([[999, 0, 'Data Template not found.'], [4, 603, 'Data Template item not found.'], [6, 607, 'Data Template item not found.'], [0, 603, 'Data Template item not found.']] as [$id, $item, $message]) {
        expect($this->refused('not_found', 'find', ['view_rrd' => $item], $id)['message'])->toBe($message);
    }
    expect([$this->ok('find', [], 6)['rrd_tabs'], $this->ok('find', [], 6)['data_template_rrd_id']])->toBe([[], 0]);
    foreach ([-1, '603', 4294967296] as $item) {
        $this->refused('invalid', 'find', ['view_rrd' => $item], 4);
    }
});

test('a new template is stored with its first item', function (): void {
    $saved = $this->save(0, ['template_name' => ' New ', 't_name' => true, 'name' => '|host_description| - New', 'data_input_id' => '4', 'data_source_profile_id' => '3', 'active' => false, 'rrd_maximum' => '100', 'data_source_name' => 'load']);
    $id = $saved['id'];

    expect($this->row("SELECT name FROM data_template WHERE id = $id AND hash REGEXP '^[0-9a-f]{32}$'")['name'])->toBe('New');
    expect(array_values($this->row("SELECT local_data_id, local_data_template_data_id, data_input_id, t_name, name, t_active, active, rrd_step, data_source_profile_id FROM data_template_data WHERE data_template_id = $id")))->toBe(['0', '0', '4', 'on', '|host_description| - New', '', '', '60', '3']);
    // The output field is asked for once the template has its input method.
    expect(array_values($this->row("SELECT id, local_data_id, data_source_name, rrd_minimum, rrd_maximum, rrd_heartbeat, data_source_type_id, data_input_field_id FROM data_template_rrd WHERE data_template_id = $id AND hash REGEXP '^[0-9a-f]{32}$'")))->toBe([(string) $saved['rrd_id'], '0', 'load', '0', '100', '600', '1', '0']);
});

test('a save reaches the data sources of the template', function (): void {
    expect($this->save(3, ['template_name' => 'Partitions', 'name' => 'Space', 'data_source_profile_id' => '3', 'rrd_maximum' => '900', 'custom_partition' => ' /srv ']))->toBe(['id' => 3, 'rrd_id' => 603]);

    expect(array_values($this->row('SELECT name, hash FROM data_template WHERE id = 3')))->toBe(['Partitions', '33333333333333333333333333333333']);
    foreach ([0, 41, 44] as $source) {
        expect(array_values($this->row("SELECT name, data_source_profile_id FROM data_template_data WHERE data_template_id = 3 AND local_data_id = $source")))->toBe(['Space', '3'], 'data source ' . $source);
        expect(array_values($this->row("SELECT rrd_maximum, data_source_name, data_input_field_id FROM data_template_rrd WHERE data_template_id = 3 AND local_data_id = $source")))->toBe(['900', 'kilobytes', '16'], 'data source ' . $source);
    }
    expect($this->column('SELECT value FROM data_input_data WHERE data_input_field_id = 15 AND data_template_data_id IN (3, 41, 44)'))->toBe(['/srv', '/srv', '/srv']);
    expect($this->column('SELECT name_cache FROM data_template_data WHERE local_data_id > 0'))->toBe(['Space', 'Space']);
    // The step belongs to the profile of the template; the RRDfiles of its data sources keep theirs.
    expect($this->row('SELECT rrd_step FROM data_template_data WHERE id = 3')['rrd_step'])->toBe('60');
    // The poller runs the script for both, with a device or without one.
    foreach ([41, 44] as $source) {
        self::assertStringEndsWith("diskfree.sh '/srv'", (string) $this->row("SELECT MAX(arg1) AS arg1 FROM poller_item WHERE local_data_id = $source")['arg1'], 'data source ' . $source);
    }
    expect(array_map(array_values(...), $this->db->query('SELECT data_template_id, data_name, data_source_names FROM poller_data_template_field_mappings')->fetchAll(\PDO::FETCH_ASSOC)))->toBe([['3', 'kilobytes', 'kilobytes']]);
});

test('an open field keeps the value of each data source', function (): void {
    $this->save(3, ['t_name' => true, 'name' => '', 't_active' => true, 'active' => false, 't_data_source_profile_id' => true, 'data_source_profile_id' => '2', 't_rrd_maximum' => true, 'rrd_maximum' => '', 't_rrd_minimum' => true, 'rrd_minimum' => '', 't_data_input_field_id' => true, 't_custom_partition' => true, 'custom_partition' => '']);

    expect(array_values($this->row('SELECT t_name, name, t_active, active, t_data_source_profile_id, data_source_profile_id FROM data_template_data WHERE id = 3')))->toBe(['on', '', 'on', '', 'on', '2']);
    expect(array_values($this->row('SELECT name, active, data_source_profile_id FROM data_template_data WHERE id = 41')))->toBe(['Own', 'on', '1']);
    expect(array_values($this->row('SELECT t_rrd_maximum, rrd_maximum, t_rrd_minimum, rrd_minimum, t_data_input_field_id FROM data_template_rrd WHERE id = 603')))->toBe(['on', '', 'on', '', 'on']);
    expect($this->row('SELECT rrd_maximum FROM data_template_rrd WHERE id = 651')['rrd_maximum'])->toBe('700');
    // The template needs no output field of its own while every data source chooses one.
    $chosen = $this->column('SELECT data_input_field_id FROM data_template_rrd WHERE id IN (651, 654) ORDER BY id');
    $this->save(3, ['data_input_field_id' => '0']);
    expect(array_values($this->row('SELECT t_data_input_field_id, data_input_field_id FROM data_template_rrd WHERE id = 603')))->toBe(['on', '0']);
    expect($chosen)->toBe(['16', '16']);
    expect($this->column('SELECT data_input_field_id FROM data_template_rrd WHERE id IN (651, 654) ORDER BY id'))->toBe($chosen);
    expect(array_map(array_values(...), $this->db->query('SELECT data_template_data_id, t_value, value FROM data_input_data WHERE data_input_field_id = 15 AND data_template_data_id IN (3, 41, 44) ORDER BY data_template_data_id')->fetchAll(\PDO::FETCH_ASSOC)))->toBe([['3', 'on', ''], ['41', '', '/'], ['44', '', '/']]);
});

test('a template may have no input method and no output field', function (): void {
    $id = $this->save(0, ['template_name' => 'Empty', 'name' => 'Empty'])['id'];
    expect(array_values($this->row("SELECT data_input_id, data_source_profile_id FROM data_template_data WHERE data_template_id = $id")))->toBe(['0', '1']);

    // A save of something else chooses neither for the user.
    $this->save($id, ['template_name' => 'Still empty']);
    expect($this->row("SELECT data_input_id FROM data_template_data WHERE data_template_id = $id")['data_input_id'])->toBe('0');
    $this->db->exec('UPDATE data_template_rrd SET data_input_field_id = 0 WHERE id = 605');
    $this->save(4, ['template_name' => 'Renamed']);
    expect($this->row('SELECT data_input_field_id FROM data_template_rrd WHERE id = 605')['data_input_field_id'])->toBe('0');
});

test('another input method brings its own fields', function (): void {
    // The form of template 4 cannot show the partition yet, so a missing one is no error of the user.
    $this->save(4, ['data_input_id' => '3']);
    expect(array_values($this->row('SELECT data_input_id, (SELECT data_input_field_id FROM data_template_rrd WHERE id = 605) FROM data_template_data WHERE id = 4')))->toBe(['3', '0']);
    expect($this->column('SELECT value FROM data_input_data WHERE data_template_data_id = 4'))->toBe([]);

    expect($this->fields($this->ok('find', [], 4)))->toBe([['partition', 'Disk Partition', '', false, false]]);
    expect($this->refused('invalid', 'save', $this->edit(4, []), 4)['field'])->toBe('custom_partition');
    $this->save(4, ['custom_partition' => '/srv']);
    expect($this->column('SELECT value FROM data_input_data WHERE data_template_data_id = 4'))->toBe(['/srv']);
});

test('a credential is kept replaced or cleared', function (): void {
    $stored = fn(): ?string => $this->row('SELECT value FROM data_input_data WHERE data_input_field_id = 4 AND data_template_data_id = 5')['value'];
    foreach ([[[], 'kept secret'], [['custom_snmp_password' => ' new secret '], 'new secret'], [['clear_custom_snmp_password' => true, 'custom_snmp_password' => 'ignored'], '']] as [$change, $expected]) {
        $this->save(5, $change);
        expect($stored())->toBe($expected);
    }
    expect(array_values($this->row('SELECT t_value, value FROM data_input_data WHERE data_input_field_id = 2 AND data_template_data_id = 5')))->toBe(['on', 'public']);
});

test('the fields of a data query are not the users', function (): void {
    $this->db->exec("INSERT INTO data_input_fields (id, hash, data_input_id, name, data_name, input_output, type_code) VALUES (90, REPEAT('0', 32), 2, 'Device', 'device', 'in', 'host_id')");
    $payload = $this->edit(6, []);
    foreach (['index_type', 'device'] as $field) {
        $payload['settings']['custom_data'][$field] = ['override' => $field === 'device', 'value' => 'forged', 'clear' => false];
    }
    $this->ok('save', $payload, 6);
    expect(array_map(array_values(...), $this->db->query('SELECT data_input_field_id, t_value, value FROM data_input_data WHERE data_template_data_id = 6 AND data_input_field_id IN (12, 90) ORDER BY 1')->fetchAll(\PDO::FETCH_ASSOC)))->toBe([['12', 'on', 'kept type'], ['90', '', '']]);

    // Another plugin's method may use the same names without their hashes; a used template keeps them.
    $this->db->exec("INSERT INTO data_input_fields (id, hash, data_input_id, name, data_name, input_output, type_code) VALUES (91, REPEAT('0', 32), 3, 'Index', 'index_value', 'in', '');
        INSERT INTO data_input_data (data_input_field_id, data_template_data_id, t_value, value) VALUES (91, 3, '', 'kept value')");
    $payload = $this->edit(3, []);
    $payload['settings']['custom_data']['index_value'] = ['override' => true, 'value' => 'forged', 'clear' => false];
    $this->ok('save', $payload, 3);
    expect(array_values($this->row('SELECT t_value, value FROM data_input_data WHERE data_input_field_id = 91 AND data_template_data_id = 3')))->toBe(['', 'kept value']);
});

test('a refused save stores nothing', function (): void {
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
        expect($this->refused('invalid', 'save', $payload, $id, $case)['field'])->toBe($field, $case);
    }
    $payload = $this->edit(3, []);
    $this->refused('not_found', 'save', $payload, 999);
    $this->refused('invalid', 'save', $payload);
    $this->refused('invalid', 'save', ['settings' => 'all of them'], 3);
    expect($this->state())->toBe($before);

    // A template whose items are gone names none, and a claimed one is refused.
    $this->db->exec('DELETE FROM data_template_rrd WHERE id = 607');
    $payload = $this->edit(6, []);
    $payload['settings']['data_template_rrd_id'] = 607;
    expect($this->refused('invalid', 'save', $payload, 6)['field'])->toBe('data_template_rrd_id');

    // Someone else saves first.
    $payload = $this->edit(3, ['template_name' => 'Changed']);
    $this->db->exec("UPDATE data_template_rrd SET rrd_maximum = '600' WHERE id = 603");
    $before = $this->state();
    $this->refused('conflict', 'save', $payload, 3);
    $this->refused('conflict', 'save', ['revision' => null] + $payload, 3);
    expect($this->state())->toBe($before);
});

test('a save that is not stored as given stores nothing', function (): void {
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
    expect($this->state())->toBe($before);

    // A table that lost its AUTO_INCREMENT in a restore gives every new row the id 0.
    $revision = $this->ok('find', [], 4)['revision'];
    $this->db->exec('ALTER TABLE data_template_rrd MODIFY id int(10) unsigned NOT NULL DEFAULT 0');
    $this->refused('failed', 'rrd_add', ['revision' => $revision], 4);
    expect($this->state())->toBe($before);
});

test('a template without settings is completed by a save', function (): void {
    $this->db->exec('DELETE FROM data_template_data WHERE id = 4');
    $state = $this->ok('find', [], 4);
    expect([$state['data_template_data_id'], $state['custom_fields']])->toBe([0, []]);
    $this->save(4, ['name' => 'Repaired']);
    expect(array_values($this->row('SELECT name, local_data_id, data_template_id FROM data_template_data WHERE data_template_id = 4 AND local_data_id = 0')))->toBe(['Repaired', '0', '4']);
});

test('an item is added under a free name', function (): void {
    $add = fn(int $id): array => $this->ok('rrd_add', ['revision' => $this->ok('find', [], $id)['revision']], $id);
    $first = $add(4)['rrd_id'];
    $second = $add(4)['rrd_id'];
    expect(array_map(array_values(...), $this->db->query("SELECT data_source_name, rrd_minimum, rrd_maximum, rrd_heartbeat, data_source_type_id FROM data_template_rrd WHERE id IN ($first, $second) AND hash REGEXP '^[0-9a-f]{32}$' ORDER BY id")->fetchAll(\PDO::FETCH_ASSOC)))->toBe([['ds', '0', 'U', '600', '1'], ['ds_1', '0', 'U', '600', '1']]);

    // The heartbeat is that of the profile.
    $this->db->exec('UPDATE data_template_data SET data_source_profile_id = 2 WHERE id = 7');
    expect($this->row('SELECT rrd_heartbeat FROM data_template_rrd WHERE id = ' . $add(7)['rrd_id'])['rrd_heartbeat'])->toBe('1200');

    $before = $this->state();
    expect($this->refused('invalid', 'rrd_add', ['revision' => $this->ok('find', [], 3)['revision']], 3)['message'])->toBe('Data Templates in use cannot add Data Source Items.');
    expect($this->refused('invalid', 'rrd_add', ['revision' => $this->ok('find', [], 5)['revision']], 5)['message'])->toBe('SNMP Get Data Templates support only one Data Source Item.');
    $this->refused('conflict', 'rrd_add', ['revision' => str_repeat('0', 64)], 4);
    $this->refused('not_found', 'rrd_add', ['revision' => str_repeat('0', 64)], 999);
    $this->refused('invalid', 'rrd_add', ['revision' => 'none'], 4);
    expect($this->state())->toBe($before);
});

test('an item is removed from the graph templates that drew it', function (): void {
    $this->db->exec('UPDATE graph_templates_item SET task_item_id = 604 WHERE id = 802; INSERT INTO snmp_query_graph_rrd (snmp_query_graph_id, data_template_id, data_template_rrd_id, snmp_field_name) VALUES (1, 4, 604, \'x\'), (1, 4, 605, \'y\')');
    $before = $this->state();
    $remove = fn(int $id, mixed $item): array => ['item' => $item, 'revision' => $this->ok('find', [], $id)['revision']];
    expect($this->refused('not_found', 'rrd_remove', $remove(4, 603), 4)['message'])->toBe('Data Template item not found.');
    expect($this->refused('invalid', 'rrd_remove', $remove(3, 603), 3)['message'])->toBe('Data Templates in use cannot remove Data Source Items.');
    expect($this->refused('invalid', 'rrd_remove', $remove(5, 606), 5)['message'])->toBe('A Data Template must retain at least one Data Source Item.');
    $this->refused('invalid', 'rrd_remove', $remove(4, '604'), 4);
    $this->refused('conflict', 'rrd_remove', ['item' => 604, 'revision' => str_repeat('0', 64)], 4);
    expect($this->state())->toBe($before);

    expect($this->ok('rrd_remove', $remove(4, 604), 4))->toBe(['item' => 604]);
    expect($this->column('SELECT id FROM data_template_rrd WHERE data_template_id = 4'))->toBe(['605']);
    expect($this->column('SELECT data_template_rrd_id FROM snmp_query_graph_rrd'))->toBe(['605']);
    expect($this->column('SELECT task_item_id FROM graph_templates_item WHERE id IN (801, 802) ORDER BY id'))->toBe(['603', '0']);

    // A data source that lost its template still has items made from this one.
    $this->db->exec("INSERT INTO data_template_rrd (id, hash, data_template_id, data_source_name) VALUES (609, REPEAT('1', 32), 4, 'spare'); UPDATE data_template_rrd SET local_data_template_rrd_id = 609, data_template_id = 0 WHERE id = 651");
    expect($this->refused('invalid', 'rrd_remove', $remove(4, 609), 4)['message'])->toBe('Data Templates in use cannot remove Data Source Items.');
});

test('the confirmation names the selection', function (): void {
    $selection = $this->ok('select', ['ids' => [7, 3, 3, 4]]);
    // Data sources and graph template items both use a template.
    expect(array_map(static fn(array $found): array => [$found['id'], $found['name'], $found['usage']], $selection['templates']))->toBe([[3, 'Partition', 3], [4, 'Load', 0], [7, 'Drawn', 1]]);
    expect($selection['profiles'])->toBe([3 => '1 Minute Collection', 2 => '30 Second Collection', 1 => '5 Minute Collection']);

    $this->refused('not_found', 'select', ['ids' => [4, 999]]);
    foreach ([[], range(1, 101), ['x'], 'all'] as $ids) {
        $this->refused('invalid', 'select', ['ids' => $ids]);
    }
});

test('a deleted template leaves nothing behind', function (): void {
    $this->db->exec("INSERT INTO snmp_query_graph_rrd (snmp_query_graph_id, data_template_id, data_template_rrd_id, snmp_field_name) VALUES (1, 5, 606, 'x'), (1, 3, 603, 'y'); DELETE FROM snmp_query_graph_rrd_sv;
        INSERT INTO snmp_query_graph_rrd_sv (id, hash, snmp_query_graph_id, data_template_id, sequence, field_name, text) VALUES (1, '', 1, 5, 1, 'name', 'x'), (2, '', 1, 3, 1, 'name', 'y');
        INSERT INTO poller_data_template_field_mappings (data_template_id, data_name, data_source_names) VALUES (5, 'x', 'x'), (3, 'y', 'y')");
    expect($this->ok('delete', ['revisions' => $this->revisions([4, 5])]))->toBe([]);

    expect($this->column('SELECT id FROM data_template ORDER BY id'))->toBe(['3', '6', '7']);
    foreach (['data_template_data', 'data_template_rrd', 'snmp_query_graph_rrd', 'snmp_query_graph_rrd_sv', 'poller_data_template_field_mappings'] as $table) {
        expect($this->column("SELECT data_template_id FROM $table WHERE data_template_id IN (4, 5)"))->toBe([], $table);
        self::assertContains('3', $this->column("SELECT data_template_id FROM $table"), $table);
    }
    expect($this->column('SELECT DISTINCT data_template_data_id FROM data_input_data ORDER BY 1'))->toBe(['3', '6', '7', '41', '44']);
});

test('a template is duplicated with its items and values', function (): void {
    $created = $this->ok('duplicate', ['revisions' => $this->revisions([3, 4]), 'title_format' => ' Copy of <template_title> '])['ids'];
    expect($this->column('SELECT name FROM data_template WHERE id IN (' . implode(',', $created) . ') ORDER BY id'))->toBe(['Copy of Partition', 'Copy of Load']);
    expect(array_values($this->row('SELECT local_data_id, data_input_id, name, rrd_step, data_source_profile_id FROM data_template_data WHERE data_template_id = ' . $created[0])))->toBe(['0', '3', 'Free', '300', '1']);
    expect($this->column('SELECT data_source_name FROM data_template_rrd WHERE data_template_id = ' . $created[1] . ' ORDER BY id'))->toBe(['one', 'five']);
    expect($this->column('SELECT did.value FROM data_input_data did INNER JOIN data_template_data dtd ON dtd.id = did.data_template_data_id WHERE dtd.data_template_id = ' . $created[0]))->toBe(['/']);
    // The data sources stay with the original.
    expect($this->column('SELECT data_template_id FROM data_local'))->toBe(['3', '3']);
});

test('a new profile changes the templates and not their data sources', function (): void {
    expect($this->ok('change_profile', ['revisions' => $this->revisions([3, 4]), 'profile_id' => 2]))->toBe([]);
    expect(array_map(array_values(...), $this->db->query('SELECT data_source_profile_id, rrd_step FROM data_template_data ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC)))->toBe([['2', '30'], ['2', '30'], ['1', '300'], ['1', '300'], ['1', '300'], ['1', '300'], ['1', '300']]);
    expect($this->column('SELECT id FROM data_template_rrd WHERE rrd_heartbeat = 1200 ORDER BY id'))->toBe(['603', '604', '605']);
});

test('a refused bulk action changes nothing', function (): void {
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
        expect($this->refused('invalid', 'delete', ['revisions' => $this->revisions([4, $used])])['message'])->toContain('in use');
    }
    foreach ([null, ' ', "two\nlines", str_repeat('x', 256), str_repeat('x', 140) . '<template_title> again'] as $format) {
        expect($this->refused('invalid', 'duplicate', ['revisions' => $revisions, 'title_format' => $format])['field'])->toBe('title_format');
    }
    foreach ([null, 0, 9, 99, '2'] as $profile) {
        expect($this->refused('invalid', 'change_profile', ['revisions' => $revisions, 'profile_id' => $profile])['field'])->toBe('data_source_profile_id');
    }
    expect($this->state())->toBe($before);
});

test('the worker serves only its own actors and commands', function (): void {
    $before = $this->state();
    foreach ([['explode', 0], ['select', 3], ['delete', 3], ['rrd_add', 0], ['rrd_remove', 0]] as [$action, $id]) {
        expect($this->refused('invalid', $action, [], $id)['message'])->toBe('Invalid command.');
    }
    [$exit, $answer] = $this->runWorker(self::WORKER, self::MARKER, 9, 'find', [], 3, '2');
    expect([$exit, $answer['status']])->toBe([1, 'failed']);
    foreach ([8, 11] as $realm) {
        $this->db->exec("DELETE FROM user_auth_realm WHERE realm_id = $realm");
        foreach (['find' => 3, 'save' => 3, 'rrd_add' => 4, 'rrd_remove' => 4, 'select' => 0, 'delete' => 0, 'duplicate' => 0, 'change_profile' => 0] as $action => $id) {
            expect($this->refused('denied', $action, [], $id))->toBe([]);
        }
        $this->db->exec("INSERT INTO user_auth_realm (user_id, realm_id) VALUES (9, $realm)");
    }
    expect(self::withUnremovableBuffer(fn(): array => $this->refused('failed', 'find', [], 3)))->toBe([]);
    expect($this->state())->toBe($before);
});
