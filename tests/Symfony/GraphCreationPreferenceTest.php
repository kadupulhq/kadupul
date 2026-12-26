<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\GraphCreationPreference;

use Kadupul\Graphing\Domain\GraphCreationPreference;

dataset('filters', function (): iterable {
    yield 'offered rows' => [30, 5, true];
    yield 'the page size of the installation, which the worker knows' => [-1, 5, true];
    yield 'every type' => [30, -2, true];
    yield 'the highest query' => [30, 16777215, true];
    yield 'rows that are not offered' => [31, 5, false];
    yield 'no rows' => [0, 5, false];
    yield 'no type' => [30, 0, false];
    yield 'a type below the choices' => [30, -3, false];
    yield 'a query beyond the column' => [30, 16777216, false];
});

test('the filters are saved together or not at all', function (int $rows, int $type, bool $saved): void {
    $preference = GraphCreationPreference::filters($rows, $type, [10, 30]);
    expect($preference === null ? null : [$preference->settings, $preference->query, $preference->item])->toBe($saved ? [['num_rows_table' => $rows, 'graph_type' => $type], $type, null] : null);
})->with('filters');

test('a query remembers its graph type', function (): void {
    $preference = GraphCreationPreference::query(16777215, 16777215);
    expect([$preference?->settings, $preference?->query, $preference?->item])->toBe([['default_sgg_16777215' => 16777215], 16777215, 16777215]);
    foreach ([[0, 1], [16777216, 1], [1, 0], [1, 16777216]] as [$query, $item]) {
        expect(GraphCreationPreference::query($query, $item))->toBeNull("$query, $item");
    }
});
