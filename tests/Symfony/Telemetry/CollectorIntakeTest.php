<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\Telemetry\CollectorIntake;

use Kadupul\Telemetry\Application\Contract\Clock;
use Kadupul\Telemetry\Application\Contract\SampleAssignments;
use Kadupul\Telemetry\Application\IngestSamples;
use Kadupul\Telemetry\Application\IntakeDenied;
use Kadupul\Telemetry\Contract\AssignedSeries;
use Kadupul\Telemetry\Contract\AuthenticatedCollector;
use Kadupul\Telemetry\Contract\CollectionProtocol;
use Kadupul\Telemetry\Contract\CounterValue;
use Kadupul\Telemetry\Contract\DataQuality;
use Kadupul\Telemetry\Contract\GaugeValue;
use Kadupul\Telemetry\Contract\InvalidTelemetryValue;
use Kadupul\Telemetry\Contract\MetricId;
use Kadupul\Telemetry\Contract\MetricType;
use Kadupul\Telemetry\Contract\RejectionReason;
use Kadupul\Telemetry\Contract\ResourceId;
use Kadupul\Telemetry\Contract\Sample;
use Kadupul\Telemetry\Contract\SampleAssignment;
use Kadupul\Telemetry\Contract\SampleOutcome;
use Kadupul\Telemetry\Contract\SampleSink;
use Kadupul\Telemetry\Contract\SinkReport;
use Kadupul\Telemetry\Contract\Unit;
use Kadupul\Telemetry\Contract\UnknownValue;
use Kadupul\Telemetry\Infrastructure\Collector\CollectorIntake;
use Kadupul\Telemetry\Infrastructure\Collector\CollectorOutbox;
use Kadupul\Tests\Telemetry\FixedClock;
use Kadupul\Tests\Telemetry\RecordingSampleSink;
use Symfony\Component\HttpFoundation\Request;

const TLS = ['SSL_CLIENT_VERIFY' => 'SUCCESS', 'KADUPUL_COLLECTOR_ID' => 'probe-1'];
const READING = [
    'device' => 42, 'protocol' => 'snmp', 'metric' => 'interface.in_octets',
    'kind' => 'interface', 'resource' => 'eth0', 'type' => 'counter', 'unit' => 'octets',
    'time' => 1760000000, 'value' => '18446744073709551615', 'quality' => 'good',
];
const BATCH = ['assignment' => 'a1', 'plan' => 'p1', 'batch' => 'b1', 'samples' => [READING]];

function request(array|string $data = BATCH, array $server = TLS, string $method = 'POST', string $path = '/collector/v1/samples'): Request
{
    return Request::create(
        $path,
        $method,
        server: $server + ['CONTENT_TYPE' => 'application/json'],
        content: is_string($data) ? $data : json_encode($data, JSON_THROW_ON_ERROR)
    );
}

beforeEach(function (): void {
    $this->clock = new FixedClock(new \DateTimeImmutable('@1760000001'));
    $this->assignments = $this->createStub(SampleAssignments::class);
    $this->grant = new SampleAssignment('a1', 'p1', 'probe-1', 1, 42, new \DateTimeImmutable('@1759999999'), new \DateTimeImmutable('@1760000100'), [
        new AssignedSeries(CollectionProtocol::Snmp, new MetricId('interface.in_octets'), new ResourceId('interface', 'eth0'), MetricType::Counter, Unit::Octets),
        new AssignedSeries(CollectionProtocol::Snmp, new MetricId('interface.load'), new ResourceId('interface', 'eth0'), MetricType::Gauge, Unit::Count),
    ]);
    $this->sink = new RecordingSampleSink([2 => SampleOutcome::rejected(RejectionReason::StorageFailure, 'private storage detail')]);
    $this->intake = new CollectorIntake(new IngestSamples($this->assignments, $this->clock, $this->sink), ['probe-1' => 1, 'probe-2' => 2]);
});

test('the verified producer survives decoding and mixed storage outcomes disclose only codes', function (): void {
    $this->assignments->method('current')->willReturn($this->grant);
    $this->assignments->method('claim')->willReturn(true);
    $readings = [
        READING,
        ['type' => 'gauge', 'metric' => 'interface.load', 'unit' => 'count', 'value' => '-2.5'] + READING,
        ['value' => null, 'quality' => 'stale', 'time' => 1760000001] + READING,
    ];
    $response = ($this->intake)(request(['samples' => $readings] + BATCH, TLS + ['HTTP_KADUPUL_COLLECTOR_ID' => 'probe-2']));
    $samples = $this->sink->samples();

    expect($response->getStatusCode())->toBe(200)
        ->and($response->getContent())->toBe('{"outcomes":["accepted","accepted","StorageFailure"]}')
        ->and($samples[0]->source)->toBe('probe-1')
        ->and($samples[0]->value->toWire())->toBe(READING['value'])
        ->and($samples[1]->value->toWire())->toBe('-2.5')
        ->and($samples[2]->value)->toBeInstanceOf(UnknownValue::class)
        ->and($samples[2]->quality)->toBe(DataQuality::Stale);
});

test('the adapter refuses requests outside the listener contract before lookup', function (Request $request, int $status): void {
    $store = $this->createMock(SampleAssignments::class);
    $store->expects($this->never())->method('current');
    $store->expects($this->never())->method('claim');
    $adapter = new CollectorIntake(new IngestSamples($store, $this->clock, $this->sink), ['probe-1' => 1]);
    expect($adapter($request)->getStatusCode())->toBe($status)
        ->and($this->sink->samples())->toBe([]);
})->with([
    'headers only' => fn() => [request(server: ['HTTP_SSL_CLIENT_VERIFY' => 'SUCCESS', 'HTTP_KADUPUL_COLLECTOR_ID' => 'probe-1']), 403],
    'unknown peer' => fn() => [request(server: ['KADUPUL_COLLECTOR_ID' => 'probe-3'] + TLS), 403],
    'unverified' => fn() => [request(server: ['SSL_CLIENT_VERIFY' => 'NONE'] + TLS), 403],
    'wrong method' => fn() => [request(method: 'GET'), 404],
    'query string' => fn() => [request(path: '/collector/v1/samples?site=2'), 404],
    'wrong type' => fn() => [request(server: ['CONTENT_TYPE' => 'text/plain'] + TLS), 415],
    'encoded' => fn() => [request(server: ['HTTP_CONTENT_ENCODING' => 'gzip'] + TLS), 415],
    'oversize' => fn() => [request(str_repeat(' ', 65537)), 413],
    'invalid id' => fn() => [request(['batch' => ''] + BATCH), 400],
    'malformed' => fn() => [request('{'), 400],
    'too many' => fn() => [request(['samples' => array_fill(0, 129, READING)] + BATCH), 400],
    'identity field' => fn() => [request(['site' => 1] + BATCH), 400],
    'bad second reading' => fn() => [request(['samples' => [READING, ['source' => 'other'] + READING]] + BATCH), 400],
    'unknown marked good' => fn() => [request(['samples' => [['value' => null] + READING]] + BATCH), 400],
    'number loses precision' => fn() => [request(['samples' => [['value' => 2.5] + READING]] + BATCH), 400],
]);

test('a verified collector from another site cannot claim this batch', function (): void {
    $this->assignments->method('current')->willReturn($this->grant);
    $response = ($this->intake)(request(server: ['KADUPUL_COLLECTOR_ID' => 'probe-2'] + TLS));

    expect($response->getStatusCode())->toBe(403)->and($this->sink->samples())->toBe([]);
});

test('a failed claim has an indeterminate outcome and never exposes exception text', function (): void {
    $this->assignments->method('current')->willReturn($this->grant);
    $this->assignments->method('claim')->willThrowException(new \RuntimeException('private database detail'));
    $response = ($this->intake)(request());

    expect($response->getStatusCode())->toBe(503)
        ->and($response->getContent())->toBe('{"error":"outcome_unknown"}')
        ->and($this->sink->samples())->toBe([]);
});

function reading(int $time = 1760000000, string $resource = 'eth0'): Sample
{
    return new Sample(
        42,
        CollectionProtocol::Snmp,
        new MetricId('interface.in_octets'),
        new ResourceId('interface', $resource),
        MetricType::Counter,
        Unit::Octets,
        new \DateTimeImmutable('@' . $time),
        CounterValue::fromString(READING['value']),
        source: 'untrusted-metadata',
    );
}

test('a disconnected collector retries identical bytes and the site validates the entire batch on arrival', function (): void {
    $outbox = new CollectorOutbox(new AuthenticatedCollector('probe-1', 1), $this->grant, $this->clock, 2, 60);
    $gauge = new Sample(
        42,
        CollectionProtocol::Snmp,
        new MetricId('interface.load'),
        new ResourceId('interface', 'eth0'),
        MetricType::Gauge,
        Unit::Count,
        $this->clock->now(),
        GaugeValue::fromString('-0.07')
    );
    $first = $outbox->enqueue([reading(), $gauge]);
    $gap = new Sample(
        42,
        CollectionProtocol::Snmp,
        new MetricId('interface.in_octets'),
        new ResourceId('interface', 'eth0'),
        MetricType::Counter,
        Unit::Octets,
        $this->clock->now(),
        UnknownValue::instance(),
        quality: DataQuality::Bad
    );
    $second = $outbox->enqueue([$gap]);
    $pending = $outbox->next();
    expect($pending['id'])->toBe($first)
        ->and($pending['body'])->not->toContain('untrusted-metadata')
        ->and($outbox->next())->toBe($pending)
        ->and(fn() => $outbox->acknowledge($second))->toThrow(\LogicException::class)
        ->and(fn() => $outbox->enqueue([reading()]))->toThrow(\OverflowException::class);

    $this->assignments->method('current')->willReturn($this->grant, null);
    $this->assignments->method('claim')->willReturn(true);
    $response = ($this->intake)(request($pending['body']));
    expect($response->getContent())->toBe('{"outcomes":["accepted","accepted"]}')
        ->and($this->sink->samples()[0]->value->toWire())->toBe(READING['value'])
        ->and($this->sink->samples()[1]->value->toWire())->toBe('-0.07');
    $outbox->acknowledge($first);
    expect($outbox->next()['id'])->toBe($second)
        ->and(($this->intake)(request($outbox->next()['body']))->getStatusCode())->toBe(403)
        ->and($this->sink->batches)->toHaveCount(1);
});

test('expired or clock-invalid batches become visible gaps and free space', function (int $time): void {
    $clock = $this->createStub(Clock::class);
    $clock->method('now')->willReturn($this->clock->now(), new \DateTimeImmutable('@' . $time), new \DateTimeImmutable('@' . $time));
    $outbox = new CollectorOutbox(new AuthenticatedCollector('probe-1', 1), $this->grant, $clock, 1, 10);
    $outbox->enqueue([reading()]);

    expect($outbox->next())->toBeNull()->and($outbox->expiredBatches())->toBe(1);
})->with(['age limit' => 1760000010, 'lease expiry' => 1760000100, 'clock reversal' => 1759999999]);

test('the local buffer rejects wrong workloads, expired leases and out-of-scope readings', function (): void {
    $peer = new AuthenticatedCollector('probe-1', 1);
    $expired = new FixedClock(new \DateTimeImmutable('@1760000100'));
    $outbox = new CollectorOutbox($peer, $this->grant, $this->clock, 1, 10);
    $wrongPrecision = new Sample(
        42,
        CollectionProtocol::Snmp,
        new MetricId('interface.in_octets'),
        new ResourceId('interface', 'eth0'),
        MetricType::Counter,
        Unit::Octets,
        new \DateTimeImmutable('@1760000000.1'),
        CounterValue::fromInt(4)
    );

    expect(fn() => new CollectorOutbox(new AuthenticatedCollector('probe-2', 2), $this->grant, $this->clock, 1, 10))->toThrow(IntakeDenied::class)
        ->and(fn() => new CollectorOutbox($peer, $this->grant, $this->clock, 0, 10))->toThrow(\InvalidArgumentException::class)
        ->and(fn() => (new CollectorOutbox($peer, $this->grant, $expired, 1, 10))->enqueue([reading()]))->toThrow(IntakeDenied::class)
        ->and(fn() => $outbox->enqueue([reading(resource: 'eth1')]))->toThrow(IntakeDenied::class)
        ->and(fn() => $outbox->enqueue([]))->toThrow(InvalidTelemetryValue::class)
        ->and(fn() => $outbox->enqueue([$wrongPrecision]))->toThrow(InvalidTelemetryValue::class)
        ->and($outbox->next())->toBeNull();
});

test('an oversized batch never fills the buffer', function (): void {
    $name = str_repeat('a', 1024);
    $series = new AssignedSeries(CollectionProtocol::Snmp, new MetricId('interface.in_octets'), new ResourceId('interface', $name), MetricType::Counter, Unit::Octets);
    $assignment = new SampleAssignment('a1', 'p1', 'probe-1', 1, 42, $this->grant->validFrom, $this->grant->expiresAt, [$series]);
    $outbox = new CollectorOutbox(new AuthenticatedCollector('probe-1', 1), $assignment, $this->clock, 1, 60);

    expect(fn() => $outbox->enqueue(array_fill(0, 64, reading(resource: $name))))->toThrow(InvalidTelemetryValue::class)
        ->and($outbox->next())->toBeNull();
});

test('an operational failure or incomplete sink report leaves the outcome unknown', function (string $mode): void {
    $this->assignments->method('current')->willReturn($this->grant);
    $this->assignments->method('claim')->willReturn(true);
    $sink = $this->createMock(SampleSink::class);
    $write = $sink->expects($this->once())->method('accept');
    match ($mode) {
        'short' => $write->willReturn(SinkReport::forOutcomes([])),
        'json' => $write->willThrowException(new \JsonException('private error')),
        'storage' => $write->willThrowException(new InvalidTelemetryValue('private error')),
    };
    $intake = new CollectorIntake(new IngestSamples($this->assignments, $this->clock, $sink), ['probe-1' => 1]);
    $response = $intake(request());
    expect($response->getStatusCode())->toBe(503)
        ->and($response->getContent())->toBe('{"error":"outcome_unknown"}');
})->with(['short', 'json', 'storage']);

test('unreliable numeric values cannot silently become normal RRD readings', function (DataQuality $quality): void {
    $reading = new Sample(
        42,
        CollectionProtocol::Snmp,
        new MetricId('interface.in_octets'),
        new ResourceId('interface', 'eth0'),
        MetricType::Counter,
        Unit::Octets,
        $this->clock->now(),
        CounterValue::fromInt(1),
        quality: $quality
    );
    $outbox = new CollectorOutbox(new AuthenticatedCollector('probe-1', 1), $this->grant, $this->clock, 1, 10);
    $this->assignments->method('current')->willReturn($this->grant);
    $this->assignments->method('claim')->willReturn(true);

    expect(($this->intake)(request(['samples' => [['quality' => $quality->value] + READING]] + BATCH))->getStatusCode())->toBe(400)
        ->and(fn() => $outbox->enqueue([$reading]))->toThrow(InvalidTelemetryValue::class)
        ->and($outbox->next())->toBeNull()
        ->and($this->sink->batches)->toBe([]);
})->with([DataQuality::Stale, DataQuality::Bad, DataQuality::Estimated]);
