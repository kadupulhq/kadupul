<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\Graphing\RecordSamples;

use Kadupul\Graphing\Application\Command\RecordSamples;
use Kadupul\Graphing\Application\Command\WriteGate;
use Kadupul\Graphing\Application\Port\StorageRejected;
use Kadupul\Graphing\Infrastructure\Rrd\RrdUpdateFormatter;
use Kadupul\Monitoring\Contract\BindingResolution;
use Kadupul\Monitoring\Contract\ResolutionStatus;
use Kadupul\Monitoring\Contract\RrdDataSourceType;
use Kadupul\Monitoring\Contract\StorageReference;
use Kadupul\Monitoring\Contract\WriterOwnership;
use Kadupul\Telemetry\Contract\CollectionProtocol;
use Kadupul\Telemetry\Contract\CounterValue;
use Kadupul\Telemetry\Contract\GaugeValue;
use Kadupul\Telemetry\Contract\MetricId;
use Kadupul\Telemetry\Contract\RejectionReason;
use Kadupul\Telemetry\Contract\ResourceId;
use Kadupul\Telemetry\Contract\Sample;
use Kadupul\Telemetry\Contract\SampleOutcome;
use Kadupul\Telemetry\Contract\SampleSink;
use Kadupul\Telemetry\Contract\SampleValue;
use Kadupul\Telemetry\Contract\SinkReport;
use Kadupul\Tests\Graphing\Fakes\FakeBindingCatalog;
use Kadupul\Tests\Graphing\Fakes\FakeRrdFiles;
use Kadupul\Tests\Graphing\Fakes\FixedClock;
use Kadupul\Tests\Graphing\GraphingSamples;

const DEVICE = 42;
const T = GraphingSamples::EPOCH;
const TRAFFIC = 'local-data:7';
const ERRORS = 'local-data:8';

beforeEach(function (): void {
    $this->catalog = new FakeBindingCatalog();
    $this->files = new FakeRrdFiles();
    $this->files->add(TRAFFIC, ['traffic_in' => 'COUNTER', 'traffic_out' => 'COUNTER']);
    $this->files->add(ERRORS, ['errors_in' => 'COUNTER']);
    $this->catalog->bind(DEVICE, 'interface.in_octets', 'eth0', 'traffic_in', RrdDataSourceType::Counter, TRAFFIC);
    $this->catalog->bind(DEVICE, 'interface.out_octets', 'eth0', 'traffic_out', RrdDataSourceType::Counter, TRAFFIC);
    $this->catalog->bind(DEVICE, 'interface.in_errors', 'eth0', 'errors_in', RrdDataSourceType::Counter, ERRORS);
});

test('it is a telemetry sample sink', function (): void {
    expect(sink())->toBeInstanceOf(SampleSink::class);
});

test('the write gate is closed unless opened explicitly', function (): void {
    expect((new WriteGate())->permitsWrites())->toBeFalse()
        ->and(WriteGate::disabled()->permitsWrites())->toBeFalse()
        ->and(WriteGate::enabled()->permitsWrites())->toBeTrue();
});

test('a closed gate rejects every sample before any lookup or storage access', function (): void {
    $report = sink(new WriteGate())->accept([
        in(1, T + 300),
        sample(CounterValue::fromInt(2), T + 300, 'interface.unbound'),
    ]);

    expect(reasons($report))->toBe([RejectionReason::WritesDisabled, RejectionReason::WritesDisabled])
        ->and($this->catalog->calls)->toBe([])
        ->and($this->files->log)->toBe([]);
});

test('a resolved model driven binding is written and reported accepted', function (): void {
    $report = sink()->accept([in(100, T + 300), in(200, T + 600)]);

    expect($report->allAccepted())->toBeTrue()
        ->and($this->catalog->calls)->toBe([[DEVICE, 'interface.in_octets', 'interface/eth0', 'snmp'], [DEVICE, 'interface.in_octets', 'interface/eth0', 'snmp']])
        ->and(array_merge(...array_values($this->files->updates)))->toBe([['--template', 'traffic_in', '1000000300:100', '1000000600:200']])
        ->and($this->files->lastUpdate(TRAFFIC))->toBe(T + 600);
});

dataset('unresolved', function (): iterable {
    yield 'no binding' => [ResolutionStatus::NoBinding, RejectionReason::NoBinding];
    yield 'ambiguous' => [ResolutionStatus::Ambiguous, RejectionReason::AmbiguousBinding];
    yield 'not approved' => [ResolutionStatus::NotApproved, RejectionReason::NoBinding];
});

test('an unresolved binding is rejected without touching storage', function (ResolutionStatus $status, RejectionReason $reason): void {
    $this->catalog->answer('interface.in_octets', 'eth0', new BindingResolution(
        $status,
        DEVICE,
        new MetricId('interface.in_octets'),
        new ResourceId('interface', 'eth0'),
        'snmp',
        'Binding device 42 interface/eth0 has a reason with a slash in it.',
    ));

    $report = sink()->accept([in(1, T + 300)]);

    expect(reasons($report))->toBe([$reason])
        ->and($this->files->log)->toBe([]);
})->with('unresolved');

dataset('not owned', function (): iterable {
    yield 'legacy poller' => [WriterOwnership::LegacyPoller, RejectionReason::NotOwnedByModelDriven];
    yield 'unassigned' => [WriterOwnership::Unassigned, RejectionReason::NotOwnedByModelDriven];
    yield 'conflict' => [WriterOwnership::Conflict, RejectionReason::OwnershipConflict];
});

test('a field not owned by model driven collection is never written', function (WriterOwnership $ownership, RejectionReason $reason): void {
    $this->catalog->bind(DEVICE, 'interface.in_octets', 'eth0', 'traffic_in', RrdDataSourceType::Counter, TRAFFIC, $ownership);

    $report = sink()->accept([in(1, T + 300)]);

    expect(reasons($report))->toBe([$reason])
        ->and($this->files->log)->toBe([]);
})->with('not owned');

dataset('other series', function (): iterable {
    yield 'metric' => [DEVICE, 'interface.out_octets', 'eth0', 'snmp'];
    yield 'resource' => [DEVICE, 'interface.in_octets', 'eth1', 'snmp'];
    yield 'device' => [43, 'interface.in_octets', 'eth0', 'snmp'];
    yield 'protocol' => [DEVICE, 'interface.in_octets', 'eth0', 'gnmi'];
});

test('a resolution for a different series than the sample is rejected', function (int $device, string $metric, string $identity, string $protocol): void {
    $this->catalog->answer('interface.in_octets', 'eth0', new BindingResolution(
        ResolutionStatus::Resolved,
        $device,
        new MetricId($metric),
        new ResourceId('interface', $identity),
        $protocol,
        'scripted',
        'binding-x',
        'openconfig-interfaces',
        '1.0.0',
        WriterOwnership::ModelDriven,
        'traffic_in',
        RrdDataSourceType::Counter,
        new StorageReference(TRAFFIC),
    ));

    $report = sink()->accept([in(1, T + 300)]);

    expect(reasons($report))->toBe([RejectionReason::NoBinding])
        ->and($report->outcomes()[0]->detail)->toContain('different series')
        ->and($this->files->log)->toBe([]);
})->with('other series');

test('one sink serves several devices and each sample resolves for its own device', function (): void {
    $this->files->add('local-data:9', ['traffic_in' => 'COUNTER']);
    $this->catalog->bind(43, 'interface.in_octets', 'eth0', 'traffic_in', RrdDataSourceType::Counter, 'local-data:9');

    $report = sink()->accept([
        GraphingSamples::sample(CounterValue::fromInt(1), T + 300, device: 43),
        in(2, T + 300),
        GraphingSamples::sample(CounterValue::fromInt(3), T + 300, device: 44),
        errors(4, T + 300),
    ]);

    expect(reasons($report))->toBe([null, null, RejectionReason::NoBinding, null])
        ->and($report->outcomes()[2]->detail)->toContain('device 44')
        ->and(array_column($this->catalog->calls, 0))->toBe([43, 42, 44, 42])
        ->and($this->files->updates['/srv/rrd-test/local-data_9.rrd'])->toBe([['--template', 'traffic_in', '1000000300:1']])
        ->and($this->files->updates['/srv/rrd-test/local-data_7.rrd'])->toBe([['--template', 'traffic_in', '1000000300:2']])
        ->and($this->files->lastUpdate(ERRORS))->toBe(T + 300);
});

test('a sample collected over another protocol than its binding has no binding', function (): void {
    $report = sink()->accept([GraphingSamples::sample(CounterValue::fromInt(1), T + 300, protocol: CollectionProtocol::Gnmi, source: 'snmp')]);

    expect(reasons($report))->toBe([RejectionReason::NoBinding])
        ->and($this->catalog->calls)->toBe([[DEVICE, 'interface.in_octets', 'interface/eth0', 'gnmi']])
        ->and($this->files->log)->toBe([]);
});

test('the source text is provenance only and never selects the binding', function (): void {
    $report = sink()->accept([GraphingSamples::sample(CounterValue::fromInt(1), T + 300, source: 'bogus-collector-name')]);

    expect($report->allAccepted())->toBeTrue()
        ->and($this->catalog->calls)->toBe([[DEVICE, 'interface.in_octets', 'interface/eth0', 'snmp']]);
});

test('a locator refusal rejects that files samples and other files are still written', function (): void {
    $this->files->refuseLocation(TRAFFIC, new StorageRejected(RejectionReason::StorageFailure, 'The storage reference resolves outside the configured RRD root.'));

    $report = sink()->accept([in(1, T + 300), errors(5, T + 300)]);

    expect(reasons($report))->toBe([RejectionReason::StorageFailure, null])
        ->and($report->outcomes()[0]->detail)->toBe('The storage reference resolves outside the configured RRD root.')
        ->and($this->files->lastUpdate(ERRORS))->toBe(T + 300);
});

test('a missing file is target missing', function (): void {
    $this->catalog->bind(DEVICE, 'interface.in_octets', 'eth0', 'traffic_in', RrdDataSourceType::Counter, 'local-data:99');

    expect(reasons(sink()->accept([in(1, T + 300)])))->toBe([RejectionReason::TargetMissing]);
});

test('a missing data source or a different type in the file is refused and the rest of the file is written', function (): void {
    $this->catalog->bind(DEVICE, 'interface.in_octets', 'eth0', 'traffic_gone', RrdDataSourceType::Counter, TRAFFIC);
    $this->catalog->bind(DEVICE, 'interface.in_errors', 'eth0', 'traffic_out', RrdDataSourceType::Gauge, TRAFFIC);
    $this->catalog->bind(DEVICE, 'interface.in_unicast', 'eth0', 'traffic_out', RrdDataSourceType::Counter, TRAFFIC);

    $report = sink()->accept([
        in(1, T + 300),
        sample(GaugeValue::fromString('1'), T + 300, 'interface.in_errors'),
        sample(CounterValue::fromInt(9), T + 300, 'interface.in_unicast'),
    ]);

    expect(reasons($report))->toBe([RejectionReason::TargetMissing, RejectionReason::TypeMismatch, null])
        ->and($report->outcomes()[0]->detail)->toContain('traffic_gone')
        ->and($report->outcomes()[1]->detail)->toContain('COUNTER')
        ->and(array_merge(...array_values($this->files->updates)))->toBe([['--template', 'traffic_out', '1000000300:9']]);
});

test('formatter rejections are reported in input order beside accepted samples', function (): void {
    $report = sink()->accept([
        in(1, T + 600),
        in(2, T + 600),
        errors(3, T + 300),
        in(4, 0),
    ]);

    expect(reasons($report))->toBe([null, RejectionReason::DuplicateSample, null, RejectionReason::InvalidTimestamp]);
});

test('resubmitting a batch writes nothing the second time', function (): void {
    $batch = [in(1, T + 300), in(2, T + 600), errors(3, T + 600)];
    expect(sink()->accept($batch)->allAccepted())->toBeTrue();
    $written = $this->files->updates;

    $report = sink()->accept($batch);

    expect(reasons($report))->toBe([RejectionReason::OutOfOrder, RejectionReason::DuplicateSample, RejectionReason::DuplicateSample])
        ->and($this->files->updates)->toBe($written);
});

test('rows rrdtool applied before a failing row are reported stored and the rest failed', function (): void {
    $this->files->failUpdate(TRAFFIC, 1, new StorageRejected(RejectionReason::StorageFailure, 'RRDtool update exited with status 1.'));
    // The out_octets row has another template, so it is a second call that must not run after the first fails.

    $report = sink()->accept([
        in(1, T + 300),
        in(2, T + 600),
        in(3, T + 900),
        sample(CounterValue::fromInt(4), T + 1200, 'interface.out_octets'),
        errors(5, T + 300),
    ]);

    expect(reasons($report))->toBe([null, RejectionReason::StorageFailure, RejectionReason::StorageFailure, RejectionReason::StorageFailure, null])
        ->and($report->outcomes()[1]->detail)->toBe('RRDtool update exited with status 1.')
        ->and($report->outcomes()[3]->detail)->toContain('earlier call')
        ->and($this->files->updates['/srv/rrd-test/local-data_7.rrd'])->toHaveCount(1)
        ->and($this->files->lastUpdate(TRAFFIC))->toBe(T + 300)
        ->and($this->files->lastUpdate(ERRORS))->toBe(T + 300);
});

test('an out of order refusal from rrdtool keeps its reason', function (): void {
    $this->files->failUpdate(TRAFFIC, 0, new StorageRejected(RejectionReason::OutOfOrder, 'RRDtool refused second 1000000300; the file already holds second 1000000300.'));

    $report = sink()->accept([in(1, T + 300)]);

    expect(reasons($report))->toBe([RejectionReason::OutOfOrder]);
});

test('an adapter detail carrying a path is replaced rather than leaked', function (): void {
    $this->files->refuseLocation(TRAFFIC, new StorageRejected(RejectionReason::StorageFailure, 'opening /var/lib/rra/secret.rrd failed'));

    $outcome = sink()->accept([in(1, T + 300)])->outcomes()[0];

    expect($outcome->reason)->toBe(RejectionReason::StorageFailure)
        ->and($outcome->detail)->not->toContain('/');
});

test('an empty batch yields an empty report', function (): void {
    expect(sink()->accept([]))->toHaveCount(0)
        ->and($this->files->log)->toBe([]);
});

function sink(?WriteGate $gate = null): RecordSamples
{
    return new RecordSamples(
        test()->catalog,
        $gate ?? WriteGate::enabled(),
        test()->files,
        test()->files,
        new RrdUpdateFormatter(new FixedClock(GraphingSamples::at(T + 3600))),
        test()->files,
    );
}

function in(int $value, int $seconds): Sample
{
    return sample(CounterValue::fromInt($value), $seconds, 'interface.in_octets');
}

function errors(int $value, int $seconds): Sample
{
    return sample(CounterValue::fromInt($value), $seconds, 'interface.in_errors');
}

function sample(SampleValue $value, int $seconds, string $metric): Sample
{
    return GraphingSamples::sample($value, $seconds, $metric);
}

/** @return list<RejectionReason|null> */
function reasons(SinkReport $report): array
{
    return array_map(static fn(SampleOutcome $o): ?RejectionReason => $o->reason, $report->outcomes());
}
