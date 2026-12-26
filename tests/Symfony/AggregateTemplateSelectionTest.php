<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\AggregateTemplateSelection;

use Kadupul\Graphing\Domain\AggregateTemplateSelection;

const HASH = 'cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc';

test('a selection is ascending and keeps each revision', function (): void {
    $selection = new AggregateTemplateSelection([9 => HASH, '3' => str_repeat('d', 64)]);
    expect($selection->ids())->toBe([3, 9])
        ->and($selection->revisions)->toBe([3 => str_repeat('d', 64), 9 => HASH])
        ->and(AggregateTemplateSelection::validateIds(['12', 3, '9']))->toBe([3, 9, 12])
        ->and(AggregateTemplateSelection::validateIds(range(1, 100)))->toHaveCount(100)
        ->and(AggregateTemplateSelection::validateIds(['4294967295']))->toBe([4294967295]);
});

test('a selection outside the contract is refused', function (array $revisions, string $message): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage($message);
    new AggregateTemplateSelection($revisions);
})->with('refused selections');

dataset('refused selections', function (): iterable {
    yield 'empty' => [[], 'Select between 1 and 100 aggregate templates.'];
    yield 'too many' => [array_fill_keys(range(1, 101), HASH), 'Select between 1 and 100 aggregate templates.'];
    yield 'id zero' => [[0 => HASH], 'Invalid aggregate template selection.'];
    yield 'id beyond the column' => [[4294967296 => HASH], 'Invalid aggregate template selection.'];
    yield 'id not a number' => [['x' => HASH], 'Invalid aggregate template selection.'];
    yield 'revision not a hash' => [[3 => 'stale'], 'Invalid aggregate template selection.'];
    yield 'revision not text' => [[3 => 7], 'Invalid aggregate template selection.'];
    yield 'revision in capitals' => [[3 => strtoupper(HASH)], 'Invalid aggregate template selection.'];
});

test('repeated or malformed ids are refused', function (): void {
    foreach ([[1, 1], [1.5], ['01'], [[1]], ['a' => 1]] as $ids) {
        expect(fn() => AggregateTemplateSelection::validateIds($ids))->toThrow(\InvalidArgumentException::class, message: 'The ids were accepted: ' . json_encode($ids));
    }
});

test('the revision covers every template column and the graph count', function (): void {
    $row = ['id' => '3', 'name' => 'Edge', 'graph_template_id' => '1', 'gprint_prefix' => '', 'gprint_format' => '', 'graph_type' => '0', 'total' => '0', 'total_type' => '0', 'total_prefix' => '', 'order_type' => '0', 'user_id' => '1'];
    $revision = AggregateTemplateSelection::revision($row, 2);
    expect(preg_match('/\A[a-f0-9]{64}\z/D', $revision))->toBe(1)
        ->and(AggregateTemplateSelection::revision($row, 2))->toBe($revision)
        ->and(AggregateTemplateSelection::revision($row, 3))->not->toBe($revision);
    foreach (AggregateTemplateSelection::REVISION_COLUMNS as $column) {
        expect(AggregateTemplateSelection::revision([$column => 'changed'] + $row, 2))->not->toBe($revision, $column);
    }
    // A column that is not text or a number counts as absent.
    expect(AggregateTemplateSelection::revision(['name' => ['x']] + $row, 2))->not->toBe($revision);
    // The created timestamp is not part of the revision.
    expect(AggregateTemplateSelection::revision($row + ['created' => 'x'], 2))->toBe($revision);
});
