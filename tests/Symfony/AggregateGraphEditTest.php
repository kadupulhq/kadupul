<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\AggregateGraphEdit;

use Kadupul\Graphing\Domain\AggregateGraphEdit;
use Kadupul\Graphing\Domain\AggregateTemplateRejected;

/** @return array<string, mixed> */
function data(): array
{
    return ['title_format' => ' Total ', 'template_propagation' => false, 'graph_template_id' => 5, 'aggregate_template_id' => 0, 'gprint_prefix' => 'In ', 'gprint_format' => true, 'graph_type' => 4, 'total' => 2,
        'total_type' => 1, 'total_prefix' => 'Sum', 'order_type' => 1, 'parameters' => ['height' => ['override' => true, 'value' => '99'], 'width' => ['override' => false]],
        'items' => [11 => ['color_template' => 4, 'skip' => false, 'total' => true]]];
}

test('an edit trims its title only and round trips through the payload', function (): void {
    $edit = AggregateGraphEdit::fromArray(data());
    expect($edit->toArray())->toBe(array_replace(data(), ['title_format' => 'Total']))
        ->and(AggregateGraphEdit::fromArray($edit->toArray()))->toEqual($edit);
    $longest = ['title_format' => str_repeat('é', 128), 'gprint_prefix' => str_repeat('é', 64), 'total_prefix' => str_repeat('é', 64), 'graph_template_id' => 4294967295, 'aggregate_template_id' => 4294967295];
    expect(AggregateGraphEdit::fromArray($longest + data())->toArray())->toBe(array_replace(data(), $longest));
});

dataset('refused edits', function (): iterable {
    yield 'a blank title' => [['title_format' => ' '], 'Enter a value.', 'title_format'];
    yield 'a title beyond the column' => [['title_format' => str_repeat('é', 129)], 'Enter at most %count% characters.', 'title_format', ['%count%' => '128']];
    yield 'a prefix beyond the column' => [['total_prefix' => str_repeat('é', 65)], 'Enter at most %count% characters.', 'total_prefix', ['%count%' => '64']];
    yield 'a graph template beyond the column' => [['graph_template_id' => 4294967296], 'Invalid command.', null];
    yield 'a negative aggregate template' => [['aggregate_template_id' => -1], 'Invalid command.', null];
    yield 'a choice that is none' => [['total' => -1], 'Choose one of the offered values.', 'total'];
    yield 'a parameter outside its grammar' => [['parameters' => ['Height' => ['override' => false]]], 'Invalid command.', null];
    foreach (['title_format', 'gprint_prefix', 'total_prefix'] as $field) {
        yield "$field of another type" => [[$field => 5], 'Enter single-line text.', $field];
    }
    foreach (['graph_template_id', 'aggregate_template_id', 'graph_type', 'total', 'total_type', 'order_type'] as $field) {
        yield "$field as text" => [[$field => '1'], 'Choose one of the offered values.', $field];
    }
    foreach (['template_propagation' => 1, 'gprint_format' => 'on', 'parameters' => null, 'items' => 'x'] as $field => $value) {
        yield "$field of another type" => [[$field => $value], 'Invalid command.', null];
    }
});

test('an edit the worker cannot store is refused at its field', function (array $change, string $message, ?string $field, array $parameters = []): void {
    expect(fn() => AggregateGraphEdit::fromArray($change + data()))->toThrow(function (AggregateTemplateRejected $error) use (&$message, &$field, &$parameters): void {
        expect([$error->getMessage(), $error->field, $error->parameters])->toBe([$message, $field, $parameters]);
    }, message: 'The edit was accepted.');
})->with('refused edits');

test('a revision reads columns by name and items in order', function (): void {
    $aggregate = ['id' => '9', 'title_format' => 'Total'];
    $graph = ['local_graph_id' => 7, 'height' => null];
    $items = [['id' => 11, 'skip' => ''], ['id' => 12, 'skip' => 'on']];
    $revision = AggregateGraphEdit::revision($aggregate, $graph, $items);
    expect($revision)->toMatch('/\A[a-f0-9]{64}\z/D');
    // The driver may answer with numbers as text and columns in another order.
    expect(AggregateGraphEdit::revision(array_reverse($aggregate, true), ['height' => '', 'local_graph_id' => '7'], [['skip' => '', 'id' => '11'], $items[1]]))->toBe($revision)
        ->and(AggregateGraphEdit::revision($aggregate, $graph, array_reverse($items)))->not->toBe($revision)
        ->and(AggregateGraphEdit::revision(['title_format' => 'Other'] + $aggregate, $graph, $items))->not->toBe($revision)
        ->and(AggregateGraphEdit::revision($aggregate, ['height' => 1] + $graph, $items))->not->toBe($revision);
});
