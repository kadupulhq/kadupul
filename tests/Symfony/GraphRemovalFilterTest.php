<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\GraphRemovalFilter;

use Kadupul\Graphing\Domain\GraphRemovalFilter;

dataset('ids', function (): iterable {
    yield 'plain' => ['12', 12];
    yield 'exponent as is_numeric reads it' => ['1e2', 100];
    yield 'decimal truncates' => ['1.5', 1];
    yield 'zero' => ['0', null];
    yield 'negative' => ['-3', null];
    yield 'words' => ['abc', null];
    yield 'empty, what a bare --host-id gave' => ['', null];
    yield 'trailing text' => ['5x', null];
});

test('an id is what is numeric and above zero', function (string $value, ?int $expected): void {
    expect(GraphRemovalFilter::id($value))->toBe($expected);
})->with('ids');

dataset('patterns', function (): iterable {
    yield 'plain' => ['^Core', '^Core'];
    yield 'alternation, braces and NUL are dropped as db_qstr_rlike dropped them' => ["a|b{2}\0c", 'ab2c'];
    yield 'exactly 50 bytes' => [str_repeat('a', 50), str_repeat('a', 50)];
    yield 'over 50 bytes' => [str_repeat('a', 51), null];
    yield 'semicolon' => ['a;b', null];
    yield 'empty matches every title' => ['', null];
    yield 'only characters that are dropped' => ['||', null];
});

test('a pattern is cleaned and refused when it would match everything or break the limits', function (string $value, ?string $expected): void {
    expect(GraphRemovalFilter::pattern($value))->toBe($expected);
})->with('patterns');

test('no selector matches everything unless a selector is given', function (): void {
    expect((new GraphRemovalFilter([], [], [], [], false))->matchesEverything())->toBeTrue()
        ->and((new GraphRemovalFilter([1], [], [], ['a'], true))->matchesEverything())->toBeTrue()
        ->and((new GraphRemovalFilter([], [], [4], [], false))->matchesEverything())->toBeFalse()
        ->and((new GraphRemovalFilter([], [], [], ['a'], false))->matchesEverything())->toBeFalse();
});
