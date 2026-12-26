<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DataSourceEditorState;

use Kadupul\Graphing\Domain\DataSourceEdit;
use Kadupul\Graphing\Domain\DataSourceEditorState;
use Kadupul\Graphing\Domain\DataSourceRejected;

// The worker's snapshot of a Data Source as the page reads it, and the way a submitted form becomes an edit.

/** @return array<string, mixed> */
function snapshot(): array
{
    $item = static fn(int $id, string $name): array => ['id' => $id, 'name' => $name,
        'editable' => ['data_source_name' => true, 'rrd_minimum' => true, 'rrd_maximum' => true, 'rrd_heartbeat' => true, 'data_source_type_id' => true, 'data_input_field_id' => false],
        'values' => ['data_source_name' => $name, 'rrd_minimum' => '0', 'rrd_maximum' => 'U', 'rrd_heartbeat' => '600', 'data_source_type_id' => '2']];
    $field = static fn(int $id, array $more): array => $more + ['id' => $id, 'name' => 'Field ' . $id, 'editable' => true, 'value' => 'stored'];

    return ['id' => 7, 'title' => 'Core - Traffic', 'data_template_id' => 0, 'host_id' => 3, 'host_label' => 'Core', 'view_rrd' => 71, 'revision' => 'r',
        'editable_source_fields' => ['name' => true, 'active' => true, 'rrd_step' => true, 'data_input_id' => true, 'data_source_profile_id' => false],
        'source_values' => ['name' => 'Traffic', 'active' => 'on', 'rrd_step' => '300', 'data_input_id' => '5'], 'rrd_items' => [$item(70, 'traffic_in'), $item(71, 'traffic_out')],
        'custom_fields' => [$field(1, []), $field(2, ['secret' => true, 'has_stored_value' => true]), $field(3, ['editable' => false]), $field(4, ['secret' => true])]];
}

test('a snapshot is shown with its secrets left out', function (): void {
    $state = DataSourceEditorState::fromArray(snapshot());
    expect(array_column($state->customFields, 'value'))->toBe(['stored', '', 'stored', ''])
        ->and($state->formData())->toBe([
            'data_template_id' => 0, 'host_id' => 3, 'revision' => 'r', 'ds_name' => 'Traffic', 'ds_active' => true, 'ds_rrd_step' => '300', 'ds_data_input_id' => 5,
            'rrd_71_data_source_name' => 'traffic_out', 'rrd_71_rrd_minimum' => '0', 'rrd_71_rrd_maximum' => 'U', 'rrd_71_rrd_heartbeat' => '600', 'rrd_71_data_source_type_id' => 2,
            'custom_1' => 'stored', 'custom_2' => '', 'custom_4' => '',
        ]);
});

test('rows and cells that are none are left out', function (): void {
    $state = DataSourceEditorState::fromArray([
        'devices' => [3 => 'Core', '-1' => 'Any', 'x' => 'dropped', 4 => ['dropped']], 'templates' => 'x', 'editable_source_fields' => ['name' => 1, 0 => true], 'source_values' => ['name' => 5, 'active' => ['x'], 0 => 'y'],
        'rrd_items' => ['x', ['editable' => [0 => true], 'values' => ['rrd_minimum' => null]]], 'custom_fields' => ['x', ['id' => 'x'], ['id' => '4']],
        'related_graphs' => ['x', ['title' => 'no id'], ['id' => '9', 'title' => 'Traffic'], ['id' => 10]], 'debug_output' => 5, 'info_output' => 'info', 'revision' => null,
    ]);
    expect([$state->devices, $state->templates])->toBe([[3 => 'Core', -1 => 'Any'], []])
        ->and([$state->editableSourceFields, $state->sourceValues])->toBe([['name' => true], ['name' => '5']])
        ->and($state->rrdItems)->toBe([['id' => 0, 'name' => 'ds', 'editable' => [], 'values' => []]])
        ->and($state->customFields)->toBe([['id' => 4, 'name' => '', 'editable' => false, 'host_derived' => false, 'host_label' => '', 'secret' => false, 'has_stored_value' => false, 'allow_nulls' => true, 'value' => '']])
        ->and($state->relatedGraphs)->toBe([['id' => 9, 'title' => 'Traffic'], ['id' => 10, 'title' => '']])
        ->and([$state->id, $state->title, $state->active, $state->debugOutput, $state->infoOutput, $state->revision])->toBe([0, '', true, null, 'info', '']);
});

test('a templated data source shows every item and one of its own shows one', function (): void {
    $shown = static fn(array $change): array => array_column(DataSourceEditorState::fromArray($change + snapshot())->visibleRrdItems(), 'id');
    expect($shown(['data_template_id' => 4]))->toBe([70, 71])
        ->and($shown([]))->toBe([71]);
    // An item that was removed since falls back to the first one.
    expect($shown(['view_rrd' => 99]))->toBe([70])
        ->and($shown(['rrd_items' => []]))->toBe([]);
});

test('a submitted form becomes the edit the worker saves', function (): void {
    $state = DataSourceEditorState::fromArray(snapshot());
    $edit = $state->edit(['data_template_id' => 9, 'host_id' => 8, 'ds_name' => 'Uplink', 'ds_active' => false, 'ds_rrd_step' => '8388607', 'ds_data_input_id' => 6, 'ds_data_source_profile_id' => 'forged',
        'rrd_71_rrd_heartbeat' => '8388607', 'rrd_71_data_source_type_id' => 1, 'rrd_71_data_input_field_id' => 'forged', 'custom_1' => null, 'custom_3' => 'forged', 'custom_4' => ''] + $state->formData());
    expect([$edit->dataTemplateId, $edit->hostId, $edit->viewRrd, $edit->untemplated])->toBe([9, 8, 71, false])
        ->and($edit->sourceFields)->toBe(['name' => 'Uplink', 'active' => '', 'rrd_step' => '8388607', 'data_input_id' => '6'])
        ->and($edit->rrdFields)->toBe([71 => ['data_source_name' => 'traffic_out', 'rrd_minimum' => '0', 'rrd_maximum' => 'U', 'rrd_heartbeat' => '8388607', 'data_source_type_id' => '1']]);
    // An empty box keeps a stored secret; where none is stored it is the submitted value.
    expect($edit->customValues)->toBe([1 => ['submitted' => true, 'value' => ''], 2 => ['submitted' => false, 'value' => ''], 4 => ['submitted' => true, 'value' => '']]);

    $kept = $state->edit(['data_template_id' => 'x', 'host_id' => null] + $state->formData());
    expect([$kept->dataTemplateId, $kept->hostId, $kept->sourceFields['active']])->toBe([0, 3, 'on'])
        ->and($state->edit(['custom_2' => 'new'] + $state->formData())->customValues[2])->toBe(['submitted' => true, 'value' => 'new'])
        ->and(DataSourceEditorState::fromArray(['rrd_items' => [['id' => 70]]] + snapshot())->edit($state->formData())->rrdFields)->toBe([]);
});

dataset('refused forms', function (): iterable {
    yield 'a name of another type' => [['ds_name' => ['x']], 'Enter single-line text.'];
    yield 'a name with a line break' => [['ds_name' => "a\nb"], 'Enter single-line text.'];
    yield 'a name that is not UTF-8' => [['ds_name' => "a\xffb"], 'Enter single-line text.'];
    yield 'a blank name' => [['ds_name' => ' '], 'Enter a Data Source Name.'];
    yield 'a name beyond the column' => [['ds_name' => str_repeat('é', 251)], 'Enter at most %count% characters.', ['%count%' => 250]];
    yield 'no step' => [['ds_rrd_step' => '0'], 'Enter a valid positive integer.'];
    yield 'a step beyond the column' => [['ds_rrd_step' => '8388608'], 'Enter a valid positive integer.'];
    yield 'an internal name RRDtool refuses' => [['rrd_71_data_source_name' => 'traffic.out'], 'Enter a valid internal Data Source name (1-19 characters).'];
    yield 'an internal name beyond the column' => [['rrd_71_data_source_name' => str_repeat('a', 20)], 'Enter at most %count% characters.', ['%count%' => 19]];
    yield 'no minimum' => [['rrd_71_rrd_minimum' => ''], 'Enter a valid RRD limit or U.'];
    yield 'a blank maximum' => [['rrd_71_rrd_maximum' => ' '], 'Enter a valid RRD limit or U.'];
    yield 'a maximum beyond the column' => [['rrd_71_rrd_maximum' => str_repeat('9', 21)], 'Enter at most %count% characters.', ['%count%' => 20]];
    yield 'a heartbeat that is no number' => [['rrd_71_rrd_heartbeat' => '10m'], 'Enter a valid positive integer.'];
    yield 'a heartbeat beyond the column' => [['rrd_71_rrd_heartbeat' => '8388608'], 'Enter a valid positive integer.'];
    yield 'a type beyond any id' => [['rrd_71_data_source_type_id' => '12345678901'], 'Enter at most %count% characters.', ['%count%' => 10]];
    yield 'a custom value with a line break' => [['custom_1' => "a\r"], 'Enter single-line text.'];
    yield 'a custom value beyond the column' => [['custom_4' => str_repeat('a', 65536)], 'Enter at most %count% characters.', ['%count%' => 65535]];
});

test('a form the worker would refuse is refused at its field', function (array $change, string $message, array $parameters = []): void {
    $state = DataSourceEditorState::fromArray(snapshot());
    expect(fn() => $state->edit($change + $state->formData()))->toThrow(function (DataSourceRejected $error) use (&$message, &$change, &$parameters): void {
        expect([$error->getMessage(), $error->field, $error->parameters])->toBe([$message, array_key_first($change), $parameters]);
    }, message: 'The form was accepted.');
})->with('refused forms');

test('a revision changes with the snapshot', function (): void {
    $revision = DataSourceEdit::revision(['id' => 7, 'name' => 'Traffic']);
    expect($revision)->toMatch('/\A[a-f0-9]{64}\z/D')
        ->and(DataSourceEdit::revision(['id' => 7, 'name' => 'Traffic']))->toBe($revision)
        ->and(DataSourceEdit::revision(['id' => 7, 'name' => 'Uplink']))->not->toBe($revision);
});
