<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\Telemetry;

use Kadupul\Telemetry\Contract\CollectionProtocol;
use Kadupul\Telemetry\Contract\CounterValue;
use Kadupul\Telemetry\Contract\CounterWidth;
use Kadupul\Telemetry\Contract\DataQuality;
use Kadupul\Telemetry\Contract\GaugeValue;
use Kadupul\Telemetry\Contract\InvalidTelemetryValue;
use Kadupul\Telemetry\Contract\MetricId;
use Kadupul\Telemetry\Contract\MetricType;
use Kadupul\Telemetry\Contract\ResourceId;
use Kadupul\Telemetry\Contract\Sample;
use Kadupul\Telemetry\Contract\SampleValue;
use Kadupul\Telemetry\Contract\Unit;
use Kadupul\Telemetry\Contract\UnknownValue;
use PHPUnit\Framework\TestCase;

abstract class SampleFixture extends TestCase
{
    /** @return iterable<string, array{int}> */
    public static function invalidDeviceIds(): iterable
    {
        yield 'zero' => [0];
        yield 'negative' => [-3];
    }

    /** @param array<string, string> $labels */
    public static function sample(
        ?\DateTimeImmutable $timestamp = null,
        ?SampleValue $value = null,
        array $labels = [],
        string $source = 'snmp',
        ?CounterWidth $width = null,
        ?ResourceId $resource = null,
        int $deviceId = 42,
        CollectionProtocol $protocol = CollectionProtocol::Snmp,
    ): Sample {
        return new Sample(
            deviceId: $deviceId,
            protocol: $protocol,
            metric: new MetricId('interface.in_octets'),
            resource: $resource ?? new ResourceId('interface', 'eth0'),
            type: MetricType::Counter,
            unit: Unit::Octets,
            timestamp: $timestamp ?? new \DateTimeImmutable('2026-03-01 00:00:00', new \DateTimeZone('UTC')),
            value: $value ?? CounterValue::fromInt(1),
            labels: $labels,
            source: $source,
            counterWidth: $width,
        );
    }
}
