<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\Monitoring\LegacyDataSourceDiscovery;

use Kadupul\Monitoring\Application\MonitoringPlanner;
use Kadupul\Monitoring\Application\RegisterBinding;
use Kadupul\Monitoring\Domain\BindingKey;
use Kadupul\Monitoring\Domain\BindingOrigin;
use Kadupul\Monitoring\Domain\BindingStatus;
use Kadupul\Monitoring\Domain\MatchConfidence;
use Kadupul\Monitoring\Domain\Overlap;
use Kadupul\Monitoring\Domain\OwnershipClaimRefused;
use Kadupul\Monitoring\Domain\RrdDataSourceType;
use Kadupul\Monitoring\Domain\WriterOwnership;
use Kadupul\Monitoring\Infrastructure\Legacy\IdentityConcern;
use Kadupul\Monitoring\Infrastructure\Legacy\LegacyDataSource;
use Kadupul\Monitoring\Infrastructure\Legacy\LegacyDataSourceDiscovery;
use Kadupul\Monitoring\Infrastructure\Legacy\LegacyExistingMonitoring;
use Kadupul\Monitoring\Infrastructure\Persistence\InMemoryBindingRepository;
use Kadupul\Monitoring\Infrastructure\Persistence\WriterOwnershipRegistry;
use Kadupul\Telemetry\Contract\MetricId;
use Kadupul\Telemetry\Contract\ResourceId;
use Kadupul\Tests\Monitoring\BindingFixture;
use Kadupul\Tests\Monitoring\LegacyMonitoringFixture;
use Kadupul\Tests\Monitoring\PlanningFixture;

// Runs against SQLite (LegacyMonitoringFixture); MariaDB/MySQL are not exercised.

beforeEach(function (): void {
    $this->fixture = new LegacyMonitoringFixture();
    $this->discovery = new LegacyDataSourceDiscovery($this->fixture->connection);
    $this->existing = new LegacyExistingMonitoring($this->discovery);
});

test('discovery reads one devices data sources with fields writers and graphs', function (): void {
    $sources = $this->discovery->dataSources(42);

    expect(array_map(static fn(LegacyDataSource $s): int => $s->localDataId, $sources))->toBe([10, 11, 12, 13, 14, 15, 17]);
    $traffic = $sources[0];
    expect($traffic->deviceId)->toBe(42)
        ->and($traffic->dataQueryId)->toBe(1)
        ->and($traffic->index)->toBe('1')
        ->and($traffic->protocol)->toBe('snmp')
        ->and($traffic->resourceHints)->toBe(['ifDescr' => 'Ethernet0', 'ifIndex' => '1', 'ifName' => 'eth0'])
        ->and($traffic->pathPlaceholder)->toBe('<path_rra>/core-sw-01_traffic_in_10.rrd')
        ->and($traffic->graphIds)->toBe([100])
        ->and(array_map(static fn($f): array => [$f->name, $f->type, $f->legacyWriter], $traffic->fields))->toBe([['traffic_in', RrdDataSourceType::Counter, true], ['traffic_out', RrdDataSourceType::Counter, true]]);
    expect($sources[1]->fields[0]->legacyWriter)->toBeFalse('errors_in has no poller_item row')
        ->and($sources[1]->fields[0]->type)->toBe(RrdDataSourceType::Derive)
        ->and($sources[4]->resourceHints)->toBe([], 'a cache row that is no longer present is not a hint');
});

test('a multi output script writer covers every field of its file', function (): void {
    $script = $this->discovery->dataSources(42)[6];

    expect($script->dataQueryId)->toBe(0)
        ->and($script->protocol)->toBe('legacy')
        ->and(array_map(static fn($f): array => [$f->name, $f->legacyWriter], $script->fields))->toBe([['load_1min', true], ['load_5min', true]])
        ->and($script->fields[0]->type)->toBe(RrdDataSourceType::Gauge);
});

test('discovery only selects with bound parameters and changes nothing', function (): void {
    $before = $this->fixture->snapshot();
    $this->fixture->statements = [];

    $this->discovery->dataSources(42);
    $this->discovery->identityConcerns(42);
    $this->discovery->ownership(BindingFixture::field(10, 'traffic_in'));
    $this->existing->monitoredSeries(42);
    $this->existing->match(BindingFixture::key());
    $statements = $this->fixture->statements;

    expect($statements)->not->toBe([]);
    foreach ($statements as $sql) {
        expect($sql)->toMatch('/\A\s*SELECT\s/i')
            ->not->toMatch('/\b42\b|traffic_in/', 'values are bound, not interpolated');
    }
    expect($this->fixture->snapshot())->toBe($before);
});

test('unreliable identities are exported', function (): void {
    $concerns = array_map(static fn(IdentityConcern $c): string => $c->localDataId . ' ' . $c->kind, $this->discovery->identityConcerns(42));

    expect($concerns)->toBe([
        '10 multiple_fields_per_rrd',
        '11 no_poller_item',
        '12 duplicate_resource_name',
        '13 duplicate_resource_name',
        '14 reindexed_snmp_index',
        '15 reindexed_snmp_index',
        '17 multiple_fields_per_rrd',
    ])
        ->and($this->discovery->identityConcerns(42)[2]->detail)->toContain('dup');
});

test('every existing legacy field defaults to the legacy poller', function (): void {
    expect($this->discovery->ownership(BindingFixture::field(10, 'traffic_in')))->toBe(WriterOwnership::LegacyPoller)
        ->and($this->discovery->ownership(BindingFixture::field(11, 'errors_in')))->toBe(WriterOwnership::LegacyPoller, 'no poller_item row is still a legacy data source')
        ->and($this->discovery->ownership(BindingFixture::field(10, 'missing')))->toBe(WriterOwnership::Unassigned)
        ->and($this->discovery->ownership(BindingFixture::field(999, 'traffic_in')))->toBe(WriterOwnership::Unassigned);

    $this->expectException(OwnershipClaimRefused::class);
    (new WriterOwnershipRegistry($this->discovery))->claim(BindingFixture::field(11, 'errors_in'));
});

test('confirmed needs device resource identity and field semantics to agree', function (): void {
    foreach ([['eth0', 'ifName'], ['Ethernet0', 'ifDescr'], ['1', 'ifIndex']] as [$identity, $via]) {
        $match = $this->existing->match(BindingFixture::key(identity: $identity));
        expect($match->confidence)->toBe(MatchConfidence::Confirmed, $identity)
            ->and($match->field?->equals(BindingFixture::field(10, 'traffic_in')))->toBeTrue($identity)
            ->and($match->type)->toBe(RrdDataSourceType::Counter)
            ->and(implode(' ', $match->reasons))->toContain($via);
    }
    $out = $this->existing->match(BindingFixture::key(metric: 'interface.out_octets'));
    expect($out->field?->equals(BindingFixture::field(10, 'traffic_out')))->toBeTrue()
        ->and($this->existing->match(BindingFixture::key(metric: 'interface.in_errors', identity: 'eth1'))->confidence)->toBe(MatchConfidence::Confirmed);
});

test('duplicate names are ambiguous and name only evidence is heuristic', function (): void {
    $cases = [
        'two interfaces named dup' => [BindingFixture::key(identity: 'dup'), MatchConfidence::Ambiguous],
        'cache row gone after a reindex' => [BindingFixture::key(identity: 'old0'), MatchConfidence::Heuristic],
        'index only, field name resembles the metric' => [BindingFixture::key(identity: '9'), MatchConfidence::Heuristic],
        'no field carries the metric' => [BindingFixture::key(metric: 'interface.out_errors'), MatchConfidence::None],
        'other device' => [BindingFixture::key(deviceId: 43), MatchConfidence::None],
        'unknown resource kind' => [new BindingKey(42, new MetricId('interface.in_octets'), new ResourceId('power_supply', 'psu1'), 'snmp'), MatchConfidence::None],
    ];
    foreach ($cases as $name => [$key, $expected]) {
        $match = $this->existing->match($key);
        expect($match->confidence)->toBe($expected, $name . ': ' . implode('; ', $match->reasons))
            ->and($match->canBind())->toBeFalse($name);
    }
    expect(implode(' ', $this->existing->match(BindingFixture::key(identity: 'dup'))->reasons))->toContain('12')
        ->and(implode(' ', $this->existing->match(BindingFixture::key(identity: 'dup'))->reasons))->toContain('13');
});

test('only a confirmed match is registered as a binding', function (): void {
    $bindings = new InMemoryBindingRepository();
    $register = new RegisterBinding($bindings);
    $at = new \DateTimeImmutable('2026-10-23T14:05:00Z');

    $binding = $register->discovered(BindingFixture::key(), 'openconfig-interfaces', '1.0.0', $this->existing->match(BindingFixture::key()), $at);
    expect(fn() => $register->discovered(BindingFixture::key(identity: 'dup'), 'openconfig-interfaces', '1.0.0', $this->existing->match(BindingFixture::key(identity: 'dup')), $at))->toThrow(\InvalidArgumentException::class, message: 'An ambiguous match was bound');

    expect($binding->status)->toBe(BindingStatus::Proposed)
        ->and($binding->provenance->origin)->toBe(BindingOrigin::LegacyDiscovered)
        ->and($bindings->forDevice(42))->toHaveCount(1)
        ->and((new WriterOwnershipRegistry($this->discovery))->ownership($binding->field))->toBe(WriterOwnership::LegacyPoller);
});

test('the planner reports legacy overlaps from the real adapter', function (): void {
    $proposal = (new MonitoringPlanner($this->existing))->plan(PlanningFixture::request([PlanningFixture::ifMib()]));

    $overlaps = array_map(static fn(Overlap $o): string => $o->resource->toString() . ' ' . $o->metric->toString() . ' ' . $o->existingOrigin . ' ' . $o->existingProtocol, $proposal->overlaps);
    expect($overlaps)->toBe([
        'interface/eth0 interface.in_octets legacy:data-source/10:traffic_in snmp',
        'interface/eth0 interface.out_octets legacy:data-source/10:traffic_out snmp',
        'interface/eth1 interface.in_errors legacy:data-source/11:errors_in snmp',
    ])
        ->and($this->existing->monitoredSeries(43))->toBe([], 'device 43 has no identifiable resources');
});

test('a stored field name rrd tool cannot hold is never bound', function (): void {
    $this->fixture->connection->executeStatement("UPDATE data_template_rrd SET data_source_name = 'in.octets' WHERE id = 150");

    $match = $this->existing->match(BindingFixture::key(identity: '9'));

    expect($match->confidence)->toBe(MatchConfidence::Heuristic)
        ->and($match->field)->toBeNull()
        ->and($match->canBind())->toBeFalse()
        ->and($match->reasons[0])->toContain('Data-source name "in.octets"');
});

test('an agreeing field of a type that cannot be bound stays unconfirmed', function (): void {
    // Type 5 is COMPUTE.
    $this->fixture->connection->executeStatement('UPDATE data_template_rrd SET data_source_type_id = 5 WHERE id = 100');

    $match = $this->existing->match(BindingFixture::key());

    expect($match->confidence)->toBe(MatchConfidence::Heuristic)
        ->and($match->type)->toBeNull()
        ->and($match->canBind())->toBeFalse()
        ->and($match->reasons[0])->toContain('data-source type 5 cannot be bound');
});
