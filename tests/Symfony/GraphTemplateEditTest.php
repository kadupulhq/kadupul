<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\GraphTemplateEdit;

use Kadupul\Graphing\Domain\GraphTemplateEdit;
use Kadupul\Graphing\Domain\GraphTemplateRejected;
use Kadupul\Graphing\Domain\GraphTemplateResize;
use Kadupul\Graphing\Domain\GraphTemplateSelection;

// The shape and grammar of what the editor posts and what a bulk action carries.

const HASH = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

/** @return array<string, mixed> */
function data(array $override = []): array
{
    return $override + ['name' => ' Traffic ', 'multiple' => true, 'test_source' => false, 'graph_template_graph_id' => 4,
        'parameters' => ['height' => ['value' => '120', 'override' => true], 'slope_mode' => ['value' => true, 'override' => false]]];
}

test('an edit round trips through the payload the worker decodes', function (): void {
    $edit = GraphTemplateEdit::fromArray(data());
    expect([$edit->name, $edit->multiple, $edit->testSource, $edit->graphTemplateGraphId])->toBe(['Traffic', true, false, 4])
        ->and(GraphTemplateEdit::fromArray($edit->toArray()))->toEqual($edit)
        ->and($edit->parameters)->toBe(['height' => ['value' => '120', 'override' => true], 'slope_mode' => ['value' => true, 'override' => false]])
        ->and(GraphTemplateEdit::fromArray(data(['graph_template_graph_id' => 0]))->graphTemplateGraphId)->toBe(0);
});

dataset('refused edits', function (): iterable {
    yield 'unknown key' => [['extra' => 1], null, 'Invalid command.'];
    yield 'name missing' => [['name' => null], 'name', 'Enter single-line text.'];
    yield 'name not text' => [['name' => 5], 'name', 'Enter single-line text.'];
    yield 'name blank' => [['name' => " \t"], 'name', 'Enter a value.'];
    yield 'name with a line break' => [['name' => "a\nb"], 'name', 'Enter single-line text.'];
    yield 'name not utf-8' => [['name' => "a\xff"], 'name', 'Enter single-line text.'];
    yield 'name too long' => [['name' => str_repeat('n', 256)], 'name', 'Enter at most %count% characters.'];
    yield 'multiple not a boolean' => [['multiple' => 'on'], null, 'Invalid command.'];
    yield 'test source not a boolean' => [['test_source' => 1], null, 'Invalid command.'];
    yield 'row id not a number' => [['graph_template_graph_id' => '4'], null, 'Invalid command.'];
    yield 'row id negative' => [['graph_template_graph_id' => -1], 'graph_template_graph_id', 'Invalid command.'];
    yield 'row id beyond the column' => [['graph_template_graph_id' => 4294967296], 'graph_template_graph_id', 'Invalid command.'];
    yield 'parameters not a list of fields' => [['parameters' => 'x'], null, 'Invalid command.'];
    yield 'parameter name a number' => [['parameters' => [5 => ['value' => 'x', 'override' => false]]], null, 'Invalid command.'];
    yield 'parameter not an object' => [['parameters' => ['height' => '5']], null, 'Invalid command.'];
    yield 'parameter with an extra key' => [['parameters' => ['height' => ['value' => '5', 'override' => false, 'x' => 1]]], null, 'Invalid command.'];
    yield 'parameter without a value' => [['parameters' => ['height' => ['override' => false]]], null, 'Invalid command.'];
    yield 'parameter value a number' => [['parameters' => ['height' => ['value' => 5, 'override' => false]]], null, 'Invalid command.'];
    yield 'parameter override not a boolean' => [['parameters' => ['height' => ['value' => '5', 'override' => 'on']]], null, 'Invalid command.'];
    yield 'parameter named badly' => [['parameters' => ['Height' => ['value' => '5', 'override' => false]]], null, 'Invalid command.'];
    yield 'parameter value with a control character' => [['parameters' => ['height' => ['value' => "5\x00", 'override' => false]]], 'height', 'Enter single-line text.'];
    yield 'parameter value too long' => [['parameters' => ['height' => ['value' => str_repeat('9', 256), 'override' => false]]], 'height', 'Enter at most %count% characters.'];
    yield 'too many parameters' => [['parameters' => array_fill_keys(array_map(static fn(int $i): string => 'f' . str_repeat('a', $i), range(1, 65)), ['value' => '', 'override' => false])], null, 'Invalid command.'];
});

test('a malformed edit is refused with its field', function (array $override, ?string $field, string $message): void {
    expect(fn() => GraphTemplateEdit::fromArray(data($override)))->toThrow(function (GraphTemplateRejected $error) use (&$field, &$message): void {
        expect([$error->field, $error->getMessage()])->toBe([$field, $message]);
    }, message: 'A malformed edit was accepted.');
})->with('refused edits');

test('the revision covers the template and its graph row whatever the driver returns', function (): void {
    $row = ['id' => '1', 'name' => 'Traffic', 'multiple' => '', 'test_source' => 'on', 'hash' => 'ignored'];
    $graph = ['id' => 1, 'title' => 'T', 'height' => '120', 'unit_value' => null];
    $revision = GraphTemplateEdit::revision($row, $graph);
    expect($revision)->toMatch('/\A[a-f0-9]{64}\z/');
    // The order of the columns, an integer for a string, a null and a column that is not covered change nothing.
    expect(GraphTemplateEdit::revision(['id' => 1, 'test_source' => 'on', 'name' => 'Traffic', 'multiple' => '', 'hash' => 'other'], ['height' => 120, 'title' => 'T', 'id' => '1']))->toBe($revision);
    foreach ([[['name' => 'Other'] + $row, $graph], [$row, ['title' => 'U'] + $graph], [$row, []], [['test_source' => ''] + $row, $graph]] as [$changedRow, $changedGraph]) {
        expect(GraphTemplateEdit::revision($changedRow, $changedGraph))->not->toBe($revision);
    }
});

test('a selection needs one to hundred distinct templates with revisions', function (): void {
    $selection = new GraphTemplateSelection([5 => HASH, '2' => HASH]);
    expect($selection->ids())->toBe([2, 5])
        ->and($selection->revisions)->toBe([2 => HASH, 5 => HASH])
        ->and(GraphTemplateSelection::validateIds(['9', 2]))->toBe([2, 9]);
    foreach ([[], range(1, 101)] as $ids) {
        try {
            GraphTemplateSelection::validateIds($ids);
            $this->fail('A selection of the wrong size was accepted.');
        } catch (\InvalidArgumentException $error) {
            expect($error->getMessage())->toBe('Select between 1 and 100 graph templates.');
        }
    }
    foreach ([['a' => 1], [0], [1, 1], [1.5], ['01'], [16777216], [null]] as $ids) {
        expect(fn() => GraphTemplateSelection::validateIds($ids))->toThrow(function (\InvalidArgumentException $error): void {
            expect($error->getMessage())->toBe('Invalid graph template selection.');
        }, message: 'A malformed selection was accepted: ' . json_encode($ids));
    }
    foreach ([[1 => 'abc'], [1 => 5], [1 => strtoupper(HASH)]] as $revisions) {
        expectedRefusal(static fn() => new GraphTemplateSelection($revisions), 'Invalid graph template selection.');
    }
    expect(max(GraphTemplateSelection::validateIds([16777215])))->toBe(16777215);
});

function expectedRefusal(callable $build, string $message): void
{
    expect(fn() => $build())->toThrow(function (\InvalidArgumentException $error) use (&$message): void {
        expect($error->getMessage())->toBe($message);
    }, message: 'A malformed selection was accepted.');
}

test('the selection revision covers the template and the graphs that use it', function (): void {
    $row = ['id' => '1', 'name' => 'Traffic', 'multiple' => '', 'test_source' => ''];
    $revision = GraphTemplateSelection::revision($row, 2);
    expect($revision)->toMatch('/\A[a-f0-9]{64}\z/')
        ->and(GraphTemplateSelection::revision(['id' => 1] + $row + ['hash' => 'x'], 2))->toBe($revision)
        ->and(GraphTemplateSelection::revision($row, 3))->not->toBe($revision)
        ->and(GraphTemplateSelection::revision(['name' => 'Other'] + $row, 2))->not->toBe($revision);
});

test('a duplicate name is the legacy substitution within the column', function (): void {
    expect(GraphTemplateSelection::duplicateName(GraphTemplateSelection::TITLE_FORMAT, 'Traffic'))->toBe('Traffic (1)')
        ->and(GraphTemplateSelection::duplicateName(' Copy of <template_title> ', 'Traffic'))->toBe('Copy of Traffic')
        ->and(GraphTemplateSelection::duplicateName('Fixed', 'Traffic'))->toBe('Fixed');
    foreach ([['', 'Enter a value.'], ["a\nb", 'Enter single-line text.'], ["a\xff", 'Enter single-line text.'], [str_repeat('x', 256), 'Enter single-line text.'], [str_repeat('x', 200) . '<template_title>', 'Each new name may have at most %count% characters.']] as [$format, $message]) {
        expect(fn() => GraphTemplateSelection::duplicateName($format, str_repeat('n', 100)))->toThrow(function (GraphTemplateRejected $error) use (&$message): void {
            expect([$error->field, $error->getMessage()])->toBe(['title_format', $message]);
        }, message: 'A format that makes no valid name was accepted.');
    }
});

test('a title format is trimmed one line text', function (): void {
    expect(GraphTemplateSelection::titleFormat(" \tCopy of <template_title> "))->toBe('Copy of <template_title>')
        ->and(GraphTemplateSelection::titleFormat('  '))->toBe('');
    foreach (["a\nb", "a\xff", str_repeat('x', 256)] as $format) {
        expectedRefusal(static fn() => GraphTemplateSelection::titleFormat($format), 'Enter single-line text.');
    }
});

test('the change settings form posts text that is read as whole numbers or refused on its field', function (): void {
    expect(GraphTemplateResize::fromForm('800', '250', '1')->toArray())->toBe(['width' => 800, 'height' => 250, 'image_format' => 1])
        ->and(GraphTemplateResize::fromForm('1', '1', '0')->imageFormat)->toBe(0);
    foreach ([['', '1', '1', 'graph_width'], ['1', '1.5', '1', 'graph_height'], ['1', '1', '1e1', 'image_format_id'], ['01', '1', '1', 'graph_width'], ['1', '-1', '1', 'graph_height'], ['99999999999', '1', '1', 'graph_width'],
        ['0', '1', '1', 'graph_width'], ['8388608', '1', '1', 'graph_width'], ['1', '1', '256', 'image_format_id'], ['1', '1', ' 1', 'image_format_id']] as [$width, $height, $format, $field]) {
        expect(fn() => GraphTemplateResize::fromForm($width, $height, $format))->toThrow(function (GraphTemplateRejected $error) use (&$field, &$width, &$height, &$format): void {
            expect($error->field)->toBe($field, $width . '/' . $height . '/' . $format);
        }, message: 'A value that is not a whole number in range was accepted.');
    }
});

test('a resize holds a size and format the columns store', function (): void {
    $resize = GraphTemplateResize::fromArray(['width' => 640, 'height' => 200, 'image_format' => 3]);
    expect($resize->toArray())->toBe(['width' => 640, 'height' => 200, 'image_format' => 3])
        ->and((new GraphTemplateResize(1, 8388607, 0))->width)->toBe(1);
    foreach ([[0, 1, 1, 'graph_width'], [1, 8388608, 1, 'graph_height'], [1, 1, -1, 'image_format_id'], [1, 1, 256, 'image_format_id']] as [$width, $height, $format, $field]) {
        try {
            new GraphTemplateResize($width, $height, $format);
            $this->fail('A size the columns cannot store was accepted.');
        } catch (GraphTemplateRejected $error) {
            expect($error->field)->toBe($field);
        }
    }
    foreach ([[], ['width' => 1, 'height' => 1], ['width' => '1', 'height' => 1, 'image_format' => 1], ['width' => 1, 'height' => 1, 'image_format' => 1, 'x' => 1]] as $data) {
        expect(fn() => GraphTemplateResize::fromArray($data))->toThrow(function (GraphTemplateRejected $error): void {
            expect([$error->getMessage(), $error->field])->toBe(['Invalid command.', null]);
        }, message: 'A malformed resize was accepted.');
    }
});
