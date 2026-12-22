<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Graphing\Infrastructure\Symfony\LegacyListParams;
use Kadupul\Graphing\Infrastructure\Symfony\ListQuery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The regular expression a graphing list reads from its address, or from an old link to it. */
final class ListQueryTest extends TestCase
{
    /** @return iterable<string, array{mixed, bool}> the value and whether the list takes it */
    public static function patterns(): iterable
    {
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
    }

    #[DataProvider('patterns')]
    public function testAListTakesAShortExpressionAsItWasTyped(mixed $raw, bool $taken): void
    {
        self::assertSame($taken ? $raw : null, ListQuery::pattern($raw));
    }

    #[DataProvider('patterns')]
    public function testAnOldLinkCarriesOnlyAnExpressionTheListTakes(mixed $raw, bool $taken): void
    {
        self::assertSame($taken && $raw !== '' ? ['rfilter' => $raw] : [], LegacyListParams::pattern(['rfilter' => $raw], 'rfilter'));
    }
}
