<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\Monitoring\MetricBinding;

use Kadupul\Monitoring\Domain\BindingConflict;
use Kadupul\Monitoring\Domain\BindingKey;
use Kadupul\Monitoring\Domain\BindingMatch;
use Kadupul\Monitoring\Domain\BindingOrigin;
use Kadupul\Monitoring\Domain\BindingProvenance;
use Kadupul\Monitoring\Domain\BindingStatus;
use Kadupul\Monitoring\Domain\BindingTransitionRejected;
use Kadupul\Monitoring\Domain\InvalidBinding;
use Kadupul\Monitoring\Domain\MatchConfidence;
use Kadupul\Monitoring\Domain\MetricBinding;
use Kadupul\Monitoring\Domain\RrdDataSourceName;
use Kadupul\Monitoring\Domain\RrdDataSourceType;
use Kadupul\Monitoring\Domain\StorageField;
use Kadupul\Telemetry\Contract\MetricId;
use Kadupul\Telemetry\Contract\ResourceId;
use Kadupul\Tests\Monitoring\BindingFixture;

test('data source names follow rrdtool rules', function (): void {
    foreach (['a', 'traffic_in', 'Traffic-In_64', str_repeat('x', 19)] as $valid) {
        expect((new RrdDataSourceName($valid))->value)->toBe($valid);
    }
    foreach (['', str_repeat('x', 20), 'traffic in', 'traffic.in', "traffic_in\n", 'trafic/in', 'é'] as $invalid) {
        expect(fn() => new RrdDataSourceName($invalid))->toThrow(function (InvalidBinding $e): void {
            expect($e->getMessage())->toContain('1 to 19');
        }, message: 'Accepted data-source name ' . json_encode($invalid));
    }
});

test('a storage field is the local data id and the data source name together', function (): void {
    $in = BindingFixture::field(7, 'traffic_in');
    $out = BindingFixture::field(7, 'traffic_out');

    expect($in->equals($out))->toBeFalse('two data sources in one RRD file are different fields')
        ->and($in->equals(BindingFixture::field(7, 'traffic_in')))->toBeTrue()
        ->and($in->equals(BindingFixture::field(8, 'traffic_in')))->toBeFalse()
        ->and($out->localDataId)->toBe($in->localDataId);

    $this->expectException(InvalidBinding::class);
    new StorageField(0, new RrdDataSourceName('traffic_in'));
});

test('the identity key is device metric resource and protocol', function (): void {
    $key = BindingFixture::key();

    expect($key->equals(BindingFixture::key()))->toBeTrue()
        ->and($key->equals(BindingFixture::key(deviceId: 43)))->toBeFalse()
        ->and($key->equals(BindingFixture::key(metric: 'interface.out_octets')))->toBeFalse()
        ->and($key->equals(BindingFixture::key(identity: 'eth1')))->toBeFalse()
        ->and($key->equals(BindingFixture::key(protocol: 'gnmi')))->toBeFalse()
        ->and(BindingFixture::key()->bindingId())->toBe($key->bindingId())
        ->and($key->bindingId())->toMatch('/^bnd-[0-9a-f]{32}$/D')
        ->and(BindingFixture::key(identity: 'eth1')->bindingId())->not->toBe($key->bindingId());
    // A resource identity may contain the separator; the id must not collide.
    expect((new BindingKey(42, new MetricId('interface.in_octets'), new ResourceId('interface', 'a'), 'snmp'))->bindingId())->not->toBe((new BindingKey(42, new MetricId('interface.in_octets'), new ResourceId('interface', 'a/b'), 'snmp'))->bindingId());
});

test('a key refuses an unknown protocol or device', function (): void {
    foreach ([[0, 'snmp'], [42, 'telnet'], [42, '']] as [$device, $protocol]) {
        expect(fn() => new BindingKey($device, new MetricId('interface.in_octets'), new ResourceId('interface', 'eth0'), $protocol))->toThrow(InvalidBinding::class, message: 'Accepted ' . $device . ' ' . $protocol);
    }
});

test('definition equality ignores lifecycle but not storage or type', function (): void {
    $binding = BindingFixture::binding();

    expect($binding->definitionEquals($binding->withStatus(BindingStatus::Approved)))->toBeTrue()
        ->and($binding->definitionEquals(BindingFixture::binding(provenance: new BindingProvenance(BindingOrigin::Operator, 'admin', new \DateTimeImmutable('2026-10-24T00:00:00Z')))))->toBeTrue()
        ->and($binding->definitionEquals(BindingFixture::binding(field: BindingFixture::field(7, 'traffic_out'))))->toBeFalse()
        ->and($binding->definitionEquals(BindingFixture::binding(type: RrdDataSourceType::Derive)))->toBeFalse()
        ->and($binding->definitionEquals(BindingFixture::binding(packVersion: '1.1.0')))->toBeFalse();
});

test('status moves only along the lifecycle', function (): void {
    $approved = BindingFixture::binding()->withStatus(BindingStatus::Approved);
    expect($approved->status)->toBe(BindingStatus::Approved)
        ->and($approved->withStatus(BindingStatus::Verified)->status)->toBe(BindingStatus::Verified);

    $this->expectException(BindingTransitionRejected::class);
    $this->expectExceptionMessage('proposed to verified');
    BindingFixture::binding()->withStatus(BindingStatus::Verified);
});

test('a binding needs a valid pack version and provenance detail', function (): void {
    foreach ([static fn() => BindingFixture::binding(packVersion: 'one'), static fn() => new BindingProvenance(BindingOrigin::LegacyDiscovered, ' ', new \DateTimeImmutable())] as $make) {
        expect(fn() => $make())->toThrow(\InvalidArgumentException::class, message: 'Accepted an invalid binding');
    }
    $provenance = new BindingProvenance(BindingOrigin::ModelDriven, 'planner', new \DateTimeImmutable('2026-10-23T16:05:00+02:00'));
    expect($provenance->recordedAt->format(DATE_ATOM))->toBe('2026-10-23T14:05:00+00:00');
});

test('only a confirmed match can bind', function (): void {
    $field = BindingFixture::field(7, 'traffic_in');
    $confirmed = new BindingMatch(MatchConfidence::Confirmed, ['ifName eth0 matches'], $field, RrdDataSourceType::Counter);

    expect($confirmed->canBind())->toBeTrue();
    foreach ([MatchConfidence::Ambiguous, MatchConfidence::Heuristic, MatchConfidence::None] as $confidence) {
        expect((new BindingMatch($confidence, ['why'], null, null))->canBind())->toBeFalse($confidence->value);
    }

    $this->expectException(InvalidBinding::class);
    new BindingMatch(MatchConfidence::Confirmed, ['no field'], null, null);
});

test('a match always explains itself', function (): void {
    $this->expectException(InvalidBinding::class);
    new BindingMatch(MatchConfidence::None, [], null, null);
});

dataset('replacements', function (): iterable {
    $proposed = BindingFixture::binding();
    $approved = $proposed->withStatus(BindingStatus::Approved);
    $rejected = $proposed->withStatus(BindingStatus::Rejected);
    $other = BindingFixture::binding(field: BindingFixture::field(8, 'traffic_in'));

    yield 'the same binding again' => [$approved, $approved, null];
    yield 'one step along the lifecycle' => [$proposed, $approved, null];
    yield 'a stale copy undoing a rejection' => [$rejected, $approved, BindingTransitionRejected::class];
    yield 'a stale copy undoing an approval' => [$approved, $proposed, BindingTransitionRejected::class];
    yield 'a new definition over a live binding' => [$approved, $other, BindingConflict::class];
    yield 'a new definition over a proposed binding' => [$proposed, $other, BindingConflict::class];
    yield 'a new proposal over a rejected definition' => [$rejected, $other, null];
    yield 'a new definition approved without a proposal' => [$rejected, $other->withStatus(BindingStatus::Approved), BindingConflict::class];
    yield 'another key' => [$proposed, BindingFixture::binding(key: BindingFixture::key(identity: 'eth1')), InvalidBinding::class];
});

test('a stored binding is replaced only along its lifecycle', function (MetricBinding $stored, MetricBinding $replacement, ?string $refusal): void {
    if ($refusal !== null) {
        $this->expectException($refusal);
        $this->expectExceptionMessage($stored->key->bindingId());
    }
    $replacement->assertMayReplace($stored);
    expect($refusal)->toBeNull();
})->with('replacements');

test('the binding carries the expected data source type', function (): void {
    $binding = BindingFixture::binding(type: RrdDataSourceType::Gauge);

    expect($binding->expectedType)->toBe(RrdDataSourceType::Gauge)
        ->and($binding->expectedType->value)->toBe('GAUGE')
        ->and($binding->lastVerifiedAt)->toBeNull()
        ->and($binding->packName)->toBe('openconfig-interfaces');
});
