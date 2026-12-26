<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\GraphTemplateItemEdit;

use Kadupul\Graphing\Domain\GraphTemplateItemEdit;
use Kadupul\Graphing\Domain\GraphTemplateRejected;

/** @return array<string, mixed> */
function data(): array
{
    return ['graph_type_id' => '20', 'task_item_id' => '4294967295', 'color_id' => '', 'alpha' => '7f', 'consolidation_function_id' => 1, 'cdef_id' => 0, 'vdef_id' => 0, 'shift' => true, 'value' => '-1.5e3',
        'gprint_id' => 2, 'textalign' => 'left', 'text_format' => 'In', 'hard_return' => true, 'line_width' => '1,5', 'dashes' => '5,3.5', 'dash_offset' => '4'];
}

test('an item is normalized and round trips through the payload', function (): void {
    $edit = GraphTemplateItemEdit::fromArray(data());
    // A select that was left empty is no record, and a decimal comma is a decimal point.
    expect($edit->toArray())->toBe(array_replace(data(), ['graph_type_id' => 20, 'task_item_id' => 4294967295, 'color_id' => 0, 'alpha' => '7F', 'line_width' => '1.5']))
        ->and(GraphTemplateItemEdit::fromArray($edit->toArray()))->toEqual($edit);
});

dataset('widths', function (): iterable {
    yield 'LINE1' => [4, '9', '1.00'];
    yield 'LINE2' => [5, '9', '2.00'];
    yield 'LINE3' => [6, '9', '3.00'];
    yield 'LINE:STACK' => [20, '99.99', '99.99'];
    yield 'LINE:STACK without a width' => [20, '', '1.00'];
    yield 'AREA' => [7, '9', '0.00'];
});

test('the type of a line decides its width', function (int $type, string $posted, string $stored): void {
    expect(GraphTemplateItemEdit::fromArray(['graph_type_id' => $type, 'line_width' => $posted])->lineWidth)->toBe($stored);
})->with('widths');

dataset('refused items', function (): iterable {
    yield 'no graph type' => [['graph_type_id' => null], 'Choose one of the offered values.', 'graph_type_id'];
    yield 'a graph type of another type' => [['graph_type_id' => 4.0], 'Choose one of the offered values.', 'graph_type_id'];
    yield 'a graph type beyond the column' => [['graph_type_id' => 256], 'Choose one of the offered values.', 'graph_type_id'];
    yield 'an empty graph type' => [['graph_type_id' => ''], 'Choose one of the offered values.', 'graph_type_id'];
    yield 'a signed id' => [['color_id' => '-1'], 'Choose one of the offered values.', 'color_id'];
    yield 'an id beyond the column' => [['cdef_id' => '16777216'], 'Choose one of the offered values.', 'cdef_id'];
    yield 'an opacity that is no byte' => [['alpha' => 'F'], 'Enter a valid value.', 'alpha'];
    yield 'a shift that is no number' => [['value' => 'an hour'], 'Enter a valid value.', 'value'];
    yield 'a tick that is no number' => [['graph_type_id' => 30, 'shift' => false, 'value' => 'x'], 'Enter a valid value.', 'value'];
    yield 'an alignment that is no word' => [['textalign' => 'left;'], 'Choose one of the offered values.', 'textalign'];
    yield 'a width that is no number' => [['line_width' => '1px'], 'Enter a valid value.', 'line_width'];
    yield 'a width of nothing' => [['line_width' => '0'], 'Enter a valid value.', 'line_width'];
    yield 'a width with two points' => [['line_width' => '1.2.3'], 'Enter a valid value.', 'line_width'];
    yield 'dashes that are no list' => [['dashes' => '5,'], 'Enter a valid value.', 'dashes'];
    yield 'a dash offset that is no number' => [['dash_offset' => '-1'], 'Enter a valid value.', 'dash_offset'];
    yield 'a legend of another type' => [['text_format' => ['In']], 'Enter single-line text.', 'text_format'];
    yield 'a legend with a line break' => [['text_format' => "In\n"], 'Enter single-line text.', 'text_format'];
    yield 'a legend that is not UTF-8' => [['text_format' => "In\xff"], 'Enter single-line text.', 'text_format'];
    yield 'a legend beyond the column' => [['text_format' => str_repeat('é', 256)], 'Enter at most %count% characters.', 'text_format', ['%count%' => '255']];
});

test('an item rrdtool or its columns cannot take is refused at its field', function (array $change, string $message, string $field, array $parameters = []): void {
    expect(fn() => GraphTemplateItemEdit::fromArray($change + data()))->toThrow(function (GraphTemplateRejected $error) use (&$message, &$field, &$parameters): void {
        expect([$error->getMessage(), $error->field, $error->parameters])->toBe([$message, $field, $parameters]);
    }, message: 'The item was accepted.');
})->with('refused items');

test('text is only a number where it is drawn as one', function (): void {
    expect(GraphTemplateItemEdit::fromArray(['graph_type_id' => 1, 'value' => '|host_description|'])->value)->toBe('|host_description|')
        ->and(GraphTemplateItemEdit::fromArray(['graph_type_id' => 4, 'value' => '5e'])->value)->toBe('5e')
        ->and(GraphTemplateItemEdit::fromArray(['graph_type_id' => 1, 'text_format' => str_repeat('é', 255)])->textFormat)->toBe(str_repeat('é', 255));
});
