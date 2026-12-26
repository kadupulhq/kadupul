<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\GraphSelection;

use Kadupul\Graphing\Domain\GraphSelection;

dataset('accepted', function (): iterable {
    yield 'all' => ['all', null];
    yield 'ALL in any case' => ['ALL', null];
    yield 'device 0' => ['0', [0]];
    yield 'one device' => ['12', [12]];
    yield 'a list' => ['3,1,2', [3, 1, 2]];
    yield 'the largest id' => ['4294967295', [4294967295]];
});

test('it parses what reapply names accepted', function (string $hosts, ?array $ids): void {
    $selection = GraphSelection::parse($hosts, 'cpu');

    expect($selection)->not->toBeNull()
        ->and($selection->hostIds)->toBe($ids)
        ->and($selection->filter)->toBe('cpu');
})->with('accepted');

dataset('refused', function (): iterable {
    yield 'empty' => [''];
    yield 'zero in a list' => ['0,1'];
    yield 'negative' => ['-1'];
    yield 'decimal' => ['1.5'];
    yield 'exponent' => ['1e3'];
    yield 'padded' => [' 1'];
    yield 'trailing comma' => ['1,'];
    yield 'past the column' => ['4294967296'];
    yield 'text' => ['all,1'];
});

test('it refuses everything else', function (string $hosts): void {
    expect(GraphSelection::parse($hosts))->toBeNull();
})->with('refused');
