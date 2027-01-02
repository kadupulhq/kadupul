<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\ResourceGraph\Times;

use Kadupul\ResourceGraph\Domain\GraphTime;

// common.proto: integer nanoseconds since the Unix epoch in UTC, zero means
// not set. docs/graph/api.md: times are RFC 3339.

test('a wire time and its RFC 3339 form are the same instant', function (int $nanos, string $text): void {
    expect(GraphTime::format($nanos))->toBe($text)
        ->and(GraphTime::parse($text))->toBe($nanos);
})->with([
    'one nanosecond after the epoch' => [1, '1970-01-01T00:00:00.000000001Z'],
    'one second after the epoch' => [1_000_000_000, '1970-01-01T00:00:01Z'],
    'leap day' => [1_709_208_000_000_000_000, '2024-02-29T12:00:00Z'],
    'every nanosecond digit' => [1_798_761_600_123_456_789, '2027-01-01T00:00:00.123456789Z'],
    'last nanosecond of a second' => [1_798_761_600_999_999_999, '2027-01-01T00:00:00.999999999Z'],
    'last nanosecond of 2261' => [9_214_646_399_999_999_999, '2261-12-31T23:59:59.999999999Z'],
]);

test('zero is not a time', function (): void {
    expect(GraphTime::format(0))->toBeNull()
        ->and(GraphTime::parse('1970-01-01T00:00:00Z'))->toBeNull()
        ->and(GraphTime::parse('1970-01-01T01:00:00+01:00'))->toBeNull();
});

test('the largest signed 64-bit wire time is rendered exactly', function (): void {
    expect(GraphTime::format(PHP_INT_MAX))->toBe('2262-04-11T23:47:16.854775807Z');
});

test('a time before the epoch keeps its nanoseconds', function (): void {
    expect(GraphTime::format(-1))->toBe('1969-12-31T23:59:59.999999999Z')
        ->and(GraphTime::format(-1_000_000_000))->toBe('1969-12-31T23:59:59Z');
});

test('another spelling of an instant is read as that instant', function (string $text): void {
    expect(GraphTime::parse($text))->toBe(1_798_761_600_000_000_000);
})->with([
    'lower case separators' => ['2027-01-01t00:00:00z'],
    'zero offset' => ['2027-01-01T00:00:00+00:00'],
    'east of UTC' => ['2027-01-01T05:30:00+05:30'],
    'west of UTC, previous day' => ['2026-12-31T16:00:00-08:00'],
    'trailing fraction zeros' => ['2027-01-01T00:00:00.000000000Z'],
]);

test('later times parse to larger numbers', function (): void {
    $parsed = array_map(GraphTime::parse(...), [
        '1970-01-01T00:00:00.000000001Z',
        '2026-12-31T23:59:59.999999999Z',
        '2027-01-01T00:00:00Z',
        '2027-01-01T00:00:00.000000001Z',
        '2027-01-01T00:00:00.1Z',
        '2027-01-01T01:00:00Z',
    ]);
    $ordered = $parsed;
    sort($ordered);

    expect($parsed)->toBe($ordered)->and(array_unique($parsed))->toHaveCount(6);
});

test('text that is not an RFC 3339 time after the epoch is refused', function (string $text): void {
    expect(GraphTime::parse($text))->toBeNull();
})->with([
    'empty' => [''],
    'date only' => ['2027-01-01'],
    'no zone' => ['2027-01-01T00:00:00'],
    'space separator' => ['2027-01-01 00:00:00Z'],
    'empty fraction' => ['2027-01-01T00:00:00.Z'],
    'finer than a nanosecond' => ['2027-01-01T00:00:00.0000000001Z'],
    'offset without colon' => ['2027-01-01T00:00:00+0100'],
    'offset hour 24' => ['2027-01-01T00:00:00+24:00'],
    'offset minute 60' => ['2027-01-01T00:00:00+00:60'],
    'month 13' => ['2027-13-01T00:00:00Z'],
    'day 0' => ['2027-01-00T00:00:00Z'],
    'February 29 in a common year' => ['2027-02-29T00:00:00Z'],
    'hour 24' => ['2027-01-01T24:00:00Z'],
    'minute 60' => ['2027-01-01T00:60:00Z'],
    'second 61' => ['2027-01-01T00:00:61Z'],
    'before the epoch' => ['1969-12-31T23:59:59.999999999Z'],
    'before the epoch after the offset' => ['1970-01-01T00:00:00+00:01'],
    'past the wire range' => ['2262-04-12T00:00:00Z'],
    'year 9999' => ['9999-12-31T23:59:59Z'],
    'leading space' => [' 2027-01-01T00:00:00Z'],
    'trailing newline' => ["2027-01-01T00:00:00Z\n"],
    'a number' => ['1798761600'],
]);
