<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\Telemetry\IngestSamples;

use Kadupul\Telemetry\Application\Contract\Clock;
use Kadupul\Telemetry\Application\Contract\SampleAssignments;
use Kadupul\Telemetry\Application\IngestSamples;
use Kadupul\Telemetry\Application\IntakeDenied;
use Kadupul\Telemetry\Contract\AssignedSeries;
use Kadupul\Telemetry\Contract\AuthenticatedCollector;
use Kadupul\Telemetry\Contract\CollectionProtocol;
use Kadupul\Telemetry\Contract\CounterValue;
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
use Kadupul\Telemetry\Contract\Unit;
use Kadupul\Tests\Telemetry\FixedClock;
use Kadupul\Tests\Telemetry\RecordingSampleSink;
use Kadupul\Tests\Telemetry\SampleFixture;

const PLAN = 'bdc88047-ef60-8562-9bb4-8bb17c4d362a';

function grant(string $id = 'grant-1'): SampleAssignment
{
    return new SampleAssignment(
        $id,
        PLAN,
        'east-1',
        8,
        42,
        new \DateTimeImmutable('2026-03-01T00:00:00Z'),
        new \DateTimeImmutable('2026-03-01T00:02:00Z'),
        [
            new AssignedSeries(CollectionProtocol::Snmp, new MetricId('interface.in_octets'), new ResourceId('interface', 'eth0'), MetricType::Counter, Unit::Octets),
            new AssignedSeries(CollectionProtocol::Gnmi, new MetricId('interface.out_octets'), new ResourceId('interface', 'eth1'), MetricType::Counter, Unit::Octets),
        ],
    );
}

beforeEach(function (): void {
    $this->collector = new AuthenticatedCollector('east-1', 8);
    $this->clock = new FixedClock(new \DateTimeImmutable('2026-03-01T00:01:00Z'));
    $this->sink = new RecordingSampleSink();
    $this->assignments = new class implements SampleAssignments {
        public ?SampleAssignment $active;
        public array $claims = [];

        public function current(string $assignmentId): ?SampleAssignment
        {
            return $this->active;
        }

        public function claim(SampleAssignment $assignment, string $batchId, \DateTimeImmutable $now): bool
        {
            $key = [$assignment->collectorId, $assignment->assignmentId, $batchId];
            if ($this->active !== $assignment || $now >= $assignment->expiresAt || in_array($key, $this->claims, true)) {
                return false;
            }
            $this->claims[] = $key;

            return true;
        }
    };
    $this->assignments->active = grant();
    $this->intake = new IngestSamples($this->assignments, $this->clock, $this->sink);
});

test('an admitted batch retains its readings and each independent storage outcome', function (): void {
    $disabled = SampleOutcome::rejected(RejectionReason::WritesDisabled, 'Storage disabled');
    $sink = new RecordingSampleSink([1 => $disabled]);
    $intake = new IngestSamples($this->assignments, $this->clock, $sink);
    $samples = [
        SampleFixture::sample(source: 'metadata'),
        new Sample(
            42,
            CollectionProtocol::Gnmi,
            new MetricId('interface.out_octets'),
            new ResourceId('interface', 'eth1'),
            MetricType::Counter,
            Unit::Octets,
            $this->clock->now(),
            CounterValue::fromInt(0)
        ),
    ];
    $report = $intake->accept($this->collector, 'grant-1', PLAN, 'batch-1', $samples);

    expect($sink->batches)->toBe([$samples])
        ->and($report->rejected())->toBe([1 => $disabled])
        ->and($this->assignments->claims)->toBe([['east-1', 'grant-1', 'batch-1']]);
});

test('sample provenance cannot substitute for the authenticated workload and assigned site or revision', function (string $collector, int $site, string $id, string $plan): void {
    $actor = new AuthenticatedCollector($collector, $site);
    $samples = [SampleFixture::sample(source: 'east-1')];

    expect(fn() => $this->intake->accept($actor, $id, $plan, 'batch-1', $samples))->toThrow(IntakeDenied::class)
        ->and($this->sink->batches)->toBe([])
        ->and($this->assignments->claims)->toBe([]);
})->with([
    'wrong collector' => ['west-2', 8, 'grant-1', PLAN],
    'same collector at another site' => ['east-1', 9, 'grant-1', PLAN],
    'lookup returned a different grant' => ['east-1', 8, 'grant-2', PLAN],
    'different revision' => ['east-1', 8, 'grant-1', 'bdc88047-ef60-8562-9bb4-8bb17c4d362b'],
]);

test('one out-of-scope reading prevents every write without consuming the batch id', function (Sample $other): void {
    $valid = SampleFixture::sample();

    expect(fn() => $this->intake->accept($this->collector, 'grant-1', PLAN, 'batch-1', [$valid, $other]))->toThrow(IntakeDenied::class)
        ->and($this->sink->batches)->toBe([])
        ->and($this->assignments->claims)->toBe([]);
})->with([
    'another device' => [SampleFixture::sample(deviceId: 43)],
    'different protocol on same resource' => [SampleFixture::sample(protocol: CollectionProtocol::Gnmi)],
    'resource from another grant tuple' => [SampleFixture::sample(resource: new ResourceId('interface', 'eth1'))],
    'resource of another kind' => [SampleFixture::sample(resource: new ResourceId('port', 'eth0'))],
    'extra labels' => [SampleFixture::sample(labels: ['peer' => 'other'])],
    'before activation' => [SampleFixture::sample(timestamp: new \DateTimeImmutable('2026-02-28T23:59:59.999999Z'))],
    'future reading' => [SampleFixture::sample(timestamp: new \DateTimeImmutable('2026-03-01T00:01:00.000001Z'))],
    'another metric' => [new Sample(
        42,
        CollectionProtocol::Snmp,
        new MetricId('interface.out_octets'),
        new ResourceId('interface', 'eth0'),
        MetricType::Counter,
        Unit::Octets,
        SampleFixture::sample()->timestamp,
        CounterValue::fromInt(1)
    )],
    'different unit' => [new Sample(
        42,
        CollectionProtocol::Snmp,
        new MetricId('interface.in_octets'),
        new ResourceId('interface', 'eth0'),
        MetricType::Counter,
        Unit::Packets,
        SampleFixture::sample()->timestamp,
        CounterValue::fromInt(1)
    )],
    'different type' => [new Sample(
        42,
        CollectionProtocol::Snmp,
        new MetricId('interface.in_octets'),
        new ResourceId('interface', 'eth0'),
        MetricType::Gauge,
        Unit::Octets,
        SampleFixture::sample()->timestamp,
        GaugeValue::fromString('1')
    )],
]);

test('a queued batch must still have a current assignment at delivery', function (string $time): void {
    $clock = new FixedClock(new \DateTimeImmutable($time));
    $intake = new IngestSamples($this->assignments, $clock, $this->sink);

    expect(fn() => $intake->accept($this->collector, 'grant-1', PLAN, 'batch-1', [SampleFixture::sample()]))->toThrow(IntakeDenied::class)
        ->and($this->sink->batches)->toBe([])
        ->and($this->assignments->claims)->toBe([]);
})->with(['2026-02-28T23:59:59Z', '2026-03-01T00:02:00Z', '2026-03-01T00:05:00Z']);

test('the intake checks for revocation on every submission and isolates assignment replay keys', function (): void {
    $samples = [SampleFixture::sample()];
    $this->intake->accept($this->collector, 'grant-1', PLAN, 'batch-1', $samples);
    expect(fn() => $this->intake->accept($this->collector, 'grant-1', PLAN, 'batch-1', $samples))->toThrow(IntakeDenied::class);

    $this->assignments->active = null;
    expect(fn() => $this->intake->accept($this->collector, 'grant-1', PLAN, 'batch-2', $samples))->toThrow(IntakeDenied::class)
        ->and($this->sink->batches)->toBe([$samples]);

    $this->assignments->active = grant('grant-2');
    $this->intake->accept($this->collector, 'grant-2', PLAN, 'batch-1', $samples);
    expect($this->assignments->claims)->toBe([['east-1', 'grant-1', 'batch-1'], ['east-1', 'grant-2', 'batch-1']]);
});

test('expiry and clock reversal during validation both block a claim', function (string $admission): void {
    $clock = $this->createStub(Clock::class);
    $clock->method('now')->willReturn($this->clock->now(), new \DateTimeImmutable($admission));
    $intake = new IngestSamples($this->assignments, $clock, $this->sink);

    expect(fn() => $intake->accept($this->collector, 'grant-1', PLAN, 'batch-1', [SampleFixture::sample(timestamp: $this->clock->now())]))->toThrow(IntakeDenied::class)
        ->and($this->sink->batches)->toBe([])
        ->and($this->assignments->claims)->toBe([]);
})->with(['lease expired' => '2026-03-01T00:02:00Z', 'clock reversed' => '2026-03-01T00:00:30Z']);

test('a failed claim cannot be treated as permission to write', function (): void {
    $assignments = $this->createStub(SampleAssignments::class);
    $assignments->method('current')->willReturn(grant());
    $assignments->method('claim')->willThrowException(new \RuntimeException('assignment store unavailable'));
    $intake = new IngestSamples($assignments, $this->clock, $this->sink);

    expect(fn() => $intake->accept($this->collector, 'grant-1', PLAN, 'batch-1', [SampleFixture::sample()]))
        ->toThrow(\RuntimeException::class, 'assignment store unavailable')
        ->and($this->sink->batches)->toBe([]);
});

test('an unknown write outcome cannot be replayed against the sink', function (): void {
    $sink = $this->createMock(SampleSink::class);
    $sink->expects($this->once())->method('accept')->willThrowException(new \RuntimeException('write outcome unknown'));
    $intake = new IngestSamples($this->assignments, $this->clock, $sink);
    $submit = fn() => $intake->accept($this->collector, 'grant-1', PLAN, 'batch-1', [SampleFixture::sample()]);

    expect($submit)->toThrow(\RuntimeException::class, 'write outcome unknown');
    expect($submit)->toThrow(IntakeDenied::class);
});

test('a server grant needs unambiguous series and a positive validity interval', function (): void {
    $start = $this->clock->now();
    $end = $start->modify('+1 minute');
    $entry = new AssignedSeries(CollectionProtocol::Snmp, new MetricId('interface.in_octets'), new ResourceId('interface', 'eth0'), MetricType::Counter, Unit::Octets);
    $new = static fn(array $series, \DateTimeImmutable $expires) => new SampleAssignment('grant-1', PLAN, 'east-1', 8, 42, $start, $expires, $series);

    expect(fn() => $new([], $end))->toThrow(InvalidTelemetryValue::class)
        ->and(fn() => $new([null], $end))->toThrow(InvalidTelemetryValue::class)
        ->and(fn() => $new([$entry, $entry], $end))->toThrow(InvalidTelemetryValue::class)
        ->and(fn() => $new([$entry], $start))->toThrow(InvalidTelemetryValue::class);
});

test('invalid workloads and malformed batches cannot reach storage', function (): void {
    expect(fn() => new AuthenticatedCollector("east-1\n", 8))->toThrow(InvalidTelemetryValue::class)
        ->and(fn() => new AuthenticatedCollector('east-1', 0))->toThrow(InvalidTelemetryValue::class)
        ->and(fn() => $this->intake->accept($this->collector, 'grant-1', PLAN, '', [SampleFixture::sample()]))->toThrow(InvalidTelemetryValue::class)
        ->and(fn() => $this->intake->accept($this->collector, 'grant-1', PLAN, 'batch-1', []))->toThrow(InvalidTelemetryValue::class)
        ->and(fn() => $this->intake->accept($this->collector, 'grant-1', PLAN, 'batch-1', [null]))->toThrow(InvalidTelemetryValue::class)
        ->and($this->sink->batches)->toBe([])
        ->and($this->assignments->claims)->toBe([]);
});
