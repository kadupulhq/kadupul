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

require_once __DIR__ . '/SampleFixture.php';

pest()->extend(SampleFixture::class);

dataset('invalid device ids', SampleFixture::invalidDeviceIds(...));

test('timestamp is converted to utc and keeps microseconds', function (): void {
    $local = new \DateTimeImmutable('2026-03-01 12:00:00.123456', new \DateTimeZone('America/New_York'));

    $sample = self::sample(timestamp: $local);

    expect($sample->timestamp->getTimezone()->getName())->toBe('UTC');
    expect($sample->timestamp->format('Y-m-d\TH:i:s.uP'))->toBe('2026-03-01T17:00:00.123456+00:00');
    expect($sample->timestamp->getTimestamp())->toBe($local->getTimestamp());
});

test('defaults', function (): void {
    $sample = self::sample();

    expect($sample->quality)->toBe(DataQuality::Good);
    expect($sample->deviceRestarted)->toBeFalse();
    expect($sample->counterWidth)->toBeNull();
    expect($sample->labels)->toBe([]);
});

test('labels are sorted by key so equal sets share a series key', function (): void {
    $a = self::sample(labels: ['b' => '2', 'a' => '1']);
    $b = self::sample(labels: ['a' => '1', 'b' => '2']);

    expect($a->labels)->toBe(['a' => '1', 'b' => '2']);
    expect($b->seriesKey())->toBe($a->seriesKey());
    self::assertNotSame($a->seriesKey(), self::sample(labels: ['a' => '1'])->seriesKey());
});

test('series key separates resources', function (): void {
    self::assertNotSame(
        self::sample()->seriesKey(),
        self::sample(resource: new ResourceId('interface', 'eth1'))->seriesKey(),
    );
});

test('series key separates devices with equal resource names', function (): void {
    self::assertNotSame(self::sample(deviceId: 1)->seriesKey(), self::sample(deviceId: 2)->seriesKey());
});

test('series key is the same whichever protocol or source text produced the reading', function (): void {
    expect(self::sample(protocol: CollectionProtocol::Gnmi, source: 'collector-7')->seriesKey())->toBe(self::sample(protocol: CollectionProtocol::Snmp, source: 'snmp')->seriesKey());
});

test('sample carries its device and collection protocol', function (): void {
    $sample = self::sample(deviceId: 57, protocol: CollectionProtocol::Gnmi, source: 'snmp');

    expect($sample->deviceId)->toBe(57);
    expect($sample->protocol)->toBe(CollectionProtocol::Gnmi);
    expect($sample->source)->toBe('snmp');
});

test('device id must be positive', function (int $deviceId): void {
    $this->expectException(InvalidTelemetryValue::class);
    $this->expectExceptionMessage('A sample needs the positive id of the device it was collected from; got ' . $deviceId . '.');

    self::sample(deviceId: $deviceId);
})->with('invalid device ids');

test('empty label key is rejected', function (): void {
    $this->expectException(InvalidTelemetryValue::class);

    self::sample(labels: ['' => 'x']);
});

test('source must be a lowercase token', function (): void {
    $this->expectException(InvalidTelemetryValue::class);

    self::sample(source: 'SNMP v2');
});

test('value must fit the declared width', function (): void {
    $this->expectException(InvalidTelemetryValue::class);

    self::sample(value: CounterValue::fromString('4294967296'), width: CounterWidth::Bits32);
});

test('each sample has a metric type and unit', function (): void {
    $sample = self::sample();

    expect($sample->type)->toBe(MetricType::Counter);
    expect($sample->unit)->toBe(Unit::Octets);
});

test('sample carries any raw value type', function (): void {
    $gauge = new Sample(42, CollectionProtocol::Snmp, new MetricId('device.temperature'), new ResourceId('sensor', 't1'), MetricType::Gauge, Unit::Count, new \DateTimeImmutable('2026-03-01', new \DateTimeZone('UTC')), GaugeValue::fromString('-12.5'));
    $unknown = new Sample(42, CollectionProtocol::Snmp, new MetricId('interface.in_octets'), new ResourceId('interface', 'eth0'), MetricType::Counter, Unit::Octets, new \DateTimeImmutable('2026-03-01', new \DateTimeZone('UTC')), UnknownValue::instance());

    expect($gauge->value->toWire())->toBe('-12.5');
    expect($unknown->value->toWire())->toBe('U');
});

test('counter metrics reject non counter values', function (): void {
    $this->expectException(InvalidTelemetryValue::class);

    self::sample(value: GaugeValue::fromString('1.5'));
});

test('counter width requires a counter value', function (): void {
    $this->expectException(InvalidTelemetryValue::class);

    self::sample(value: UnknownValue::instance(), width: CounterWidth::Bits32);
});

test('microseconds survive for every value type', function (): void {
    $at = new \DateTimeImmutable('2026-03-01 00:00:00.000001', new \DateTimeZone('UTC'));

    expect(self::sample(timestamp: $at, value: UnknownValue::instance())->timestamp->format('u'))->toBe('000001');
});
