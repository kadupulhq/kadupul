<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\Telemetry\CounterNormalizer;

use Kadupul\Telemetry\Application\CounterNormalizationPolicy;
use Kadupul\Telemetry\Application\CounterNormalizer;
use Kadupul\Telemetry\Application\IntervalKind;
use Kadupul\Telemetry\Application\NormalizationReport;
use Kadupul\Telemetry\Application\UnusableSeries;
use Kadupul\Telemetry\Contract\CollectionErrorCode;
use Kadupul\Telemetry\Contract\CollectionProtocol;
use Kadupul\Telemetry\Contract\CollectionStatus;
use Kadupul\Telemetry\Contract\CounterValue;
use Kadupul\Telemetry\Contract\CounterWidth;
use Kadupul\Telemetry\Contract\DataQuality;
use Kadupul\Telemetry\Contract\InvalidTelemetryValue;
use Kadupul\Telemetry\Contract\MetricId;
use Kadupul\Telemetry\Contract\MetricType;
use Kadupul\Telemetry\Contract\ResourceId;
use Kadupul\Telemetry\Contract\Sample;
use Kadupul\Telemetry\Contract\Unit;
use Kadupul\Telemetry\Contract\UnknownValue;
use Kadupul\Telemetry\Domain\CardinalityGuard;
use Kadupul\Telemetry\Domain\CardinalityLimitExceeded;
use Kadupul\Tests\Telemetry\FixedClock;

const NOW = '2026-03-01 00:10:00';

test('consecutive samples yield an exact delta', function (): void {
    $report = normalize([at(0, '100'), at(60, '460')]);

    expect($report->intervals)->toHaveCount(1);
    $interval = $report->intervals[0];
    expect($interval->kind)->toBe(IntervalKind::Delta)
        ->and($interval->delta?->toString())->toBe('360')
        ->and($interval->elapsedMicros)->toBe(60_000_000)
        ->and($report->status())->toBe(CollectionStatus::Succeeded);
});

test('delta above php int max is exact', function (): void {
    $report = normalize([at(0, '9223372036854775808'), at(60, '18446744073709551615')]);

    expect($report->intervals[0]->delta?->toString())->toBe('9223372036854775807');
});

test('unknown readings cannot be normalized as counters', function (): void {
    $unknown = new Sample(
        deviceId: 42,
        protocol: CollectionProtocol::Snmp,
        metric: new MetricId('interface.in_octets'),
        resource: new ResourceId('interface', 'eth0'),
        type: MetricType::Counter,
        unit: Unit::Octets,
        timestamp: time(60),
        value: UnknownValue::instance(),
        source: 'snmp',
    );

    $this->expectException(UnusableSeries::class);

    normalize([at(0, '1'), $unknown]);
});

test('microsecond elapsed time is preserved', function (): void {
    $report = normalize([at(0, '1', micro: 250_000), at(60, '2', micro: 750_000)]);

    expect($report->intervals[0]->elapsedMicros)->toBe(60_500_000);
});

test('single sample and empty input produce no intervals', function (): void {
    expect(normalize([])->intervals)->toBe([])
        ->and(normalize([at(0, '1')])->intervals)->toBe([])
        ->and(normalize([])->status())->toBe(CollectionStatus::Succeeded);
});

test('rollover of 32 bit counter declared on the sample', function (): void {
    $report = normalize([
        at(0, '4294967290', width: CounterWidth::Bits32),
        at(60, '5', width: CounterWidth::Bits32),
    ]);

    $interval = $report->intervals[0];
    expect($interval->kind)->toBe(IntervalKind::Delta)
        ->and($interval->delta?->toString())->toBe('11')
        ->and($interval->rolledOver)->toBeTrue();
});

test('decrease on a declared 64 bit counter is a reset not a rollover', function (): void {
    $report = normalize([
        at(0, '18446744073709551614', width: CounterWidth::Bits64),
        at(60, '2', width: CounterWidth::Bits64),
    ]);

    $interval = $report->intervals[0];
    expect($interval->kind)->toBe(IntervalKind::Reset)
        ->and($interval->delta)->toBeNull()
        ->and($interval->rolledOver)->toBeFalse();
});

test('decrease on a counter declared 64 bit by the metric is a reset', function (): void {
    $policy = new CounterNormalizationPolicy(300, 600, ['interface.in_octets' => CounterWidth::Bits64]);

    $report = normalize([at(0, '4294967290'), at(60, '5')], $policy);

    expect($report->intervals[0]->kind)->toBe(IntervalKind::Reset)
        ->and($report->intervals[0]->delta)->toBeNull()
        ->and($report->intervals[0]->rolledOver)->toBeFalse();
});

test('decrease near the top of 64 bits with no width and no restart marker is a reset', function (): void {
    $report = normalize([at(0, '18446744073709551614'), at(60, '2')]);

    expect($report->intervals[0]->kind)->toBe(IntervalKind::Reset)
        ->and($report->intervals[0]->delta)->toBeNull()
        ->and($report->intervals[0]->rolledOver)->toBeFalse();
});

test('a value above 32 bits cannot be declared as 32 bit', function (): void {
    $this->expectException(InvalidTelemetryValue::class);
    $this->expectExceptionMessage('does not fit a 32-bit counter');

    at(60, '4294967296', width: CounterWidth::Bits32);
});

test('width declared on the metric applies when the sample declares none', function (): void {
    $policy = new CounterNormalizationPolicy(300, 600, ['interface.in_octets' => CounterWidth::Bits32]);

    $report = normalize([at(0, '4294967290'), at(60, '5')], $policy);

    expect($report->intervals[0]->delta?->toString())->toBe('11');
});

test('width on the sample wins over the metric default', function (): void {
    $policy = new CounterNormalizationPolicy(300, 600, ['interface.in_octets' => CounterWidth::Bits32]);

    // These values fit 32 bits, so the metric default alone would make this an 11-octet rollover.
    $report = normalize([
        at(0, '4294967290', width: CounterWidth::Bits64),
        at(60, '5', width: CounterWidth::Bits64),
    ], $policy);

    expect($report->intervals[0]->kind)->toBe(IntervalKind::Reset)
        ->and($report->intervals[0]->delta)->toBeNull();
});

test('decrease with no declared width is a reset not a negative delta', function (): void {
    $report = normalize([at(0, '1000'), at(60, '10')]);

    $interval = $report->intervals[0];
    expect($interval->kind)->toBe(IntervalKind::Reset)
        ->and($interval->delta)->toBeNull()
        ->and($interval->rolledOver)->toBeFalse();
});

test('decrease on a value too wide for the metric width is a reset', function (): void {
    $policy = new CounterNormalizationPolicy(300, 600, ['interface.in_octets' => CounterWidth::Bits32]);

    $report = normalize([at(0, '8000000000'), at(60, '10')], $policy);

    expect($report->intervals[0]->kind)->toBe(IntervalKind::Reset);
});

test('restart marker makes an increasing counter a reset', function (): void {
    $report = normalize([at(0, '100'), at(60, '5000', restarted: true)]);

    expect($report->intervals[0]->kind)->toBe(IntervalKind::Reset)
        ->and($report->intervals[0]->delta)->toBeNull();
});

test('restart marker overrides rollover interpretation', function (): void {
    $report = normalize([
        at(0, '4294967290', width: CounterWidth::Bits32),
        at(60, '5', width: CounterWidth::Bits32, restarted: true),
    ]);

    expect($report->intervals[0]->kind)->toBe(IntervalKind::Reset)
        ->and($report->intervals[0]->rolledOver)->toBeFalse();
});

test('interval after a reset uses the new baseline', function (): void {
    $report = normalize([at(0, '1000'), at(60, '10'), at(120, '70')]);

    expect(array_map(static fn($i) => $i->kind, $report->intervals))->toBe([IntervalKind::Reset, IntervalKind::Delta])
        ->and($report->intervals[1]->delta?->toString())->toBe('60');
});

test('exact duplicates are dropped and counted', function (): void {
    $report = normalize([at(0, '100'), at(60, '160'), at(60, '160')]);

    expect($report->intervals)->toHaveCount(1)
        ->and($report->duplicatesDropped)->toBe(1)
        ->and($report->errors)->toBe([]);
});

test('same timestamp with different values is reported as a conflict', function (): void {
    $report = normalize([at(0, '100'), at(60, '160'), at(60, '170'), at(120, '220')]);

    expect($report->errors)->toHaveCount(1)
        ->and($report->errors[0]->code)->toBe(CollectionErrorCode::Conflict)
        ->and($report->errors[0]->at?->format('Y-m-d\TH:i:s.uP'))->toBe('2026-03-01T00:01:00.000000+00:00');
    // Neither conflicting value is trusted, so the interval spans the gap they leave.
    expect($report->intervals)->toHaveCount(1)
        ->and($report->intervals[0]->delta?->toString())->toBe('120')
        ->and($report->status())->toBe(CollectionStatus::Partial);
});

test('conflict with nothing usable fails', function (): void {
    $report = normalize([at(0, '1'), at(0, '2')]);

    expect($report->intervals)->toBe([])
        ->and($report->status())->toBe(CollectionStatus::Failed);
});

test('out of order input is sorted by timestamp so arrival order does not matter', function (): void {
    $ordered = normalize([at(0, '100'), at(60, '160'), at(120, '300')]);
    $shuffled = normalize([at(120, '300'), at(0, '100'), at(60, '160')]);

    expect($shuffled)->toEqual($ordered)
        ->and(array_map(static fn($i) => $i->delta?->toString(), $shuffled->intervals))->toBe(['60', '140']);
});

test('gap larger than the maximum is unknown not zero', function (): void {
    $report = normalize([at(0, '100'), at(301, '100')]);

    $interval = $report->intervals[0];
    expect($interval->kind)->toBe(IntervalKind::Gap)
        ->and($interval->delta)->toBeNull()
        ->and($interval->quality)->toBe(DataQuality::Bad);
});

test('gap exactly at the maximum is still a delta', function (): void {
    $report = normalize([at(0, '100'), at(300, '400')]);

    expect($report->intervals[0]->kind)->toBe(IntervalKind::Delta);
});

test('gap beats decrease because neither rollover nor reset can be known', function (): void {
    $report = normalize([
        at(0, '4294967290', width: CounterWidth::Bits32),
        at(1000, '5', width: CounterWidth::Bits32),
    ]);

    expect($report->intervals[0]->kind)->toBe(IntervalKind::Gap);
});

test('gap beats a decrease on a 64 bit counter', function (): void {
    $report = normalize([
        at(0, '18446744073709551614', width: CounterWidth::Bits64),
        at(1000, '2', width: CounterWidth::Bits64),
    ]);

    expect($report->intervals[0]->kind)->toBe(IntervalKind::Gap);
});

test('restart inside a gap is still reported as a reset', function (): void {
    $report = normalize([at(0, '100'), at(1000, '5', restarted: true)]);

    expect($report->intervals[0]->kind)->toBe(IntervalKind::Reset);
});

test('data older than the staleness threshold is stale', function (): void {
    // NOW is 600 s after the first sample; the newest sample is 540 s old.
    $report = normalize([at(0, '1'), at(60, '2')], new CounterNormalizationPolicy(300, 500));

    expect($report->intervals[0]->quality)->toBe(DataQuality::Stale);
});

test('fresh data keeps good quality', function (): void {
    $report = normalize([at(0, '1'), at(60, '2')], new CounterNormalizationPolicy(300, 600));

    expect($report->intervals[0]->quality)->toBe(DataQuality::Good);
});

test('worst input quality is kept', function (): void {
    $report = normalize([at(0, '1'), at(60, '2', quality: DataQuality::Estimated)]);

    expect($report->intervals[0]->quality)->toBe(DataQuality::Estimated);
});

test('staleness uses the injected clock only', function (): void {
    $later = new CounterNormalizer(new FixedClock(new \DateTimeImmutable('2030-01-01 00:00:00', new \DateTimeZone('UTC'))), new CardinalityGuard(10));

    $report = $later->normalize([at(0, '1'), at(60, '2')], new CounterNormalizationPolicy(300, 600));

    expect($report->intervals[0]->quality)->toBe(DataQuality::Stale);
});

test('samples from different series are rejected', function (): void {
    $this->expectException(UnusableSeries::class);

    normalize([at(0, '1'), at(60, '2', identity: 'eth1')]);
});

test('equal resource names on two devices are never one series', function (): void {
    $this->expectException(UnusableSeries::class);

    normalize([at(0, '1', device: 1), at(60, '2', device: 2)]);
});

test('readings collected over different protocols are never one series', function (): void {
    $this->expectException(UnusableSeries::class);

    normalize([at(0, '1'), at(60, '2', protocol: CollectionProtocol::Gnmi)]);
});

test('each device and protocol counts as its own series against the cardinality limit', function (): void {
    $normalizer = new CounterNormalizer(new FixedClock(time(600)), new CardinalityGuard(1));
    $policy = new CounterNormalizationPolicy(300, 600);
    $normalizer->normalize([at(0, '1', device: 1)], $policy);

    foreach ([[2, CollectionProtocol::Snmp], [1, CollectionProtocol::Gnmi]] as [$device, $protocol]) {
        expect(fn() => $normalizer->normalize([at(0, '1', device: $device, protocol: $protocol)], $policy))->toThrow(CardinalityLimitExceeded::class, message: 'Device ' . $device . ' over ' . $protocol->value . ' was admitted as the already known series.');
    }
});

test('gauge samples are rejected', function (): void {
    $this->expectException(UnusableSeries::class);

    normalize([at(0, '1', type: MetricType::Gauge), at(60, '2', type: MetricType::Gauge)]);
});

test('non sample input is rejected', function (): void {
    $this->expectException(UnusableSeries::class);

    normalize(['not a sample']);
});

test('new series beyond the cardinality limit fails explicitly', function (): void {
    $normalizer = new CounterNormalizer(new FixedClock(time(600)), new CardinalityGuard(1));
    $policy = new CounterNormalizationPolicy(300, 600);
    $normalizer->normalize([at(0, '1'), at(60, '2')], $policy);

    $this->expectException(CardinalityLimitExceeded::class);

    $normalizer->normalize([at(0, '1', identity: 'eth1'), at(60, '2', identity: 'eth1')], $policy);
});

test('known series stays admitted on later runs', function (): void {
    $normalizer = new CounterNormalizer(new FixedClock(time(600)), new CardinalityGuard(1));
    $policy = new CounterNormalizationPolicy(300, 600);
    $normalizer->normalize([at(0, '1')], $policy);

    $report = $normalizer->normalize([at(60, '2'), at(120, '3')], $policy);

    expect($report->intervals)->toHaveCount(1);
});

/**
 * @param list<mixed> $samples
 */
function normalize(array $samples, ?CounterNormalizationPolicy $policy = null): NormalizationReport
{
    $normalizer = new CounterNormalizer(new FixedClock(time(600)), new CardinalityGuard(10));

    return $normalizer->normalize($samples, $policy ?? new CounterNormalizationPolicy(300, 600));
}

function time(int $seconds, int $micro = 0): \DateTimeImmutable
{
    return (new \DateTimeImmutable('2026-03-01 00:00:00', new \DateTimeZone('UTC')))
        ->modify('+' . $seconds . ' seconds')
        ->modify('+' . $micro . ' microseconds');
}

function at(
    int $seconds,
    string $value,
    int $micro = 0,
    ?CounterWidth $width = null,
    bool $restarted = false,
    DataQuality $quality = DataQuality::Good,
    string $identity = 'eth0',
    MetricType $type = MetricType::Counter,
    int $device = 42,
    CollectionProtocol $protocol = CollectionProtocol::Snmp
): Sample {
    return new Sample(
        deviceId: $device,
        protocol: $protocol,
        metric: new MetricId('interface.in_octets'),
        resource: new ResourceId('interface', $identity),
        type: $type,
        unit: Unit::Octets,
        timestamp: time($seconds, $micro),
        value: CounterValue::fromString($value),
        source: 'snmp',
        quality: $quality,
        counterWidth: $width,
        deviceRestarted: $restarted,
    );
}
