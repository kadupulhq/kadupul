<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\GraphTemplateEditorState;

use Kadupul\Graphing\Domain\GraphTemplateEditorState;
use Kadupul\Graphing\Domain\GraphTemplateRejected;
use Kadupul\Tests\GraphTemplateSnapshot;

// The worker's snapshot as the graph template page reads it, and the way a submitted form becomes an edit.
// The field definitions themselves (GraphParameterField) are characterized with the aggregate editor, which shares them.

const REVISION = 'dddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddd';

test('a new template starts from the workers defaults', function (): void {
    $state = GraphTemplateEditorState::fromArray(GraphTemplateSnapshot::find(0, ''));
    expect($state->template)->toBeNull();
    $data = $state->formData();
    expect([$data['name'], $data['multiple'], $data['test_source'], $data['graph_template_graph_id'], $data['revision']])->toBe(['', false, false, '0', ''])
        ->and($data['parameters']['height'])->toBe(['override' => false, 'value' => '150'])
        ->and($data['parameters']['slope_mode'])->toBe(['override' => false, 'value' => true])
        ->and([$state->items, $state->inputs, $state->graphs, $state->itemsRevision])->toBe([[], [], 0, '']);
});

test('an existing template is shown as stored', function (): void {
    $state = GraphTemplateEditorState::fromArray(GraphTemplateSnapshot::find(3, REVISION));
    $data = $state->formData();
    expect([$data['name'], $data['multiple'], $data['test_source'], $data['graph_template_graph_id'], $data['revision']])->toBe(['Edge <i>', true, false, '31', REVISION])
        ->and($data['parameters']['height'])->toBe(['override' => true, 'value' => '99'])
        ->and($data['parameters']['width'])->toBe(['override' => false, 'value' => '600'])
        ->and([$data['parameters']['title']['value'], $data['parameters']['auto_scale_opts']['override']])->toBe(['Edge <t>', true])
        ->and([count($state->items), $state->graphs, count($state->inputs)])->toBe([2, 2, 1])
        ->and($state->itemsRevision)->toBe(GraphTemplateSnapshot::ITEMS_REVISION)
        ->and($state->template)->toBe(['id' => 3, 'name' => 'Edge <i>', 'multiple' => true, 'test_source' => false])
        ->and($state->inputs[0])->toBe(['id' => 7, 'name' => 'Input <one>']);
    expect([$state->items[1]['data_source'], $state->items[1]['color'], $state->items[1]['hard_return'], $state->items[0]['hard_return']])->toBe(['Traffic <b> (traffic_in)', '00FF00', true, false]);
    $snapshot = GraphTemplateSnapshot::find(3, REVISION);
    $snapshot['items'][0]['data_source'] = null;
    $snapshot['items'][0]['color'] = null;
    expect([GraphTemplateEditorState::fromArray($snapshot)->items[0]['data_source'], GraphTemplateEditorState::fromArray($snapshot)->items[0]['color']])->toBe([null, null]);
});

dataset('malformed snapshots', function (): iterable {
    yield 'no revision' => [static fn(array $s): array => array_diff_key($s, ['revision' => 1])];
    yield 'revision not text' => [static fn(array $s): array => ['revision' => 5] + $s];
    yield 'no items revision' => [static fn(array $s): array => array_diff_key($s, ['items_revision' => 1])];
    yield 'items revision not text' => [static fn(array $s): array => ['items_revision' => 5] + $s];
    yield 'no row id' => [static fn(array $s): array => array_diff_key($s, ['graph_template_graph_id' => 1])];
    yield 'graphs not a number' => [static fn(array $s): array => ['graphs' => '2'] + $s];
    yield 'template not a list' => [static fn(array $s): array => ['template' => 'x'] + $s];
    yield 'template without a name' => [static fn(array $s): array => ['template' => ['id' => 3]] + $s];
    yield 'template flag not a bool' => [static fn(array $s): array => ['template' => ['multiple' => 'on'] + $s['template']] + $s];
    yield 'no fields' => [static fn(array $s): array => array_diff_key($s, ['fields' => 1])];
    yield 'field not a list' => [static fn(array $s): array => ['fields' => ['x']] + $s];
    yield 'field malformed' => [static fn(array $s): array => ['fields' => [['name' => 'height']]] + $s];
    yield 'no items' => [static fn(array $s): array => array_diff_key($s, ['items' => 1])];
    yield 'item malformed' => [static fn(array $s): array => ['items' => [['id' => 11]]] + $s];
    yield 'item not a list' => [static fn(array $s): array => ['items' => ['x']] + $s];
    yield 'hard return not a bool' => [static fn(array $s): array => ['items' => [['hard_return' => 1] + $s['items'][0]]] + $s];
    yield 'inputs malformed' => [static fn(array $s): array => ['inputs' => [['id' => 'x', 'name' => 'y']]] + $s];
    yield 'input not a list' => [static fn(array $s): array => ['inputs' => ['x']] + $s];
});

test('anything but the workers shape is refused', function (callable $break): void {
    $this->expectException(\UnexpectedValueException::class);
    GraphTemplateEditorState::fromArray($break(GraphTemplateSnapshot::find(3, REVISION)));
})->with('malformed snapshots');

test('a submitted form becomes the edit the worker saves', function (): void {
    $state = GraphTemplateEditorState::fromArray(GraphTemplateSnapshot::find(3, REVISION));
    $data = $state->formData();
    $data['name'] = '  Edge  ';
    $data['multiple'] = false;
    $data['test_source'] = true;
    $data['parameters']['width'] = ['override' => true, 'value' => '640'];
    $data['parameters']['slope_mode'] = ['override' => true, 'value' => false];
    $edit = $state->edit($data);
    expect([$edit->name, $edit->multiple, $edit->testSource, $edit->graphTemplateGraphId])->toBe(['Edge', false, true, 31]);
    // Unlike an aggregate template, every field is sent with its value: a graph template owns them all.
    expect($edit->parameters)->toHaveCount(6)
        ->and($edit->parameters['width'])->toBe(['override' => true, 'value' => '640'])
        ->and($edit->parameters['slope_mode'])->toBe(['override' => true, 'value' => false])
        ->and($edit->parameters['image_format_id'])->toBe(['override' => false, 'value' => '1'])
        ->and($edit->parameters['title'])->toBe(['override' => false, 'value' => 'Edge <t>']);
});

test('a field the post lacks is sent empty and never as whatever the worker stored', function (): void {
    $state = GraphTemplateEditorState::fromArray(GraphTemplateSnapshot::find(3, REVISION));
    // A field missing from the data, or a value that is not text, is an empty value that is not overridden.
    $edit = $state->edit(['name' => 'Edge', 'graph_template_graph_id' => '31', 'parameters' => ['width' => ['override' => true, 'value' => ['x']], 'height' => 'x']]);
    expect($edit->parameters['width'])->toBe(['override' => true, 'value' => ''])
        ->and($edit->parameters['height'])->toBe(['override' => false, 'value' => ''])
        ->and($edit->parameters['slope_mode'])->toBe(['override' => false, 'value' => false])
        ->and([$edit->multiple, $edit->testSource])->toBe([false, false]);
});

dataset('refused forms', function (): iterable {
    $range = 'Enter a whole number from %min% to %max%.';
    yield 'height beyond the column' => [['parameters' => ['height' => ['override' => true, 'value' => '8388608']]], $range, 'height'];
    yield 'width below the column' => [['parameters' => ['width' => ['override' => false, 'value' => '-8388609']]], $range, 'width'];
    yield 'a number with more digits than any column' => [['parameters' => ['width' => ['override' => true, 'value' => '99999999999999999999']]], $range, 'width'];
    yield 'a blank name' => [['name' => ' '], 'Enter a value.', 'name'];
    yield 'a row id the form lost' => [['graph_template_graph_id' => ''], 'Invalid command.', 'graph_template_graph_id'];
    yield 'a row id with a sign' => [['graph_template_graph_id' => '-1'], 'Invalid command.', 'graph_template_graph_id'];
    yield 'a row id with leading zeros' => [['graph_template_graph_id' => '031'], 'Invalid command.', 'graph_template_graph_id'];
    yield 'a row id beyond the column' => [['graph_template_graph_id' => '4294967296'], 'Invalid command.', 'graph_template_graph_id'];
    yield 'a row id that is not text' => [['graph_template_graph_id' => 31], 'Invalid command.', 'graph_template_graph_id'];
});

test('a form the worker would refuse is refused first', function (array $change, string $message, ?string $field): void {
    $state = GraphTemplateEditorState::fromArray(GraphTemplateSnapshot::find(3, REVISION));
    expect(fn() => $state->edit(array_replace_recursive($state->formData(), $change)))->toThrow(function (GraphTemplateRejected $error) use (&$message, &$field): void {
        expect([$error->getMessage(), $error->field])->toBe([$message, $field]);
    }, message: 'The form was accepted.');
})->with('refused forms');

test('the column bounds themselves and what is not a whole number are left to the worker', function (): void {
    $state = GraphTemplateEditorState::fromArray(GraphTemplateSnapshot::find(3, REVISION));
    foreach (['-8388608', '8388607', '0', '', 'tall', '1.5'] as $value) {
        $data = $state->formData();
        $data['parameters']['height'] = ['override' => true, 'value' => $value];
        expect($state->edit($data)->parameters['height']['value'])->toBe($value, $value);
    }
});

test('a new template keeps row zero for the worker to create', function (): void {
    $state = GraphTemplateEditorState::fromArray(GraphTemplateSnapshot::find(0, ''));
    expect($state->edit(['name' => 'Fresh'] + $state->formData())->graphTemplateGraphId)->toBe(0);
});
