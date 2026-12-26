<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\Graphing\ModelDrivenRrdWriteWorkflow;

use Kadupul\Graphing\Application\Command\RecordSamples;
use Kadupul\Graphing\Application\Command\WriteGate;
use Kadupul\Graphing\Infrastructure\Rrd\ConfiguredRootTargetLocator;
use Kadupul\Graphing\Infrastructure\Rrd\RrdtoolInspector;
use Kadupul\Graphing\Infrastructure\Rrd\RrdtoolProcess;
use Kadupul\Graphing\Infrastructure\Rrd\RrdtoolUpdater;
use Kadupul\Graphing\Infrastructure\Rrd\RrdUpdateFormatter;
use Kadupul\Monitoring\Application\ResolveBinding;
use Kadupul\Monitoring\Domain\BindingStatus;
use Kadupul\Monitoring\Domain\WriterOwnership;
use Kadupul\Monitoring\Infrastructure\Persistence\InMemoryBindingRepository;
use Kadupul\Monitoring\Infrastructure\Persistence\WriterOwnershipRegistry;
use Kadupul\Telemetry\Contract\CollectionProtocol;
use Kadupul\Telemetry\Contract\CounterValue;
use Kadupul\Telemetry\Contract\CounterWidth;
use Kadupul\Telemetry\Contract\MetricId;
use Kadupul\Telemetry\Contract\MetricType;
use Kadupul\Telemetry\Contract\RejectionReason;
use Kadupul\Telemetry\Contract\ResourceId;
use Kadupul\Telemetry\Contract\Sample;
use Kadupul\Telemetry\Contract\SampleOutcome;
use Kadupul\Telemetry\Contract\SampleSink;
use Kadupul\Telemetry\Contract\Unit;
use Kadupul\Tests\Graphing\Fakes\FixedClock;
use Kadupul\Tests\Graphing\GraphingSamples;
use Kadupul\Tests\Graphing\TemporaryRrdRoot;
use Kadupul\Tests\Monitoring\BindingFixture;
use Kadupul\Tests\Monitoring\Fakes\FixedWriterOwnershipProbe;

// The write half of the model-driven workflow, end to end with fakes only
// where no production code exists: a simulated gNMI notification becomes a
// normalized Telemetry sample, goes into the SampleSink, is resolved by
// Monitoring's real binding resolution and ownership registry, is formatted,
// and lands in a real RRD file in a temporary directory. No protocol client
// exists; the notification-to-sample translation lives only in this test.

const DEVICE = 42;
const T = 1000000200;

beforeEach(function (): void {
    $this->rrdtool = TemporaryRrdRoot::rrdtoolOrSkip($this);
    $this->root = TemporaryRrdRoot::create();
});

afterEach(function (): void {
    if (isset($this->root)) {
        $this->root->remove();
    }
});

test('given an approved model driven binding when a gnmi counter is sunk then the rrd file holds the exact value', function (): void {
    // Given an RRD file whose traffic_in field model-driven collection has
    // claimed, and whose traffic_out field the legacy poller still writes.
    $file = $this->root->createRrd($this->rrdtool, 'device_42/traffic_7.rrd', ['DS:traffic_in:COUNTER:600:0:U', 'DS:traffic_out:COUNTER:600:0:U'], T - 300);
    $bindings = new InMemoryBindingRepository();
    $legacy = new FixedWriterOwnershipProbe();
    $owners = new WriterOwnershipRegistry($legacy);
    $in = BindingFixture::binding(BindingFixture::key(DEVICE, 'interface.in_octets', 'eth0', 'gnmi'), BindingFixture::field(7, 'traffic_in'));
    $out = BindingFixture::binding(BindingFixture::key(DEVICE, 'interface.out_octets', 'eth0', 'gnmi'), BindingFixture::field(7, 'traffic_out'));
    $bindings->save($in->withStatus(BindingStatus::Approved));
    $bindings->save($out->withStatus(BindingStatus::Approved));
    $legacy->owners[$out->field->toString()] = WriterOwnership::LegacyPoller;
    $owners->claim($in->field);
    $sink = sink(new ResolveBinding($bindings, $owners));

    // When two gNMI notifications are translated to samples and sunk.
    $report = $sink->accept([
        fromNotification(['path' => 'interfaces/interface[name=eth0]/state/counters/in-octets', 'timestamp' => (T) . '000000000', 'uint_val' => '18446744073709551000']),
        fromNotification(['path' => 'interfaces/interface[name=eth0]/state/counters/out-octets', 'timestamp' => (T) . '000000000', 'uint_val' => '5']),
    ]);

    // Then the claimed field holds the exact 64-bit reading and the legacy field is untouched.
    expect(array_map(static fn(SampleOutcome $o): ?RejectionReason => $o->reason, $report->outcomes()))->toBe([null, RejectionReason::NotOwnedByModelDriven])
        ->and($this->root->lastUpdate($this->rrdtool, $file))->toBe([T, ['traffic_in' => '18446744073709551000', 'traffic_out' => 'U']]);
});

test('given two devices in one batch when sunk then each resolves its own binding and a wrong protocol resolves nothing', function (): void {
    // Given gNMI bindings for eth0 on two devices, each into its own file.
    $first = $this->root->createRrd($this->rrdtool, 'device_42/traffic_7.rrd', ['DS:traffic_in:COUNTER:600:0:U'], T - 300);
    $second = $this->root->createRrd($this->rrdtool, 'device_43/traffic_8.rrd', ['DS:traffic_in:COUNTER:600:0:U'], T - 300);
    $bindings = new InMemoryBindingRepository();
    $owners = new WriterOwnershipRegistry(new FixedWriterOwnershipProbe());
    foreach ([[DEVICE, 7], [43, 8]] as [$device, $localDataId]) {
        $binding = BindingFixture::binding(BindingFixture::key($device, 'interface.in_octets', 'eth0', 'gnmi'), BindingFixture::field($localDataId, 'traffic_in'));
        $bindings->save($binding->withStatus(BindingStatus::Approved));
        $owners->claim($binding->field);
    }
    $sink = sink(new ResolveBinding($bindings, $owners));
    $notification = static fn(string $value): array => ['path' => 'interfaces/interface[name=eth0]/state/counters/in-octets', 'timestamp' => (T) . '000000000', 'uint_val' => $value];

    // When one batch carries a reading for each device and an SNMP reading
    // whose provenance text claims gNMI.
    $report = $sink->accept([
        fromNotification($notification('43000'), 43),
        fromNotification($notification('42000')),
        fromNotification($notification('99'), protocol: CollectionProtocol::Snmp),
    ]);

    // Then outcomes keep input order, each file holds its own device's value, and the SNMP reading is refused.
    expect(array_map(static fn(SampleOutcome $o): ?RejectionReason => $o->reason, $report->outcomes()))->toBe([null, null, RejectionReason::NoBinding])
        ->and($this->root->lastUpdate($this->rrdtool, $first))->toBe([T, ['traffic_in' => '42000']])
        ->and($this->root->lastUpdate($this->rrdtool, $second))->toBe([T, ['traffic_in' => '43000']]);
});

function sink(ResolveBinding $catalog): SampleSink
{
    $process = new RrdtoolProcess(test()->rrdtool);

    return new RecordSamples(
        $catalog,
        WriteGate::enabled(),
        new ConfiguredRootTargetLocator(test()->root->path, [7 => 'device_42/traffic_7.rrd', 8 => 'device_43/traffic_8.rrd']),
        new RrdtoolInspector($process),
        new RrdUpdateFormatter(new FixedClock(GraphingSamples::at(T + 60))),
        new RrdtoolUpdater($process),
    );
}

/** @param array{path: string, timestamp: string, uint_val: string} $notification */
function fromNotification(array $notification, int $device = DEVICE, CollectionProtocol $protocol = CollectionProtocol::Gnmi): Sample
{
    preg_match('~\Ainterfaces/interface\[name=([^\]]+)\]/state/counters/(in|out)-octets\z~', $notification['path'], $m);
    $nanoseconds = $notification['timestamp'];
    $instant = \DateTimeImmutable::createFromFormat('U.u', substr($nanoseconds, 0, -9) . '.' . substr($nanoseconds, -9, 6), new \DateTimeZone('UTC'));
    expect($instant)->not->toBeFalse();

    return new Sample(
        $device,
        $protocol,
        new MetricId('interface.' . $m[2] . '_octets'),
        new ResourceId('interface', $m[1]),
        MetricType::Counter,
        Unit::Octets,
        $instant,
        CounterValue::fromString($notification['uint_val']),
        source: 'gnmi',
        counterWidth: CounterWidth::Bits64,
    );
}
