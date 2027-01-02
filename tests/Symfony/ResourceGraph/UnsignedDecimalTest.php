<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\ResourceGraph\UnsignedDecimals;

use Kadupul\ResourceGraph\Domain\UnsignedDecimal;

// common.proto: uint64 is exact. The PHP runtime returns values above 2^63-1
// as negative integers with the same 64 bits; application code sees a string.

test('a wire integer is its unsigned decimal', function (int|string $raw, string $decimal): void {
    expect(UnsignedDecimal::fromWire($raw))->toBe($decimal);
})->with([
    'zero' => [0, '0'],
    'zero as text' => ['0', '0'],
    '2^53+1' => [9_007_199_254_740_993, '9007199254740993'],
    '2^63-1' => [PHP_INT_MAX, '9223372036854775807'],
    '2^63 as the runtime returns it' => [PHP_INT_MIN, '9223372036854775808'],
    '2^63 as text' => ['9223372036854775808', '9223372036854775808'],
    '2^64-1 as the runtime returns it' => [-1, '18446744073709551615'],
    '2^64-1 as text' => ['18446744073709551615', '18446744073709551615'],
    'leading zeros' => ['000042', '42'],
    'negative zero' => ['-0', '0'],
]);

test('a number outside 64 bits is refused', function (string $raw): void {
    expect(fn() => UnsignedDecimal::fromWire($raw))->toThrow(\RangeException::class);
})->with([
    '2^64' => ['18446744073709551616'],
    'far above' => ['340282366920938463463374607431768211456'],
    'below -2^64' => ['-18446744073709551617'],
]);

test('text that is not a number is refused', function (string $raw): void {
    expect(fn() => UnsignedDecimal::fromWire($raw))->toThrow(\ValueError::class);
})->with([
    'empty' => [''],
    'blank' => [' '],
    'plus sign' => ['+1'],
    'fraction' => ['1.0'],
    'exponent' => ['1e3'],
    'hexadecimal' => ['0x10'],
    'word' => ['many'],
]);
