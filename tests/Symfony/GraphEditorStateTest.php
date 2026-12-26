<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\GraphEditorState;

use Kadupul\Graphing\Domain\GraphEditorState;
use Kadupul\Graphing\Domain\GraphRejected;
use Kadupul\Graphing\Domain\GraphText;

// The worker's snapshot of a Graph as the page reads it, and the way a submitted form becomes an edit.

/** @return array<string, mixed> */
function snapshot(): array
{
    $input = static fn(int $id, string $column, string $kind, string $value): array => ['id' => $id, 'name' => 'Input ' . $id, 'column_name' => $column, 'kind' => $kind, 'value' => $value];

    return ['id' => 7, 'title' => 'Core - Traffic', 'graph_template_id' => 4, 'template_spec' => '4', 'host_id' => 3, 'revision' => 'r',
        'editable_graph_fields' => ['title' => true, 'height' => true, 'right_axis_format' => true, 'slope_mode' => true, 'image_format_id' => true, 'unit_exponent_value' => true, 'width' => false],
        'graph_values' => ['title' => 'Traffic', 'height' => '200', 'right_axis_format' => '0', 'slope_mode' => 'on', 'image_format_id' => '3', 'width' => '700'],
        'input_fields' => [$input(1, 'text_format', 'text', 'In'), $input(2, 'hard_return', 'checkbox', 'on'), $input(3, 'dash_offset', 'text', '')]];
}

test('a snapshot is shown with the fields its template leaves open', function (): void {
    expect(GraphEditorState::fromArray(snapshot())->formData())->toBe([
        'revision' => 'r', 'template_spec' => '4', 'host_id' => 3, 'g_title' => 'Traffic', 'g_height' => '200', 'g_right_axis_format' => '0', 'g_slope_mode' => true, 'g_image_format_id' => 3, 'g_unit_exponent_value' => '',
        'inp_1' => 'In', 'inp_2' => true, 'inp_3' => '',
    ]);
    $fixed = GraphEditorState::fromArray(['can_change_template' => false, 'can_change_device' => false] + snapshot());
    expect(array_intersect_key($fixed->formData(), ['template_spec' => 1, 'host_id' => 1]))->toBe([]);
});

test('rows and cells that are none are left out', function (): void {
    $state = GraphEditorState::fromArray([
        'templates' => ['cg_4' => 'Traffic', 5 => ['dropped']], 'devices' => [3 => 'Core', 'x' => 'dropped'], 'image_formats' => 'x', 'editable_graph_fields' => [0 => true, 'title' => 1], 'graph_values' => ['title' => ['x'], 'height' => 200],
        'input_fields' => ['x', ['name' => 'no id'], ['id' => '1']], 'items' => ['x', ['id' => 'x'], ['id' => '11', 'sequence' => '2', 'type' => 'AREA', 'hard_return' => 1]],
        'related_data_sources' => ['x', ['name' => 'no id'], ['id' => '9', 'name' => 'Traffic'], ['id' => 10]], 'debug_command' => 'rrdtool', 'debug_output' => 5,
    ]);
    expect([$state->templates, $state->devices, $state->imageFormats])->toBe([['cg_4' => 'Traffic'], [3 => 'Core'], []])
        ->and([$state->editableGraphFields, $state->graphValues])->toBe([['title' => true], ['height' => '200']])
        ->and($state->inputFields)->toBe([['id' => 1, 'name' => '', 'column_name' => '', 'kind' => 'text', 'choices' => [], 'value' => '']])
        ->and($state->items)->toBe([['id' => 11, 'sequence' => 2, 'type' => 'AREA', 'data_source' => '', 'cf' => '', 'text_format' => '', 'value' => '', 'color_hex' => '', 'hard_return' => true]])
        ->and($state->relatedDataSources)->toBe([['id' => 9, 'name' => 'Traffic'], ['id' => 10, 'name' => '']])
        ->and([$state->id, $state->templateSpec, $state->canChangeTemplate, $state->canChangeDevice, $state->debugCommand, $state->debugOutput, $state->revision])->toBe([0, '0', true, true, 'rrdtool', null, '']);
});

test('a submitted form becomes the edit the worker saves', function (): void {
    $state = GraphEditorState::fromArray(snapshot());
    $posted = ['template_spec' => 'cg_5', 'host_id' => 8, 'g_title' => 'Uplink', 'g_height' => '8388607', 'g_right_axis_format' => '', 'g_slope_mode' => false, 'g_image_format_id' => 1, 'g_unit_exponent_value' => null,
        'g_width' => 'forged', 'inp_1' => 'Out', 'inp_2' => false, 'inp_3' => '1234'];
    $edit = $state->edit($posted);
    expect([$edit->templateSpec, $edit->hostId, $edit->untemplated])->toBe(['cg_5', 8, false])
        ->and($edit->graphFields)->toBe(['title' => 'Uplink', 'height' => '8388607', 'right_axis_format' => '', 'slope_mode' => '', 'image_format_id' => '1', 'unit_exponent_value' => ''])
        ->and($edit->inputValues)->toBe([1 => 'Out', 2 => '', 3 => '1234'])
        ->and([$state->edit(['g_slope_mode' => true, 'g_image_format_id' => 'x'] + $posted)->graphFields['slope_mode'], $state->edit(['g_image_format_id' => 'x'] + $posted)->graphFields['image_format_id']])->toBe(['on', '1']);

    // The template and device a Graph may not change are the stored ones, whatever is posted.
    $fixed = GraphEditorState::fromArray(['can_change_template' => false, 'can_change_device' => false] + snapshot())->edit($posted);
    expect([$fixed->templateSpec, $fixed->hostId])->toBe(['4', 3]);
    $missing = $state->edit(['template_spec' => 5, 'host_id' => '8'] + $posted);
    expect([$missing->templateSpec, $missing->hostId])->toBe(['4', 3]);
});

dataset('refused forms', function (): iterable {
    yield 'a blank title' => [['g_title' => ' '], 'Enter a Graph Title.'];
    yield 'a title beyond the column' => [['g_title' => str_repeat('é', 256)], 'Enter at most %count% characters.', ['%count%' => 255]];
    yield 'a height of nothing' => [['g_height' => '0'], 'Enter a valid positive integer.'];
    yield 'a height beyond the column' => [['g_height' => '8388608'], 'Enter a valid positive integer.'];
    yield 'an axis format with a leading zero' => [['g_right_axis_format' => '01'], 'Enter a valid integer.'];
    yield 'an axis format beyond the column' => [['g_right_axis_format' => '8388608'], 'Enter a valid integer.'];
    yield 'an exponent beyond the column' => [['g_unit_exponent_value' => '123456'], 'Enter at most %count% characters.', ['%count%' => 5]];
    yield 'an input with a line break' => [['inp_1' => "In\n"], 'Enter single-line text.'];
    yield 'an input beyond the column it fills' => [['inp_3' => '12345'], 'Enter at most %count% characters.', ['%count%' => 4]];
});

test('a form the worker would refuse is refused at its field', function (array $change, string $message, array $parameters = []): void {
    $state = GraphEditorState::fromArray(snapshot());
    expect(fn() => $state->edit($change + $state->formData()))->toThrow(function (GraphRejected $error) use (&$message, &$change, &$parameters): void {
        expect([$error->getMessage(), $error->field, $error->parameters])->toBe([$message, array_key_first($change), $parameters]);
    }, message: 'The form was accepted.');
})->with('refused forms');

dataset('texts', function (): iterable {
    yield 'nothing' => [null, ''];
    yield 'a number' => [5, '5'];
    yield 'characters, not bytes' => ['ééééé', 'ééééé'];
    yield 'one too many' => ['éééééé', null];
    yield 'a list' => [['x'], null];
    yield 'a NUL' => ["a\0", null];
    yield 'bytes that are not UTF-8' => ["\xff", null];
});

test('text is one line of utf8 that fits', function (mixed $raw, ?string $text): void {
    if ($text === null) {
        $this->expectException(GraphRejected::class);
    }
    expect(GraphText::singleLine($raw, 'title', 5))->toBe($text);
})->with('texts');
