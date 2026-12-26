<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\Graphing\RrdUpdateFormatter;

use Kadupul\Graphing\Application\Port\PlannedUpdate;
use Kadupul\Graphing\Application\Port\UpdateEntry;
use Kadupul\Graphing\Application\Port\UpdatePlan;
use Kadupul\Graphing\Infrastructure\Rrd\RrdUpdateFormatter;
use Kadupul\Monitoring\Contract\RrdDataSourceType;
use Kadupul\Telemetry\Contract\AbsoluteValue;
use Kadupul\Telemetry\Contract\CounterValue;
use Kadupul\Telemetry\Contract\DeriveValue;
use Kadupul\Telemetry\Contract\GaugeValue;
use Kadupul\Telemetry\Contract\RejectionReason;
use Kadupul\Telemetry\Contract\SampleValue;
use Kadupul\Telemetry\Contract\UnknownValue;
use Kadupul\Tests\Graphing\Fakes\FixedClock;
use Kadupul\Tests\Graphing\Fakes\RawSampleValue;
use Kadupul\Tests\Graphing\GraphingSamples;

const T = GraphingSamples::EPOCH;

beforeEach(function (): void {
    $this->formatter = new RrdUpdateFormatter(new FixedClock(GraphingSamples::at(T + 3600)), 300);
});

test('one gauge sample becomes a templated row of separate arguments', function (): void {
    $plan = format([entry(0, GaugeValue::fromString('-12.5'), T + 300, 'temp', RrdDataSourceType::Gauge)]);

    expect($plan->rejections)->toBe([])
        ->and($plan->updates)->toHaveCount(1)
        ->and($plan->updates[0]->command->verb)->toBe('update')
        ->and($plan->updates[0]->command->arguments)->toBe(['--template', 'temp', '1000000300:-12.5'])
        ->and($plan->updates[0]->positionsByTimestamp)->toBe([T + 300 => [0]]);
});

test('counters above2 to 53 stay exact and unknown is u never zero', function (): void {
    $plan = format([
        entry(0, CounterValue::fromString('18446744073709551615'), T + 300, 'traffic_in'),
        entry(1, UnknownValue::instance(), T + 600, 'traffic_in'),
        entry(2, AbsoluteValue::fromString('9007199254740993'), T + 300, 'events', RrdDataSourceType::Absolute),
    ]);

    expect($plan->rejections)->toBe([])
        ->and($plan->updates[0]->command->arguments)->toBe(['--template', 'events:traffic_in', '1000000300:9007199254740993:18446744073709551615'])
        ->and($plan->updates[1]->command->arguments)->toBe(['--template', 'traffic_in', '1000000600:U']);
});

test('samples for several data sources at one second share a row under a sorted template', function (): void {
    $plan = format([
        entry(0, CounterValue::fromInt(20), T + 300, 'traffic_out'),
        entry(1, CounterValue::fromInt(10), T + 300, 'traffic_in'),
        entry(2, CounterValue::fromInt(30), T + 600, 'traffic_in'),
        entry(3, CounterValue::fromInt(40), T + 600, 'traffic_out'),
    ]);

    expect($plan->updates)->toHaveCount(1)
        ->and($plan->updates[0]->command->arguments)->toBe(['--template', 'traffic_in:traffic_out', '1000000300:10:20', '1000000600:30:40'])
        ->and($plan->updates[0]->positionsByTimestamp)->toBe([T + 300 => [0, 1], T + 600 => [2, 3]]);
});

test('rows with different data source sets split into consecutive calls in time order', function (): void {
    // Calls run in sequence and RRDtool needs every call newer than the last,
    // so a template change starts a new call rather than regrouping by template.
    $plan = format([
        entry(0, CounterValue::fromInt(5), T + 900, 'traffic_in'),
        entry(1, CounterValue::fromInt(6), T + 900, 'traffic_out'),
        entry(2, CounterValue::fromInt(3), T + 600, 'traffic_in'),
        entry(3, CounterValue::fromInt(1), T + 300, 'traffic_in'),
        entry(4, CounterValue::fromInt(2), T + 300, 'traffic_out'),
    ]);

    expect($plan->rejections)->toBe([])
        ->and(array_map(static fn(PlannedUpdate $u): array => $u->command->arguments, $plan->updates))->toBe([
            ['--template', 'traffic_in:traffic_out', '1000000300:1:2'],
            ['--template', 'traffic_in', '1000000600:3'],
            ['--template', 'traffic_in:traffic_out', '1000000900:5:6'],
        ]);
});

test('out of order input is sorted so timestamps increase', function (): void {
    $plan = format([
        entry(0, CounterValue::fromInt(3), T + 900, 'traffic_in'),
        entry(1, CounterValue::fromInt(1), T + 300, 'traffic_in'),
        entry(2, CounterValue::fromInt(2), T + 600, 'traffic_in'),
    ]);

    expect($plan->updates[0]->command->arguments)->toBe(['--template', 'traffic_in', '1000000300:1', '1000000600:2', '1000000900:3']);
});

test('timestamps are truncated to seconds and a sub second collision is a duplicate', function (): void {
    $plan = format([
        entry(0, CounterValue::fromInt(1), T + 300, 'traffic_in', RrdDataSourceType::Counter, 250000),
        entry(1, CounterValue::fromInt(2), T + 300, 'traffic_in', RrdDataSourceType::Counter, 750000),
    ]);

    expect($plan->updates[0]->command->arguments)->toBe(['--template', 'traffic_in', '1000000300:1'])
        ->and(array_keys($plan->rejections))->toBe([1])
        ->and($plan->rejections[1]->reason)->toBe(RejectionReason::DuplicateSample)
        ->and($plan->rejections[1]->detail)->toContain('1000000300');
});

test('samples at or before the files last update are duplicates or out of order', function (): void {
    $plan = format([
        entry(0, CounterValue::fromInt(1), T + 300, 'traffic_in'),
        entry(1, CounterValue::fromInt(2), T + 600, 'traffic_in'),
        entry(2, CounterValue::fromInt(3), T + 900, 'traffic_in'),
    ], T + 600);

    expect($plan->rejections[0]->reason)->toBe(RejectionReason::OutOfOrder)
        ->and($plan->rejections[1]->reason)->toBe(RejectionReason::DuplicateSample)
        ->and($plan->updates[0]->command->arguments)->toBe(['--template', 'traffic_in', '1000000900:3']);
});

test('nothing to write yields no updates', function (): void {
    $plan = format([entry(0, CounterValue::fromInt(1), T + 300, 'traffic_in')], T + 300);

    expect($plan->updates)->toBe([])
        ->and($plan->rejections[0]->reason)->toBe(RejectionReason::DuplicateSample);
});

test('timestamps must be positive and not far in the future', function (): void {
    $now = T + 3600;
    $plan = format([
        entry(0, CounterValue::fromInt(1), 0, 'traffic_in'),
        entry(1, CounterValue::fromInt(2), $now + 301, 'traffic_in'),
        entry(2, CounterValue::fromInt(3), $now + 300, 'traffic_in'),
    ]);

    expect($plan->rejections[0]->reason)->toBe(RejectionReason::InvalidTimestamp)
        ->and($plan->rejections[1]->reason)->toBe(RejectionReason::InvalidTimestamp);
    \PHPUnit\Framework\Assert::assertArrayNotHasKey(2, $plan->rejections);
    expect($plan->updates[0]->command->arguments)->toBe(['--template', 'traffic_in', '1000003900:3']);
});

dataset('mismatched types', function (): iterable {
    yield 'gauge into counter' => [GaugeValue::fromString('1'), RrdDataSourceType::Counter];
    yield 'derive into counter' => [DeriveValue::fromInt(1), RrdDataSourceType::Counter];
    yield 'counter into gauge' => [CounterValue::fromInt(1), RrdDataSourceType::Gauge];
    yield 'counter into derive' => [CounterValue::fromInt(1), RrdDataSourceType::Derive];
    yield 'derive into absolute' => [DeriveValue::fromInt(1), RrdDataSourceType::Absolute];
    yield 'gauge into absolute' => [GaugeValue::fromString('1'), RrdDataSourceType::Absolute];
    yield 'absolute into gauge' => [AbsoluteValue::fromInt(1), RrdDataSourceType::Gauge];
});

test('a value of another data source family is a type mismatch', function (SampleValue $value, RrdDataSourceType $type): void {
    $plan = format([entry(0, $value, T + 300, 'field', $type)]);

    expect($plan->updates)->toBe([])
        ->and($plan->rejections[0]->reason)->toBe(RejectionReason::TypeMismatch);
})->with('mismatched types');

dataset('compatible types', function (): iterable {
    yield 'counter' => [CounterValue::fromInt(1), RrdDataSourceType::Counter];
    yield 'absolute into counter' => [AbsoluteValue::fromInt(1), RrdDataSourceType::Counter];
    yield 'absolute' => [AbsoluteValue::fromInt(1), RrdDataSourceType::Absolute];
    yield 'counter into absolute' => [CounterValue::fromInt(1), RrdDataSourceType::Absolute];
    yield 'negative derive' => [DeriveValue::fromString('-9223372036854775808'), RrdDataSourceType::Derive];
    yield 'gauge' => [GaugeValue::fromString('0.25'), RrdDataSourceType::Gauge];
    yield 'unknown counter' => [UnknownValue::instance(), RrdDataSourceType::Counter];
    yield 'unknown derive' => [UnknownValue::instance(), RrdDataSourceType::Derive];
    yield 'unknown gauge' => [UnknownValue::instance(), RrdDataSourceType::Gauge];
    yield 'unknown absolute' => [UnknownValue::instance(), RrdDataSourceType::Absolute];
});

test('compatible values are written', function (SampleValue $value, RrdDataSourceType $type): void {
    $plan = format([entry(0, $value, T + 300, 'field', $type)]);

    expect($plan->rejections)->toBe([])
        ->and($plan->updates[0]->command->arguments)->toBe(['--template', 'field', '1000000300:' . $value->toWire()]);
})->with('compatible types');

dataset('smuggled values', function (): iterable {
    yield 'field separator' => ['1:2', RrdDataSourceType::Gauge];
    yield 'space' => ['1 2', RrdDataSourceType::Gauge];
    yield 'newline' => ["1\n", RrdDataSourceType::Gauge];
    yield 'NUL' => ["1\0", RrdDataSourceType::Gauge];
    yield 'option' => ['--daemon', RrdDataSourceType::Gauge];
    yield 'empty' => ['', RrdDataSourceType::Gauge];
    yield 'exponent' => ['1e5', RrdDataSourceType::Gauge];
    yield 'float counter' => ['1.5', RrdDataSourceType::Counter];
    yield 'negative counter' => ['-1', RrdDataSourceType::Counter];
    yield 'counter beyond 2^64' => ['18446744073709551616', RrdDataSourceType::Counter];
    yield 'absolute beyond 2^64' => ['18446744073709551616', RrdDataSourceType::Absolute];
    yield 'derive beyond 2^63' => ['9223372036854775808', RrdDataSourceType::Derive];
    yield 'derive below -2^63' => ['-9223372036854775809', RrdDataSourceType::Derive];
    yield 'long gauge' => [str_repeat('9', 65), RrdDataSourceType::Gauge];
    yield 'lowercase unknown' => ['u', RrdDataSourceType::Gauge];
});

test('a value that is not valid update text is rejected', function (string $wire, RrdDataSourceType $type): void {
    $plan = format([entry(0, new RawSampleValue($wire), T + 300, 'field', $type)]);

    expect($plan->updates)->toBe([])
        ->and($plan->rejections[0]->reason)->toBe(RejectionReason::InvalidValue);
})->with('smuggled values');

dataset('invalid names', function (): iterable {
    yield 'empty' => [''];
    yield 'twenty characters' => [str_repeat('a', 20)];
    yield 'field separator' => ['in:out'];
    yield 'option' => ['-x'];
    yield 'space' => ['in out'];
    yield 'NUL' => ["in\0"];
});

test('a data source name rrdtool cannot hold is rejected', function (string $name): void {
    $plan = format([entry(0, CounterValue::fromInt(1), T + 300, $name)]);

    expect($plan->updates)->toBe([])
        ->and($plan->rejections[0]->reason)->toBe(RejectionReason::TargetMissing);
})->with('invalid names');

test('every position ends up in exactly one rejection or update', function (): void {
    $plan = format([
        entry(4, CounterValue::fromInt(1), T + 300, 'traffic_in'),
        entry(7, CounterValue::fromInt(2), T + 300, 'traffic_in'),
        entry(9, GaugeValue::fromString('1'), T + 300, 'traffic_out'),
        entry(11, CounterValue::fromInt(3), T + 600, 'traffic_out'),
    ]);

    $placed = array_keys($plan->rejections);
    foreach ($plan->updates as $update) {
        $placed = array_merge($placed, ...array_values($update->positionsByTimestamp));
    }
    sort($placed);
    expect($placed)->toBe([4, 7, 9, 11]);
});

/** @param list<UpdateEntry> $entries */
function format(array $entries, ?int $lastUpdate = null): UpdatePlan
{
    return test()->formatter->format($entries, $lastUpdate);
}

function entry(
    int $position,
    SampleValue $value,
    int $seconds,
    string $name,
    RrdDataSourceType $type = RrdDataSourceType::Counter,
    int $microseconds = 0
): UpdateEntry {
    return new UpdateEntry($position, GraphingSamples::sample($value, $seconds, microseconds: $microseconds), $name, $type);
}
