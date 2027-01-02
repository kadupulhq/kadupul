<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\ResourceGraph\UnsignedDecimals;

use Kadupul\ResourceGraph\Domain\UnsignedDecimal;

// common.proto: uint64 is exact. The protobuf runtime in include/vendor returns
// a signed integer on 64-bit PHP, so values from 2^63 arrive negative with the
// same 64 bits; on 32-bit PHP it returns the signed value as a decimal string.
// Application code sees an unsigned decimal string.

test('a wire integer is its unsigned decimal', function (int|string $raw, string $decimal): void {
    expect(UnsignedDecimal::fromWire($raw))->toBe($decimal);
})->with([
    'zero' => [0, '0'],
    'zero as text' => ['0', '0'],
    '2^53+1' => [9_007_199_254_740_993, '9007199254740993'],
    '2^63-1' => [PHP_INT_MAX, '9223372036854775807'],
    '2^63 as the runtime returns it' => [PHP_INT_MIN, '9223372036854775808'],
    '2^63 as signed text' => ['-9223372036854775808', '9223372036854775808'],
    '2^63 as unsigned text' => ['9223372036854775808', '9223372036854775808'],
    '2^64-1 as the runtime returns it' => [-1, '18446744073709551615'],
    '2^64-1 as signed text' => ['-1', '18446744073709551615'],
    '2^64-1 as unsigned text' => ['18446744073709551615', '18446744073709551615'],
]);

// A signed or unsigned 64-bit value lies in [-2^63, 2^64-1].
test('a number outside 64 bits is refused', function (string $raw): void {
    expect(fn() => UnsignedDecimal::fromWire($raw))->toThrow(\RangeException::class);
})->with([
    '2^64' => ['18446744073709551616'],
    'twenty nines' => ['99999999999999999999'],
    'far above' => ['340282366920938463463374607431768211456'],
    '-2^63-1' => ['-9223372036854775809'],
    '-2^64' => ['-18446744073709551616'],
    'below -2^64' => ['-18446744073709551617'],
]);

test('text the runtime never produces is refused', function (string $raw): void {
    expect(fn() => UnsignedDecimal::fromWire($raw))->toThrow(\RangeException::class);
})->with([
    'empty' => [''],
    'blank' => [' '],
    'inner space' => ['1 2'],
    'leading space' => [' 12'],
    'trailing space' => ['12 '],
    'trailing newline' => ["12\n"],
    'inner tab' => ["1\t2"],
    'NUL byte' => ["12\0"],
    'digit separator' => ['1_000'],
    'thousands separator' => ['1,000'],
    'plus sign' => ['+1'],
    'minus alone' => ['-'],
    'doubled minus' => ['--1'],
    'negative zero' => ['-0'],
    'leading zero' => ['000042'],
    'fraction' => ['1.0'],
    'exponent' => ['1e3'],
    'hexadecimal' => ['0x10'],
    'non-ASCII digit' => ["\u{0661}"],
    'word' => ['many'],
]);
