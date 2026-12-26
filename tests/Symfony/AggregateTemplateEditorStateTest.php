<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\AggregateTemplateEditorState;

use Kadupul\Graphing\Domain\AggregateTemplateEditorState;
use Kadupul\Graphing\Domain\AggregateTemplateRejected;
use Kadupul\Graphing\Domain\GraphParameterField;
use Kadupul\Tests\AggregateTemplateSnapshot;

// The worker's snapshot as the page reads it, and the way a submitted form becomes an edit.

const REVISION = 'cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc';

test('the first step has only the graph templates to choose from', function (): void {
    $state = AggregateTemplateEditorState::fromArray(AggregateTemplateSnapshot::find(0, 0, ''));
    expect($state->template)->toBeNull()
        ->and($state->graphTemplate)->toBeNull()
        ->and($state->graphTemplates)->toBe([['id' => 5, 'name' => 'Traffic <b>'], ['id' => 6, 'name' => 'Traffic <b>']])
        ->and([$state->fields, $state->items, $state->colorTemplates])->toBe([[], [], []]);
    // Nothing is chosen, so there is nothing to save.
    $this->expectException(AggregateTemplateRejected::class);
    $this->expectExceptionMessage('Choose a graph template.');
    $state->edit([]);
});

test('a new template starts from the workers defaults', function (): void {
    $state = AggregateTemplateEditorState::fromArray(AggregateTemplateSnapshot::find(0, 5, ''));
    $data = $state->formData();
    expect([$data['name'], $data['gprint_prefix'], $data['gprint_format'], $data['total_prefix'], $data['revision']])->toBe(['', '', false, '', ''])
        ->and([$data['graph_type'], $data['total'], $data['total_type'], $data['order_type']])->toBe(['8', '1', '1', '1'])
        ->and($data['parameters']['height'])->toBe(['override' => false, 'value' => '150'])
        ->and($data['items'][11])->toBe(['color_template' => null, 'skip' => false, 'total' => true])
        ->and($state->setting('graph_type'))->toBe(8);
});

test('an existing template is shown as stored', function (): void {
    $state = AggregateTemplateEditorState::fromArray(AggregateTemplateSnapshot::find(3, 0, REVISION));
    $data = $state->formData();
    expect([$data['name'], $data['gprint_prefix'], $data['gprint_format'], $data['total_prefix'], $data['revision'], $data['graph_type']])->toBe(['Edge <i>', 'pfx', true, 'Sum', REVISION, '4'])
        ->and($data['parameters']['height'])->toBe(['override' => true, 'value' => '99'])
        ->and($state->setting('graph_type'))->toBe(4)
        ->and($state->graphs)->toBe(2);
});

dataset('malformed snapshots', function (): iterable {
    yield 'no revision' => [static fn(array $s): array => array_diff_key($s, ['revision' => 1])];
    yield 'graphs not a number' => [static fn(array $s): array => ['graphs' => '2'] + $s];
    yield 'template not a list' => [static fn(array $s): array => ['template' => 'x'] + $s];
    yield 'template without a name' => [static fn(array $s): array => ['template' => ['id' => 3]] + $s];
    yield 'graph template not a list' => [static fn(array $s): array => ['graph_template' => 'x'] + $s];
    yield 'graph template without a name' => [static fn(array $s): array => ['graph_template' => ['id' => 5]] + $s];
    yield 'graph templates malformed' => [static fn(array $s): array => ['graph_templates' => [['id' => 'x']]] + $s];
    yield 'no choices' => [static fn(array $s): array => array_diff_key($s, ['choices' => 1])];
    yield 'choice malformed' => [static fn(array $s): array => ['choices' => ['graph_type' => [['value' => 0]]] + $s['choices']] + $s];
    yield 'default not a number' => [static fn(array $s): array => ['defaults' => ['total' => 'x'] + $s['defaults']] + $s];
    yield 'no fields' => [static fn(array $s): array => array_diff_key($s, ['fields' => 1])];
    yield 'field not a list' => [static fn(array $s): array => ['fields' => ['x']] + $s];
    yield 'field malformed' => [static fn(array $s): array => ['fields' => [['name' => 'height']]] + $s];
    yield 'items malformed' => [static fn(array $s): array => ['items' => [['id' => 11]]] + $s];
    yield 'item not a list' => [static fn(array $s): array => ['items' => ['x']] + $s];
    yield 'no helpers' => [static fn(array $s): array => ['helpers' => 1] + $s];
    yield 'color templates malformed' => [static fn(array $s): array => ['color_templates' => [['id' => 'x', 'name' => 'y']]] + $s];
});

test('anything but the workers shape is refused', function (callable $break): void {
    $this->expectException(\UnexpectedValueException::class);
    AggregateTemplateEditorState::fromArray($break(AggregateTemplateSnapshot::find(3, 0, REVISION)));
})->with('malformed snapshots');

test('a submitted form becomes the edit the worker saves', function (): void {
    $state = AggregateTemplateEditorState::fromArray(AggregateTemplateSnapshot::find(3, 0, REVISION));
    $data = $state->formData();
    $data['name'] = '  Edge  ';
    $data['parameters']['width'] = ['override' => true, 'value' => '640'];
    $data['parameters']['vertical_label'] = ['override' => false, 'value' => 'ignored'];
    $data['parameters']['slope_mode'] = ['override' => true, 'value' => false];
    $data['items'][11] = ['color_template' => '4', 'skip' => false, 'total' => true];
    $data['items'][13] = ['color_template' => null, 'skip' => true, 'total' => false];
    $edit = $state->edit($data);
    expect([$edit->name, $edit->graphTemplateId])->toBe(['Edge', 5])
        ->and($edit->parameters['width'])->toBe(['override' => true, 'value' => '640'])
        ->and($edit->parameters['vertical_label'])->toBe(['override' => false])
        ->and($edit->parameters['slope_mode'])->toBe(['override' => true, 'value' => false]);
    // 12 is forced to Skip; 13 has no color select, so its stored color template stays.
    expect($edit->items)->toBe([11 => ['color_template' => 4, 'skip' => false, 'total' => true], 12 => ['color_template' => 0, 'skip' => true, 'total' => false], 13 => ['color_template' => 0, 'skip' => true, 'total' => false]]);
});

dataset('refused forms', function (): iterable {
    yield 'height beyond the column' => [['parameters' => ['height' => ['override' => true, 'value' => '8388608']]], 'Enter a whole number from %min% to %max%.', 'height'];
    yield 'width below the column' => [['parameters' => ['width' => ['override' => true, 'value' => '-8388609']]], 'Enter a whole number from %min% to %max%.', 'width'];
    yield 'a skipped item that is also totaled' => [['items' => [11 => ['color_template' => null, 'skip' => true, 'total' => true]]], 'An item cannot be both skipped and totaled.', 'items'];
    yield 'nothing totaled' => [['items' => [11 => ['color_template' => null, 'skip' => false, 'total' => false], 13 => ['color_template' => null, 'skip' => false, 'total' => false]]], 'Tick Total on at least one item.', 'items'];
    yield 'a setting that is not a number' => [['total' => 'x'], 'Choose one of the offered values.', 'total'];
    yield 'a setting with a sign' => [['graph_type' => '-1'], 'Choose one of the offered values.', 'graph_type'];
    yield 'a setting with leading zeros' => [['order_type' => '01'], 'Choose one of the offered values.', 'order_type'];
    yield 'a blank name' => [['name' => ' '], 'Enter a value.', 'name'];
});

test('a form the worker would refuse is refused first', function (array $change, string $message, ?string $field): void {
    $state = AggregateTemplateEditorState::fromArray(AggregateTemplateSnapshot::find(3, 0, REVISION));
    $data = array_replace_recursive($state->formData(), $change);
    // The posted items replace the stored ones rather than merge with them.
    isset($change['items']) && $data['items'] = $change['items'] + $state->formData()['items'];
    expect(fn() => $state->edit($data))->toThrow(function (AggregateTemplateRejected $error) use (&$message, &$field): void {
        expect([$error->getMessage(), $error->field])->toBe([$message, $field]);
    }, message: 'The form was accepted.');
})->with('refused forms');

test('none clears a stored color template and an item without a color keeps it', function (): void {
    $snapshot = AggregateTemplateSnapshot::find(3, 0, REVISION);
    // Item 13 has no color select; give it a stored color template that only the worker may change.
    $snapshot['items'][2]['color_template'] = 9;
    $state = AggregateTemplateEditorState::fromArray($snapshot);
    $data = $state->formData();
    expect($data['items'][11]['color_template'])->toBe('4')
        ->and($state->edit($data)->items[11]['color_template'])->toBe(4);
    foreach ([null, ''] as $none) {
        $data['items'][11]['color_template'] = $none;
        $items = $state->edit($data)->items;
        expect([$items[11]['color_template'], $items[13]['color_template']])->toBe([0, 9], json_encode($none));
    }
});

test('a template with no item to total cannot be saved', function (): void {
    $snapshot = AggregateTemplateSnapshot::find(3, 0, REVISION);
    $snapshot['items'] = [];
    $state = AggregateTemplateEditorState::fromArray($snapshot);
    $this->expectException(AggregateTemplateRejected::class);
    $this->expectExceptionMessage('Tick Total on at least one item.');
    $state->edit($state->formData());
});

test('the column bounds themselves are accepted', function (): void {
    $state = AggregateTemplateEditorState::fromArray(AggregateTemplateSnapshot::find(3, 0, REVISION));
    foreach (['-8388608', '8388607', '0', '', 'tall'] as $value) {
        $data = $state->formData();
        $data['parameters']['height'] = ['override' => true, 'value' => $value];
        expect($state->edit($data)->parameters['height']['value'] ?? null)->toBe($value, $value);
    }
});

dataset('numbers', function (): iterable {
    yield 'maximum' => ['8388607', false];
    yield 'above' => ['8388608', true];
    yield 'minimum' => ['-8388608', false];
    yield 'below' => ['-8388609', true];
    yield 'leading zeros' => ['0000000000000000000000000000000007', false];
    yield 'leading zeros above' => ['0000000000000000000000000000009999999', true];
    yield 'negative zero' => ['-0', false];
    yield 'more digits than any column' => ['1234567890123456789', true];
    yield 'not a whole number' => ['1.5', false];
    yield 'text' => ['tall', false];
    yield 'empty' => ['', false];
    yield 'a sign alone' => ['-', false];
    yield 'trailing line break' => ["5\n", false];
});

test('a whole number outside the column is recognised', function (string $value, bool $outside): void {
    expect(GraphParameterField::outOfRange($value, [-8388608, 8388607]))->toBe($outside);
})->with('numbers');

dataset('malformed fields', function (): iterable {
    $good = ['name' => 'height', 'method' => 'textbox', 'label' => 'Height', 'description' => '', 'max_length' => 50, 'none' => null, 'options' => null, 'override' => false, 'value' => '1', 'range' => [0, 5]];
    yield 'name with an upper-case letter' => [['name' => 'Height'] + $good];
    yield 'name too long' => [['name' => str_repeat('a', 41)] + $good];
    yield 'method not text' => [['method' => 1] + $good];
    yield 'label not text' => [['label' => null] + $good];
    yield 'override not a bool' => [['override' => 'on'] + $good];
    yield 'value an array' => [['value' => ['1']] + $good];
    yield 'max length text' => [['max_length' => '50'] + $good];
    yield 'none not text' => [['none' => 0] + $good];
    yield 'options not a list' => [['options' => ['a' => ['value' => '1', 'label' => 'x']]] + $good];
    yield 'option without a label' => [['options' => [['value' => '1']]] + $good];
    yield 'range with one end' => [['range' => [1]] + $good];
    yield 'range reversed' => [['range' => [5, 1]] + $good];
    yield 'range not whole numbers' => [['range' => ['1', '5']] + $good];
    yield 'range not a list' => [['range' => 'x'] + $good];
    yield 'checkbox with text' => [['method' => 'checkbox'] + $good];
    yield 'text with a bool' => [['value' => true] + $good];
    yield 'options not an array' => [['options' => 'x'] + $good];
});

test('a field the worker does not define is refused', function (array $data): void {
    $this->expectException(\UnexpectedValueException::class);
    GraphParameterField::fromArray($data);
})->with('malformed fields');

test('the message of a range names both ends', function (): void {
    expect(GraphParameterField::rangeMessage([-5, 9]))->toBe(['Enter a whole number from %min% to %max%.', ['%min%' => '-5', '%max%' => '9']]);
});
