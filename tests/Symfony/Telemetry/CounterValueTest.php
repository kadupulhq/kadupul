<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\Telemetry\CounterValue;

use Kadupul\Telemetry\Contract\CounterValue;
use Kadupul\Telemetry\Contract\CounterWidth;
use Kadupul\Telemetry\Contract\InvalidTelemetryValue;

test('maximum unsigned 64 bit value round trips without float conversion', function (): void {
    $value = CounterValue::fromString('18446744073709551615');

    expect($value->toString())->toBe('18446744073709551615');
});

test('value above php int max keeps every digit', function (): void {
    // PHP_INT_MAX + 1, the first value an int cannot hold.
    $text = '9223372036854775808';

    expect(CounterValue::fromString($text)->toString())->toBe($text);
});

test('leading zeros are canonicalised', function (): void {
    expect(CounterValue::fromString('007')->toString())->toBe('7')
        ->and(CounterValue::fromString('007')->equals(CounterValue::fromInt(7)))->toBeTrue();
});

test('invalid text is rejected', function (string $text): void {
    $this->expectException(InvalidTelemetryValue::class);

    CounterValue::fromString($text);
})->with('invalid values');

dataset('invalid values', function (): iterable {
    yield 'negative' => ['-1'];
    yield 'empty' => [''];
    yield 'decimal' => ['1.5'];
    yield 'exponent' => ['1e3'];
    yield 'hex' => ['0x10'];
    yield 'padded' => [' 1'];
    yield 'trailing newline' => ["1\n"];
    yield 'one above maximum' => ['18446744073709551616'];
    yield 'far above maximum' => [str_repeat('9', 40)];
});

test('negative integer is rejected', function (): void {
    $this->expectException(InvalidTelemetryValue::class);

    CounterValue::fromInt(-1);
});

test('minus returns exact difference', function (): void {
    $difference = CounterValue::fromString('18446744073709551615')->minus(CounterValue::fromString('18446744073709551614'));

    expect($difference->toString())->toBe('1');
});

test('minus rejects a negative result', function (): void {
    $this->expectException(InvalidTelemetryValue::class);

    CounterValue::fromInt(1)->minus(CounterValue::fromInt(2));
});

test('compare orders by magnitude not by string', function (): void {
    expect(CounterValue::fromInt(9)->compare(CounterValue::fromInt(10)))->toBeLessThan(0)
        ->and(CounterValue::fromInt(5)->compare(CounterValue::fromInt(5)))->toBe(0);
});

test('wrapped delta across a 32 bit rollover', function (): void {
    $delta = CounterValue::fromString('5')->wrappedDelta(CounterValue::fromString('4294967290'), CounterWidth::Bits32);

    expect($delta->toString())->toBe('11');
});

test('wrapped delta across a 64 bit rollover', function (): void {
    $delta = CounterValue::fromInt(2)->wrappedDelta(CounterValue::fromString('18446744073709551614'), CounterWidth::Bits64);

    expect($delta->toString())->toBe('4');
});

test('fits width', function (): void {
    expect(CounterValue::fromString('4294967295')->fitsWidth(CounterWidth::Bits32))->toBeTrue()
        ->and(CounterValue::fromString('4294967296')->fitsWidth(CounterWidth::Bits32))->toBeFalse()
        ->and(CounterValue::fromString('4294967296')->fitsWidth(CounterWidth::Bits64))->toBeTrue();
});
