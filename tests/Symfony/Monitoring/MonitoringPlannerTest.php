<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\Monitoring\MonitoringPlanner;

use Kadupul\Monitoring\Application\MonitoringPlanner;
use Kadupul\Monitoring\Domain\CapabilityStatus;
use Kadupul\Monitoring\Domain\CollectionPlan;
use Kadupul\Monitoring\Domain\MonitoredSeries;
use Kadupul\Monitoring\Domain\PackMatch;
use Kadupul\Monitoring\Domain\PackState;
use Kadupul\Monitoring\Domain\PlannedMetric;
use Kadupul\Monitoring\Domain\PlanningPolicy;
use Kadupul\Monitoring\Domain\PlanStatus;
use Kadupul\Monitoring\Infrastructure\Persistence\InMemoryCollectionPlanStore;
use Kadupul\Telemetry\Contract\MetricId;
use Kadupul\Telemetry\Contract\ResourceId;
use Kadupul\Tests\Monitoring\Fakes\RecordingExistingMonitoring;
use Kadupul\Tests\Monitoring\PackDocuments;
use Kadupul\Tests\Monitoring\PlanningFixture;

test('a verified open config device gets a proposed gnmi plan', function (): void {
    $existing = new RecordingExistingMonitoring();
    $proposal = (new MonitoringPlanner($existing))->plan(PlanningFixture::request([PlanningFixture::openConfig(), PlanningFixture::ifMib()]));

    $match = matchOf($proposal->matches, 'openconfig-interfaces');
    expect($match->matched)->toBeTrue()
        ->and($match->transports)->toBe(['interface.in_octets' => 'gnmi', 'interface.out_octets' => 'gnmi', 'interface.in_errors' => 'gnmi', 'interface.oper_status' => 'gnmi'])
        ->and($match->excludedMetrics)->toBe([])
        ->and(array_map(static fn(ResourceId $r): string => $r->toString(), $match->resources))->toBe(['interface/eth0', 'interface/eth1'])
        ->and(array_map(static fn($g): string => $g->name, $match->graphs))->toBe(['Interface traffic', 'Interface errors']);

    expect($proposal->plans)->toHaveCount(1);
    $plan = $proposal->plans[0];
    expect($plan->status)->toBe(PlanStatus::Proposed)
        ->and($plan->deviceId)->toBe(42)
        ->and([$plan->packName, $plan->packVersion])->toBe(['openconfig-interfaces', '1.0.0'])
        ->and($plan->targets)->toHaveCount(1);
    $target = $plan->targets[0];
    expect($target->protocol)->toBe('gnmi')
        ->and($target->mode)->toBe('sample')
        ->and($target->intervalSeconds)->toBe(60)
        ->and($target->endpoint->credentialRef)->toBe('gnmi/core-sw-01')
        ->and($target->subscriptions[0])->toBe('/interfaces/interface[name=*]/state/counters/in-octets')
        ->and($target->metrics[3]->valueMap)->toBe(['UP' => 1, 'DOWN' => 2, 'TESTING' => 3, 'UNKNOWN' => 4, 'DORMANT' => 5, 'NOT_PRESENT' => 6, 'LOWER_LAYER_DOWN' => 7])
        ->and($existing->calls)->toBe(['monitoredSeries(42)']);
});

test('advertised capabilities count only when the policy accepts them', function (): void {
    $capabilities = [PlanningFixture::openConfig(CapabilityStatus::Advertised)];
    $planner = new MonitoringPlanner(new RecordingExistingMonitoring());

    $strict = $planner->plan(PlanningFixture::request($capabilities));
    $match = matchOf($strict->matches, 'openconfig-interfaces');
    expect($match->matched)->toBeFalse()
        ->and($strict->plans)->toBe([])
        ->and(implode(' ', $match->reasons))->toContain('requires one of openconfig-interfaces, snmp:if-mib')
        ->and(implode(' ', $match->reasons))->toContain('openconfig-interfaces over gnmi is advertised');

    $lenient = $planner->plan(PlanningFixture::request($capabilities, policy: PlanningPolicy::advertisedOrVerified()));
    expect(matchOf($lenient->matches, 'openconfig-interfaces')->matched)->toBeTrue()
        ->and($lenient->plans[0]->targets[0]->protocol)->toBe('gnmi');
});

test('an snmp only device is planned over snmp with oids', function (): void {
    $proposal = (new MonitoringPlanner(new RecordingExistingMonitoring()))->plan(PlanningFixture::request([PlanningFixture::ifMib()]));

    $target = $proposal->plans[0]->targets[0];
    expect($target->protocol)->toBe('snmp')
        ->and($target->mode)->toBe('poll')
        ->and($target->subscriptions)->toBe(['1.3.6.1.2.1.31.1.1.1.6', '1.3.6.1.2.1.31.1.1.1.10', '1.3.6.1.2.1.2.2.1.14', '1.3.6.1.2.1.2.2.1.8'])
        ->and($target->metrics[2]->counterBits)->toBe(32);
});

test('the packs protocol preference decides between available transports', function (): void {
    $document = PackDocuments::example();
    $document->collection->protocol_preference = ['snmp', 'gnmi'];

    $proposal = (new MonitoringPlanner(new RecordingExistingMonitoring()))->plan(PlanningFixture::request([PlanningFixture::openConfig(), PlanningFixture::ifMib()], [PlanningFixture::pack($document)]));

    expect(array_map(static fn($t): string => $t->protocol, $proposal->plans[0]->targets))->toBe(['snmp']);
});

test('a partial capability reduces the metric set with a reason', function (): void {
    $document = PackDocuments::example();
    unset($document->metrics[2]->mappings->snmp);
    $capabilities = [PlanningFixture::openConfig(CapabilityStatus::Partial, 'Depends on openconfig|http://openconfig.net/yang/openconfig-types|openconfig-types, which the device does not advertise.'), PlanningFixture::ifMib()];

    $proposal = (new MonitoringPlanner(new RecordingExistingMonitoring()))->plan(PlanningFixture::request($capabilities, [PlanningFixture::pack($document)]));

    $match = matchOf($proposal->matches, 'openconfig-interfaces');
    expect($match->matched)->toBeTrue()
        ->and(array_keys($match->excludedMetrics))->toBe(['interface.in_errors'])
        ->and($match->excludedMetrics['interface.in_errors'])->toContain('no usable protocol maps it')
        ->and(implode(' ', $match->reasons))->toContain('openconfig-interfaces over gnmi is partial: Depends on')
        ->and($proposal->plans[0]->metricIds())->not->toContain('interface.in_errors')
        ->and(array_map(static fn($g): string => $g->name, $match->graphs))->toBe(['Interface traffic']);
});

test('a protocol without a credential reference is skipped and said so', function (): void {
    $proposal = (new MonitoringPlanner(new RecordingExistingMonitoring()))->plan(PlanningFixture::request(
        [PlanningFixture::openConfig(), PlanningFixture::ifMib()],
        endpoints: ['snmp' => PlanningFixture::endpoints()['snmp']],
    ));

    expect($proposal->plans[0]->targets[0]->protocol)->toBe('snmp')
        ->and(implode(' ', $proposal->matches[0]->reasons))->toContain('gnmi is supported but no credential reference is configured for it');
});

test('a metric already monitored for every resource is reported and not planned again', function (): void {
    $existing = new RecordingExistingMonitoring([42 => [
        legacy('eth0', 'interface.in_octets'),
        legacy('eth1', 'interface.in_octets'),
    ]]);

    $proposal = (new MonitoringPlanner($existing))->plan(PlanningFixture::request([PlanningFixture::openConfig()]));

    expect($proposal->plans[0]->metricIds())->toBe(['interface.out_octets', 'interface.in_errors', 'interface.oper_status'])
        ->and($proposal->overlaps)->toHaveCount(2);
    $overlap = $proposal->overlaps[0];
    expect([$overlap->resource->toString(), $overlap->metric->toString(), $overlap->existingOrigin, $overlap->existingProtocol, $overlap->offeredProtocol, $overlap->planned])->toBe(['interface/eth0', 'interface.in_octets', 'legacy:data-query/SNMP - Interface Statistics', 'snmp', 'gnmi', false])
        ->and($proposal->matches[0]->excludedMetrics['interface.in_octets'])->toContain('already monitored for every interface');
});

test('a path based source is narrowed to the resources not yet monitored', function (): void {
    $existing = new RecordingExistingMonitoring([42 => [legacy('eth0', 'interface.in_octets')]]);

    $proposal = (new MonitoringPlanner($existing))->plan(PlanningFixture::request([PlanningFixture::openConfig()]));

    $inOctets = array_values(array_filter($proposal->plans[0]->targets[0]->metrics, static fn(PlannedMetric $m): bool => $m->id->toString() === 'interface.in_octets'));
    expect(array_map(static fn(PlannedMetric $m): string => $m->source, $inOctets))->toBe(['/interfaces/interface[name=eth1]/state/counters/in-octets'])
        ->and($proposal->plans[0]->targets[0]->subscriptions)->toContain('/interfaces/interface[name=eth1]/state/counters/in-octets')
        ->not->toContain('/interfaces/interface[name=*]/state/counters/in-octets')
        ->and($proposal->overlaps)->toHaveCount(1);
});

test('an oid cannot be narrowed so a partly monitored metric is withheld', function (): void {
    $existing = new RecordingExistingMonitoring([42 => [legacy('eth0', 'interface.in_octets')]]);

    $proposal = (new MonitoringPlanner($existing))->plan(PlanningFixture::request([PlanningFixture::ifMib()]));

    expect($proposal->plans[0]->metricIds())->not->toContain('interface.in_octets')
        ->and($proposal->matches[0]->excludedMetrics['interface.in_octets'])->toContain('cannot be limited to the remaining');
});

test('prefer new plans the metric anyway and still reports the overlap', function (): void {
    $existing = new RecordingExistingMonitoring([42 => [legacy('eth0', 'interface.in_octets')]]);

    $proposal = (new MonitoringPlanner($existing))->plan(PlanningFixture::request([PlanningFixture::openConfig()], policy: PlanningPolicy::verifiedOnly()->preferringNew()));

    expect($proposal->plans[0]->targets[0]->subscriptions)->toContain('/interfaces/interface[name=*]/state/counters/in-octets')
        ->and($proposal->overlaps[0]->planned)->toBeTrue();
});

test('series from the packs own plans are not an overlap', function (): void {
    $existing = new RecordingExistingMonitoring([42 => [new MonitoredSeries(new ResourceId('interface', 'eth0'), new MetricId('interface.in_octets'), 'pack:openconfig-interfaces', 'gnmi')]]);

    $proposal = (new MonitoringPlanner($existing))->plan(PlanningFixture::request([PlanningFixture::openConfig()]));

    expect($proposal->overlaps)->toBe([])
        ->and($proposal->plans[0]->metricIds())->toContain('interface.in_octets');
});

test('no resources of the packs kind means no plan', function (): void {
    $proposal = (new MonitoringPlanner(new RecordingExistingMonitoring()))->plan(PlanningFixture::request([PlanningFixture::openConfig()], resources: [new ResourceId('power_supply', 'psu1')]));

    expect($proposal->matches[0]->matched)->toBeTrue()
        ->and($proposal->plans)->toBe([])
        ->and(implode(' ', $proposal->matches[0]->reasons))->toContain('no interface resources were enumerated');
});

test('a deprecated pack is offered only to devices already using it', function (): void {
    $deprecated = PlanningFixture::pack(state: PackState::Deprecated);
    $planner = new MonitoringPlanner(new RecordingExistingMonitoring());

    $fresh = $planner->plan(PlanningFixture::request([PlanningFixture::openConfig()], [$deprecated]));
    expect($fresh->plans)->toBe([])
        ->and(implode(' ', $fresh->matches[0]->reasons))->toContain('deprecated');

    $active = $planner->plan(PlanningFixture::request([PlanningFixture::openConfig()]))->plans[0]->withStatus(PlanStatus::Approved)->withStatus(PlanStatus::Active);
    $using = $planner->plan(PlanningFixture::request([PlanningFixture::openConfig()], [$deprecated], currentPlans: [$active]));
    expect($using->plans)->toHaveCount(1);
});

test('equal inputs give equal plans and the dedup key ignores when they were made', function (): void {
    $planner = new MonitoringPlanner(new RecordingExistingMonitoring());
    $first = $planner->plan(PlanningFixture::request([PlanningFixture::openConfig()]))->plans[0];
    $again = $planner->plan(PlanningFixture::request([PlanningFixture::openConfig()]))->plans[0];
    $later = $planner->plan(PlanningFixture::request([PlanningFixture::openConfig()], generatedAt: '2026-10-24T09:00:00Z'))->plans[0];

    expect($again)->toEqual($first)
        ->and($first->dedupKey)->toMatch('/^[0-9a-f]{64}$/D')
        ->and($later->dedupKey)->toBe($first->dedupKey)
        ->and($later->planId)->not->toBe($first->planId)
        ->and($first->planId)->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-8[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D');
});

test('replanning reports added changed unchanged and removed without touching active plans', function (): void {
    $planner = new MonitoringPlanner(new RecordingExistingMonitoring());
    $store = new InMemoryCollectionPlanStore();
    $active = activate($planner->plan(PlanningFixture::request([PlanningFixture::openConfig(), PlanningFixture::ifMib()]))->plans[0]);
    $store->save($active);
    $before = $store->forDevice(42);

    $unchanged = $planner->reconcile(PlanningFixture::request([PlanningFixture::openConfig(), PlanningFixture::ifMib()], currentPlans: $store->forDevice(42), generatedAt: '2026-10-24T09:00:00Z'));
    expect(array_map(static fn(CollectionPlan $p): string => $p->planId, $unchanged->unchanged))->toBe([$active->planId])
        ->and([$unchanged->added, $unchanged->removed, $unchanged->changed])->toBe([[], [], []]);

    // The device stops answering gNMI: the same pack is now proposed over SNMP.
    $changed = $planner->reconcile(PlanningFixture::request([PlanningFixture::ifMib()], currentPlans: $store->forDevice(42)));
    expect($changed->changed)->toHaveCount(1);
    $change = $changed->changed[0];
    expect($change->current)->toBe($active)
        ->and($change->proposed->status)->toBe(PlanStatus::Proposed)
        ->and($change->addedMetrics)->toContain('snmp:interface.in_octets')
        ->and($change->removedMetrics)->toContain('gnmi:interface.in_octets');

    $removed = $planner->reconcile(PlanningFixture::request([], currentPlans: $store->forDevice(42)));
    expect($removed->removed)->toBe([$active]);

    $added = $planner->reconcile(PlanningFixture::request([PlanningFixture::ifMib()], deviceId: 57));
    expect($added->added)->toHaveCount(1);

    expect($store->forDevice(42))->toEqual($before)
        ->and($store->find($active->planId)?->status)->toBe(PlanStatus::Active);
});

test('a pack upgrade shows up as a changed plan listing the new metric', function (): void {
    $planner = new MonitoringPlanner(new RecordingExistingMonitoring());
    $active = activate($planner->plan(PlanningFixture::request([PlanningFixture::openConfig()]))->plans[0]);
    $upgraded = PlanningFixture::pack(PackDocuments::exampleAt('1.1.0', PackDocuments::addingOutDiscards()), PackState::Active);

    $report = $planner->reconcile(PlanningFixture::request([PlanningFixture::openConfig()], [$upgraded], currentPlans: [$active]));

    expect($report->changed)->toHaveCount(1)
        ->and($report->changed[0]->addedMetrics)->toBe(['gnmi:interface.out_discards'])
        ->and($report->changed[0]->removedMetrics)->toBe([])
        ->and($report->changed[0]->proposed->packVersion)->toBe('1.1.0')
        ->and($active->status)->toBe(PlanStatus::Active);
});

/** @param list<PackMatch> $matches */
function matchOf(array $matches, string $pack): PackMatch
{
    foreach ($matches as $match) {
        if ($match->packName === $pack) {
            return $match;
        }
    }
    test()->fail('No match for ' . $pack);
}

function legacy(string $interface, string $metric): MonitoredSeries
{
    return new MonitoredSeries(new ResourceId('interface', $interface), new MetricId($metric), 'legacy:data-query/SNMP - Interface Statistics', 'snmp');
}

function activate(CollectionPlan $plan): CollectionPlan
{
    return $plan->withStatus(PlanStatus::Approved)->withStatus(PlanStatus::Active);
}
