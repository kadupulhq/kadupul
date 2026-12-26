<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\Graphing\RecordSamplesRrdIntegration;

use Kadupul\Graphing\Application\Command\RecordSamples;
use Kadupul\Graphing\Application\Command\WriteGate;
use Kadupul\Graphing\Infrastructure\Rrd\ConfiguredRootTargetLocator;
use Kadupul\Graphing\Infrastructure\Rrd\RrdtoolInspector;
use Kadupul\Graphing\Infrastructure\Rrd\RrdtoolProcess;
use Kadupul\Graphing\Infrastructure\Rrd\RrdtoolUpdater;
use Kadupul\Graphing\Infrastructure\Rrd\RrdUpdateFormatter;
use Kadupul\Monitoring\Contract\RrdDataSourceType;
use Kadupul\Monitoring\Contract\WriterOwnership;
use Kadupul\Telemetry\Contract\AbsoluteValue;
use Kadupul\Telemetry\Contract\CounterValue;
use Kadupul\Telemetry\Contract\DeriveValue;
use Kadupul\Telemetry\Contract\GaugeValue;
use Kadupul\Telemetry\Contract\RejectionReason;
use Kadupul\Telemetry\Contract\Sample;
use Kadupul\Telemetry\Contract\SampleOutcome;
use Kadupul\Telemetry\Contract\SampleValue;
use Kadupul\Telemetry\Contract\SinkReport;
use Kadupul\Telemetry\Contract\UnknownValue;
use Kadupul\Tests\Graphing\Fakes\FakeBindingCatalog;
use Kadupul\Tests\Graphing\Fakes\FixedClock;
use Kadupul\Tests\Graphing\GraphingSamples;
use Kadupul\Tests\Graphing\TemporaryRrdRoot;

// RecordSamples with the real rrdtool adapters against RRD files created in
// a temporary directory. Each refusal is checked against the file itself:
// its bytes, modification time and rrdtool lastupdate must not change.

const DEVICE = 42;
/** A multiple of the 300-second step, so each row closes exactly one interval and fetched rates are exact. */
const T = 1000000200;

beforeEach(function (): void {
    $this->rrdtool = TemporaryRrdRoot::rrdtoolOrSkip($this);
    $this->root = TemporaryRrdRoot::create();
    $this->outside = TemporaryRrdRoot::create();
    $this->traffic = $this->root->createRrd($this->rrdtool, 'device_42/traffic_7.rrd', [
        'DS:traffic_in:COUNTER:600:0:U',
        'DS:temp:GAUGE:600:U:U',
        'DS:delta:DERIVE:600:U:U',
        'DS:events:ABSOLUTE:600:0:U',
    ], T - 300);
    $this->errors = $this->root->createRrd($this->rrdtool, 'device_42/errors_8.rrd', ['DS:in_errors:COUNTER:600:0:U', 'DS:out_errors:COUNTER:600:0:U'], T - 300);
    $this->root->createRrd($this->rrdtool, 'device_42/capped_12.rrd', ['DS:traffic_in:COUNTER:600:0:1000000'], T - 300);
    $this->escaped = $this->outside->createRrd($this->rrdtool, 'outside.rrd', ['DS:traffic_in:COUNTER:600:0:U'], T - 300);
    $this->root->symlink($this->escaped, 'device_42/escape_11.rrd');

    $this->catalog = new FakeBindingCatalog();
    bind('interface.in_octets', 'traffic_in', RrdDataSourceType::Counter, 'local-data:7');
    bind('interface.temperature', 'temp', RrdDataSourceType::Gauge, 'local-data:7');
    bind('interface.queue_delta', 'delta', RrdDataSourceType::Derive, 'local-data:7');
    bind('interface.drops', 'events', RrdDataSourceType::Absolute, 'local-data:7');
    bind('interface.in_errors', 'in_errors', RrdDataSourceType::Counter, 'local-data:8');
    bind('interface.out_errors', 'out_errors', RrdDataSourceType::Counter, 'local-data:8');
});

afterEach(function (): void {
    if (isset($this->root)) {
        $this->root->remove();
        $this->outside->remove();
    }
});

test('each data source type is written and confirmed by lastupdate', function (): void {
    $report = sink()->accept([
        sample(CounterValue::fromInt(1000), T, 'interface.in_octets'),
        sample(GaugeValue::fromString('-12.5'), T, 'interface.temperature'),
        sample(DeriveValue::fromInt(-40), T, 'interface.queue_delta'),
        sample(AbsoluteValue::fromInt(7), T, 'interface.drops'),
    ]);

    expect($report->allAccepted())->toBeTrue(describeOf($report))
        ->and($this->root->lastUpdate($this->rrdtool, $this->traffic))->toBe([T, ['traffic_in' => '1000', 'temp' => '-12.5', 'delta' => '-40', 'events' => '7']]);
});

test('a 64 bit counter above2 to 53 is accepted exactly', function (): void {
    // rrdtool keeps the raw text of the last reading (last_ds) exactly as
    // given, which lastupdate prints, and computes COUNTER deltas from the
    // decimal strings. The rates it stores are doubles. Both readings lie
    // between 2^64 - 4096 and 2^64, where a double cannot tell them apart;
    // a float conversion would have produced a rate of 0, not 1.
    $report = sink()->accept([
        sample(CounterValue::fromString('18446744073709551000'), T, 'interface.in_octets'),
        sample(CounterValue::fromString('18446744073709551300'), T + 300, 'interface.in_octets'),
    ]);

    expect($report->allAccepted())->toBeTrue(describeOf($report))
        ->and($this->root->lastUpdate($this->rrdtool, $this->traffic)[1]['traffic_in'])->toBe('18446744073709551300')
        ->and(rates($this->traffic, T + 300, T + 300))->toBe([[T + 300, '1.0000000000e+00']]);
});

test('an unknown reading is stored as u not zero', function (): void {
    $report = sink()->accept([sample(UnknownValue::instance(), T, 'interface.in_octets')]);

    expect($report->allAccepted())->toBeTrue(describeOf($report))
        ->and($this->root->lastUpdate($this->rrdtool, $this->traffic)[1]['traffic_in'])->toBe('U');
});

test('a counter reset is left to rrdtool and stores no negative rate', function (): void {
    // The data source caps the rate at 1000000 per second. rrdtool treats
    // the drop from 2000 to 500 as a 32-bit wrap; the implied rate exceeds
    // the cap, so the interval is stored as unknown rather than negative.
    bind('interface.in_octets', 'traffic_in', RrdDataSourceType::Counter, 'local-data:12');

    $report = sink()->accept([
        sample(CounterValue::fromInt(1000), T, 'interface.in_octets'),
        sample(CounterValue::fromInt(2000), T + 300, 'interface.in_octets'),
        sample(CounterValue::fromInt(500), T + 600, 'interface.in_octets'),
        sample(CounterValue::fromInt(1500), T + 900, 'interface.in_octets'),
    ]);

    expect($report->allAccepted())->toBeTrue(describeOf($report))
        ->and(rates($this->root->path . '/device_42/capped_12.rrd', T + 300, T + 900))->toBe([[T + 300, '3.3333333333e+00'], [T + 600, 'nan'], [T + 900, '3.3333333333e+00']]);
});

test('several data sources of one file share a row', function (): void {
    $report = sink()->accept([
        sample(CounterValue::fromInt(3), T, 'interface.in_errors'),
        sample(CounterValue::fromInt(4), T, 'interface.out_errors'),
    ]);

    expect($report->allAccepted())->toBeTrue(describeOf($report))
        ->and($this->root->lastUpdate($this->rrdtool, $this->errors))->toBe([T, ['in_errors' => '3', 'out_errors' => '4']]);
});

test('a binding expecting another type is rejected before any write', function (): void {
    bind('interface.in_octets', 'traffic_in', RrdDataSourceType::Gauge, 'local-data:7');

    assertUntouched($this->traffic, fn(): SinkReport => expectReasons(
        [RejectionReason::TypeMismatch],
        [sample(GaugeValue::fromString('1'), T, 'interface.in_octets')],
    ));
});

test('a missing file and a missing data source are target missing', function (): void {
    bind('interface.in_octets', 'traffic_in', RrdDataSourceType::Counter, 'local-data:9');
    bind('interface.in_errors', 'absent_ds', RrdDataSourceType::Counter, 'local-data:8');

    assertUntouched($this->errors, fn(): SinkReport => expectReasons(
        [RejectionReason::TargetMissing, RejectionReason::TargetMissing],
        [sample(CounterValue::fromInt(1), T, 'interface.in_octets'), sample(CounterValue::fromInt(1), T, 'interface.in_errors')],
    ));
    expect($this->root->path . '/device_42/missing_9.rrd')->not->toBeFile();
});

test('invalid timestamps are rejected without writing', function (): void {
    assertUntouched($this->traffic, fn(): SinkReport => expectReasons(
        [RejectionReason::InvalidTimestamp, RejectionReason::InvalidTimestamp],
        [sample(CounterValue::fromInt(1), 0, 'interface.in_octets'), sample(CounterValue::fromInt(1), T + 90000, 'interface.in_octets')],
    ));
});

test('out of order and duplicate samples are rejected without writing', function (): void {
    expect(sink()->accept([sample(CounterValue::fromInt(5), T + 600, 'interface.in_octets')])->allAccepted())->toBeTrue();

    assertUntouched($this->traffic, fn(): SinkReport => expectReasons(
        [RejectionReason::OutOfOrder, RejectionReason::DuplicateSample],
        [sample(CounterValue::fromInt(1), T + 300, 'interface.in_octets'), sample(CounterValue::fromInt(6), T + 600, 'interface.in_octets')],
    ));
});

test('resubmitting the same batch does not write twice', function (): void {
    $batch = [
        sample(CounterValue::fromInt(1), T, 'interface.in_errors'),
        sample(CounterValue::fromInt(2), T + 300, 'interface.in_errors'),
        sample(CounterValue::fromInt(9), T + 300, 'interface.out_errors'),
    ];
    expect(sink()->accept($batch)->allAccepted())->toBeTrue();

    assertUntouched($this->errors, fn(): SinkReport => expectReasons(
        [RejectionReason::OutOfOrder, RejectionReason::DuplicateSample, RejectionReason::DuplicateSample],
        $batch,
    ));
});

test('an rrdtool update failure is a storage failure without the path', function (): void {
    // Readable but not writable: inspection succeeds and the update itself fails.
    chmod($this->traffic, 0444);
    if (is_writable($this->traffic)) {
        $this->markTestSkipped('Running as a user who can write read-only files, such as root; the update failure cannot be provoked this way.');
    }

    $report = assertUntouched($this->traffic, fn(): SinkReport => expectReasons(
        [RejectionReason::StorageFailure],
        [sample(CounterValue::fromInt(1), T, 'interface.in_octets')],
    ));

    expect($report->outcomes()[0]->detail)->toContain('rrdtool update exited with status')
        ->and($report->outcomes()[0]->detail)->not->toContain($this->root->path);
});

test('traversal and symlink escapes are refused and the outside file is untouched', function (): void {
    bind('interface.in_octets', 'traffic_in', RrdDataSourceType::Counter, 'local-data:10');
    bind('interface.in_errors', 'traffic_in', RrdDataSourceType::Counter, 'local-data:11');

    assertUntouched($this->escaped, fn(): SinkReport => expectReasons(
        [RejectionReason::StorageFailure, RejectionReason::StorageFailure],
        [sample(CounterValue::fromInt(1), T, 'interface.in_octets'), sample(CounterValue::fromInt(1), T, 'interface.in_errors')],
    ));
});

test('a closed write gate leaves the file untouched', function (): void {
    assertUntouched($this->traffic, fn(): SinkReport => expectReasons(
        [RejectionReason::WritesDisabled],
        [sample(CounterValue::fromInt(1), T, 'interface.in_octets')],
        new WriteGate(),
    ));
});

test('legacy owned and conflicting fields are never written', function (): void {
    bind('interface.in_octets', 'traffic_in', RrdDataSourceType::Counter, 'local-data:7', WriterOwnership::LegacyPoller);
    bind('interface.temperature', 'temp', RrdDataSourceType::Gauge, 'local-data:7', WriterOwnership::Conflict);

    assertUntouched($this->traffic, fn(): SinkReport => expectReasons(
        [RejectionReason::NotOwnedByModelDriven, RejectionReason::OwnershipConflict],
        [sample(CounterValue::fromInt(1), T, 'interface.in_octets'), sample(GaugeValue::fromString('1'), T, 'interface.temperature')],
    ));
});

function sink(?WriteGate $gate = null): RecordSamples
{
    $process = new RrdtoolProcess(test()->rrdtool);

    return new RecordSamples(
        test()->catalog,
        $gate ?? WriteGate::enabled(),
        new ConfiguredRootTargetLocator(test()->root->path, [
            7 => 'device_42/traffic_7.rrd',
            8 => 'device_42/errors_8.rrd',
            9 => 'device_42/missing_9.rrd',
            10 => '../' . basename(test()->outside->path) . '/outside.rrd',
            11 => 'device_42/escape_11.rrd',
            12 => 'device_42/capped_12.rrd',
        ]),
        new RrdtoolInspector($process),
        new RrdUpdateFormatter(new FixedClock(GraphingSamples::at(T + 3600))),
        new RrdtoolUpdater($process),
    );
}

function bind(string $metric, string $name, RrdDataSourceType $type, string $storage, WriterOwnership $ownership = WriterOwnership::ModelDriven): void
{
    test()->catalog->bind(DEVICE, $metric, 'eth0', $name, $type, $storage, $ownership);
}

function sample(SampleValue $value, int $seconds, string $metric): Sample
{
    return GraphingSamples::sample($value, $seconds, $metric);
}

/**
 * @param list<RejectionReason|null> $reasons
 * @param list<Sample> $samples
 */
function expectReasons(array $reasons, array $samples, ?WriteGate $gate = null): SinkReport
{
    $report = sink($gate)->accept($samples);
    expect(array_map(static fn(SampleOutcome $o): ?RejectionReason => $o->reason, $report->outcomes()))->toBe($reasons, describeOf($report));

    return $report;
}

/** @param \Closure(): SinkReport $act */
function assertUntouched(string $file, \Closure $act): SinkReport
{
    // Any rrdtool update rewrites the header's last-update field, so the hash
    // proves no write even where modification times have one-second resolution.
    $before = fingerprint($file);
    $report = $act();
    expect(fingerprint($file))->toBe($before);

    return $report;
}

/** @return array{string, int|false, array{int, array<string, string>}} */
function fingerprint(string $file): array
{
    clearstatcache(true, $file);

    return [(string) hash_file('sha256', $file), filemtime($file), test()->root->lastUpdate(test()->rrdtool, $file)];
}

/** @return list<array{int, string}> the traffic_in rate of each interval ending in the range */
function rates(string $file, int $from, int $to): array
{
    $rates = [];
    foreach (test()->root->fetch(test()->rrdtool, $file, $from - 300, $to) as [$second, $values]) {
        if ($second >= $from && $second <= $to) {
            $rates[] = [$second, $values[0]];
        }
    }

    return $rates;
}

function describeOf(SinkReport $report): string
{
    return implode('; ', array_map(static fn(SampleOutcome $o): string => ($o->reason?->name ?? 'accepted') . ' ' . $o->detail, $report->outcomes()));
}
