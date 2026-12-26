<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\ListQuery;

use Kadupul\Graphing\Infrastructure\Symfony\LegacyListParams;
use Kadupul\Graphing\Infrastructure\Symfony\ListQuery;

// The regular expression a graphing list reads from its address, or from an old link to it.

dataset('patterns', function (): iterable {
    yield 'no search' => ['', true];
    yield 'special characters' => ['^(eth|ge-)[0-9]+/\d{1,2}.*?$', true];
    yield 'fifty bytes' => [str_repeat('a', 50), true];
    yield 'fifty bytes of two-byte characters' => [str_repeat('é', 25), true];
    // The worker compiles the expression, so this page does not judge it.
    yield 'not an expression' => ['[unterminated', true];
    yield 'one byte too long' => [str_repeat('a', 51), false];
    yield 'too long in bytes only' => [str_repeat('é', 26), false];
    yield 'long nested repeats' => [str_repeat('(a+)+', 50) . '$', false];
    yield 'semicolon' => ['a;b', false];
    yield 'NUL byte' => ["a\0b", false];
    yield 'invalid UTF-8' => ["\xff", false];
    yield 'array' => [['a'], false];
    yield 'missing' => [null, false];
});

test('a list takes a short expression as it was typed', function (mixed $raw, bool $taken): void {
    expect(ListQuery::pattern($raw))->toBe($taken ? $raw : null);
})->with('patterns');

test('an old link carries only an expression the list takes', function (mixed $raw, bool $taken): void {
    expect(LegacyListParams::pattern(['rfilter' => $raw], 'rfilter'))->toBe($taken && $raw !== '' ? ['rfilter' => $raw] : []);
})->with('patterns');
