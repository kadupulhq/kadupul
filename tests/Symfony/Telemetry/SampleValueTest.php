<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\Telemetry\SampleValue;

use Kadupul\Telemetry\Contract\AbsoluteValue;
use Kadupul\Telemetry\Contract\CounterValue;
use Kadupul\Telemetry\Contract\DeriveValue;
use Kadupul\Telemetry\Contract\GaugeValue;
use Kadupul\Telemetry\Contract\InvalidTelemetryValue;
use Kadupul\Telemetry\Contract\SampleValue;
use Kadupul\Telemetry\Contract\UnknownValue;

test('exact values beyond float precision round trip unchanged', function (): void {
    // 2^53 + 1 is the first integer a float cannot hold; 2^63 and 2^64 - 1 bound the 64-bit ranges.
    expect(CounterValue::fromString('9007199254740993')->toWire())->toBe('9007199254740993')
        ->and(CounterValue::fromString('18446744073709551615')->toWire())->toBe('18446744073709551615')
        ->and(AbsoluteValue::fromString('9223372036854775808')->toWire())->toBe('9223372036854775808')
        ->and(AbsoluteValue::fromString('18446744073709551615')->toWire())->toBe('18446744073709551615')
        ->and(DeriveValue::fromString('9007199254740993')->toWire())->toBe('9007199254740993')
        ->and(DeriveValue::fromString('9223372036854775807')->toWire())->toBe('9223372036854775807')
        ->and(DeriveValue::fromString('-9223372036854775808')->toWire())->toBe('-9223372036854775808')
        ->and(GaugeValue::fromString('9223372036854775809.123456789')->toWire())->toBe('9223372036854775809.123456789');
    expect(GaugeValue::fromString('-9007199254740993.000000000001')->toWire())->toBe('-9007199254740993.000000000001');
});

test('unknown renders as u and never zero', function (): void {
    expect(UnknownValue::instance()->toWire())->toBe('U')
        ->and(UnknownValue::instance()->toWire())->not->toBe('0');
});

test('every value type is a sample value', function (): void {
    expect(CounterValue::fromInt(1))->toBeInstanceOf(SampleValue::class)
        ->and(AbsoluteValue::fromInt(1))->toBeInstanceOf(SampleValue::class)
        ->and(DeriveValue::fromInt(-1))->toBeInstanceOf(SampleValue::class)
        ->and(GaugeValue::fromString('1.5'))->toBeInstanceOf(SampleValue::class)
        ->and(UnknownValue::instance())->toBeInstanceOf(SampleValue::class);
});

dataset('invalid values', function (): iterable {
    yield 'counter negative' => [CounterValue::class, '-1'];
    yield 'counter 2^64' => [CounterValue::class, '18446744073709551616'];
    yield 'absolute negative' => [AbsoluteValue::class, '-1'];
    yield 'absolute 2^64' => [AbsoluteValue::class, '18446744073709551616'];
    yield 'absolute fraction' => [AbsoluteValue::class, '1.5'];
    yield 'derive 2^63' => [DeriveValue::class, '9223372036854775808'];
    yield 'derive below min' => [DeriveValue::class, '-9223372036854775809'];
    yield 'derive fraction' => [DeriveValue::class, '1.5'];
    yield 'derive plus sign' => [DeriveValue::class, '+1'];
    yield 'derive trailing newline' => [DeriveValue::class, "1\n"];
    yield 'gauge empty' => [GaugeValue::class, ''];
    yield 'gauge U' => [GaugeValue::class, 'U'];
    yield 'gauge NaN' => [GaugeValue::class, 'NaN'];
    yield 'gauge infinity' => [GaugeValue::class, 'INF'];
    yield 'gauge exponent' => [GaugeValue::class, '1e5'];
    yield 'gauge hex' => [GaugeValue::class, '0x10'];
    yield 'gauge plus sign' => [GaugeValue::class, '+1.5'];
    yield 'gauge bare dot' => [GaugeValue::class, '.'];
    yield 'gauge trailing dot' => [GaugeValue::class, '1.'];
    yield 'gauge double dot' => [GaugeValue::class, '1.2.3'];
    yield 'gauge space' => [GaugeValue::class, '1 '];
    yield 'gauge trailing newline' => [GaugeValue::class, "1.5\n"];
    yield 'gauge colon (rrd update separator)' => [GaugeValue::class, '1:2'];
    yield 'gauge too long' => [GaugeValue::class, str_repeat('1', 65)];
});

test('invalid grammar is rejected', function (string $class, string $text): void {
    $this->expectException(InvalidTelemetryValue::class);

    $class::fromString($text);
})->with('invalid values');

test('gauge accepts negatives and fractions at the length bound', function (): void {
    expect(GaugeValue::fromString('-0.5')->toWire())->toBe('-0.5')
        ->and(GaugeValue::fromString('0.000')->toWire())->toBe('0.000');
    $boundary = str_repeat('1', 64);
    expect(GaugeValue::fromString($boundary)->toWire())->toBe($boundary);
});

test('from int covers the signed and unsigned ranges', function (): void {
    expect(DeriveValue::fromInt(PHP_INT_MIN)->toWire())->toBe((string) PHP_INT_MIN)
        ->and(AbsoluteValue::fromInt(PHP_INT_MAX)->toWire())->toBe((string) PHP_INT_MAX);
    $this->expectException(InvalidTelemetryValue::class);
    AbsoluteValue::fromInt(-1);
});
