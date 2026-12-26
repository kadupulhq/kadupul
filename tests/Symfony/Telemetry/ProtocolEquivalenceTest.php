<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\Telemetry\ProtocolEquivalence;

use Kadupul\Telemetry\Application\CounterNormalizationPolicy;
use Kadupul\Telemetry\Application\CounterNormalizer;
use Kadupul\Telemetry\Application\IntervalKind;
use Kadupul\Telemetry\Application\UnusableSeries;
use Kadupul\Telemetry\Contract\CollectionProtocol;
use Kadupul\Telemetry\Contract\CounterValue;
use Kadupul\Telemetry\Contract\CounterWidth;
use Kadupul\Telemetry\Contract\MetricId;
use Kadupul\Telemetry\Contract\MetricType;
use Kadupul\Telemetry\Contract\ResourceId;
use Kadupul\Telemetry\Contract\Sample;
use Kadupul\Telemetry\Contract\Unit;
use Kadupul\Telemetry\Domain\CardinalityGuard;
use Kadupul\Tests\Telemetry\FixedClock;

// Collectors for different protocols map their native names onto the same
// metric and resource ids; nothing downstream should need to know which one ran.

// Above PHP_INT_MAX (9223372036854775807), so any int or float round trip changes it.
const SNMP_VALUE = '12345678901234567890';
const GNMI_VALUE = '12345678901234567899';

test('snmp and gnmi samples share identity and keep their own timestamps and values', function (): void {
    // ifHCInOctets for ifDescr eth0, read by a poller.
    $snmp = new Sample(
        42,
        CollectionProtocol::Snmp,
        new MetricId('interface.in_octets'),
        new ResourceId('interface', 'eth0'),
        MetricType::Counter,
        Unit::Octets,
        new \DateTimeImmutable('2026-03-01 12:00:00.250000', new \DateTimeZone('UTC')),
        CounterValue::fromString(SNMP_VALUE),
        source: 'snmp',
        counterWidth: CounterWidth::Bits64,
    );
    // /interfaces/interface[name=eth0]/state/counters/in-octets, streamed with a device-side timestamp.
    $gnmi = new Sample(
        42,
        CollectionProtocol::Gnmi,
        new MetricId('interface.in_octets'),
        new ResourceId('interface', 'eth0'),
        MetricType::Counter,
        Unit::Octets,
        new \DateTimeImmutable('2026-03-01 07:00:10.123456', new \DateTimeZone('America/Chicago')),
        CounterValue::fromString(GNMI_VALUE),
        source: 'gnmi',
        counterWidth: CounterWidth::Bits64,
    );

    expect($snmp->metric->equals($gnmi->metric))->toBeTrue()
        ->and($snmp->resource->equals($gnmi->resource))->toBeTrue()
        ->and($gnmi->seriesKey())->toBe($snmp->seriesKey())
        ->and($snmp->timestamp->format('Y-m-d\TH:i:s.uP'))->toBe('2026-03-01T12:00:00.250000+00:00')
        ->and($gnmi->timestamp->format('Y-m-d\TH:i:s.uP'))->toBe('2026-03-01T13:00:10.123456+00:00')
        ->and($snmp->value->toString())->toBe(SNMP_VALUE)
        ->and($gnmi->value->toString())->toBe(GNMI_VALUE)
        ->and($snmp->protocol)->toBe(CollectionProtocol::Snmp);
    expect($gnmi->protocol)->toBe(CollectionProtocol::Gnmi)
        ->and($snmp->source)->toBe('snmp')
        ->and($gnmi->source)->toBe('gnmi');
});

test('readings of one metric over two protocols are normalized separately never differenced against each other', function (): void {
    // Two protocols read two counters that only share a meaning: a delta
    // between an SNMP baseline and a gNMI reading would measure their
    // offset, not traffic.
    $normalizer = normalizer();
    $policy = new CounterNormalizationPolicy(300, 600);

    expect(fn() => $normalizer->normalize([
        reading(CollectionProtocol::Snmp, '2026-03-01 12:00:00', SNMP_VALUE),
        reading(CollectionProtocol::Gnmi, '2026-03-01 12:01:00.500000', GNMI_VALUE),
    ], $policy))->toThrow(UnusableSeries::class, message: 'Readings from two protocols were normalized as one series.');

    $snmp = $normalizer->normalize([
        reading(CollectionProtocol::Snmp, '2026-03-01 12:00:00', SNMP_VALUE),
        reading(CollectionProtocol::Snmp, '2026-03-01 12:01:00.500000', GNMI_VALUE),
    ], $policy);
    $gnmi = $normalizer->normalize([
        reading(CollectionProtocol::Gnmi, '2026-03-01 12:00:00', SNMP_VALUE),
        reading(CollectionProtocol::Gnmi, '2026-03-01 12:01:00.500000', GNMI_VALUE),
    ], $policy);

    foreach ([$snmp, $gnmi] as $report) {
        expect($report->intervals)->toHaveCount(1)
            ->and($report->intervals[0]->delta?->toString())->toBe('9')
            ->and($report->intervals[0]->elapsedMicros)->toBe(60_500_000);
    }
});

test('every protocol classifies a decrease by the same width rule', function (): void {
    $policy = new CounterNormalizationPolicy(300, 600);
    foreach (CollectionProtocol::cases() as $protocol) {
        $wide = normalizer()->normalize([
            reading($protocol, '2026-03-01 12:00:00', '18446744073709551614', CounterWidth::Bits64),
            reading($protocol, '2026-03-01 12:01:00', '2', CounterWidth::Bits64),
        ], $policy);
        $narrow = normalizer()->normalize([
            reading($protocol, '2026-03-01 12:00:00', '4294967290', CounterWidth::Bits32),
            reading($protocol, '2026-03-01 12:01:00', '5', CounterWidth::Bits32),
        ], $policy);

        expect($wide->intervals[0]->kind)->toBe(IntervalKind::Reset, $protocol->value)
            ->and($wide->intervals[0]->delta)->toBeNull($protocol->value)
            ->and($narrow->intervals[0]->rolledOver)->toBeTrue($protocol->value)
            ->and($narrow->intervals[0]->delta?->toString())->toBe('11', $protocol->value);
    }
});

function normalizer(): CounterNormalizer
{
    return new CounterNormalizer(
        new FixedClock(new \DateTimeImmutable('2026-03-01 12:02:00', new \DateTimeZone('UTC'))),
        new CardinalityGuard(10),
    );
}

function reading(CollectionProtocol $protocol, string $time, string $value, ?CounterWidth $width = null): Sample
{
    return new Sample(
        42,
        $protocol,
        new MetricId('interface.in_octets'),
        new ResourceId('interface', 'eth0'),
        MetricType::Counter,
        Unit::Octets,
        new \DateTimeImmutable($time, new \DateTimeZone('UTC')),
        CounterValue::fromString($value),
        source: $protocol->value,
        counterWidth: $width,
    );
}
