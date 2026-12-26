<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\Monitoring\ModelDrivenMonitoringWorkflow;

use Kadupul\Monitoring\Application\ActivateCollectionPlan;
use Kadupul\Monitoring\Application\DiscoverDeviceCapabilities;
use Kadupul\Monitoring\Application\MonitoringPlanner;
use Kadupul\Monitoring\Application\PackLifecycle;
use Kadupul\Monitoring\Application\PlanningRequest;
use Kadupul\Monitoring\Domain\ActivationPolicy;
use Kadupul\Monitoring\Domain\Capability;
use Kadupul\Monitoring\Domain\CapabilityDiscoveryResult;
use Kadupul\Monitoring\Domain\CapabilityStatus;
use Kadupul\Monitoring\Domain\CollectionPlan;
use Kadupul\Monitoring\Domain\PackState;
use Kadupul\Monitoring\Domain\PackValidator;
use Kadupul\Monitoring\Domain\PlanningPolicy;
use Kadupul\Monitoring\Domain\PlanStatus;
use Kadupul\Monitoring\Domain\PlanTarget;
use Kadupul\Monitoring\Infrastructure\Pack\JsonPackReader;
use Kadupul\Monitoring\Infrastructure\Persistence\InMemoryCollectionPlanStore;
use Kadupul\Monitoring\Infrastructure\Persistence\InMemoryDeviceCapabilityStore;
use Kadupul\Monitoring\Infrastructure\Persistence\InMemoryPackRepository;
use Kadupul\Monitoring\Infrastructure\Serialization\PlanSerializer;
use Kadupul\Telemetry\Application\CounterNormalizationPolicy;
use Kadupul\Telemetry\Application\CounterNormalizer;
use Kadupul\Telemetry\Application\IntervalKind;
use Kadupul\Telemetry\Application\NormalizationReport;
use Kadupul\Telemetry\Contract\CollectionErrorCode;
use Kadupul\Telemetry\Contract\CollectionProtocol;
use Kadupul\Telemetry\Contract\CollectionStatus;
use Kadupul\Telemetry\Contract\CounterValue;
use Kadupul\Telemetry\Contract\CounterWidth;
use Kadupul\Telemetry\Contract\MetricId;
use Kadupul\Telemetry\Contract\MetricType;
use Kadupul\Telemetry\Contract\ResourceId;
use Kadupul\Telemetry\Contract\Sample;
use Kadupul\Telemetry\Contract\Unit;
use Kadupul\Telemetry\Domain\CardinalityGuard;
use Kadupul\Tests\Monitoring\Fakes\FakeOpenConfigCapabilityProvider;
use Kadupul\Tests\Monitoring\Fakes\FakePlanActivationAuthorizer;
use Kadupul\Tests\Monitoring\Fakes\FakeSnmpCapabilityProvider;
use Kadupul\Tests\Monitoring\Fakes\RecordingExistingMonitoring;
use Kadupul\Tests\Monitoring\PackDocuments;
use Kadupul\Tests\Monitoring\PlanDocumentShape;
use Kadupul\Tests\Monitoring\PlanningFixture;
use Kadupul\Tests\Monitoring\RegistryFixture;
use Kadupul\Tests\Telemetry\FixedClock;

// Milestone 5 proof with fakes only: a simulated device goes from capability
// discovery through the registry, the shipped example pack and the planner to
// proposed plans, and simulated protocol responses are normalized by
// Telemetry. No protocol client or collector exists; the translation from a
// response to a Sample below stands in for one and lives only in this test.

const GNMI_DEVICE = 42;
const SNMP_DEVICE = 57;
const EXISTING = __DIR__ . '/Fixtures/existing-monitoring.json';
const RESPONSES = __DIR__ . '/Fixtures/telemetry-responses.json';

beforeEach(function (): void {
    $this->gnmi = new FakeOpenConfigCapabilityProvider();
    $this->snmp = new FakeSnmpCapabilityProvider();
    $this->capabilities = new InMemoryDeviceCapabilityStore();
    $this->discover = new DiscoverDeviceCapabilities([$this->gnmi, $this->snmp], $this->capabilities, RegistryFixture::catalog());
    $this->packs = new InMemoryPackRepository();
    $this->lifecycle = new PackLifecycle($this->packs, new PackValidator('1.2.35'));

    // Device 42 speaks gNMI; a read of openconfig-interfaces succeeded. Its
    // IF-MIB is only claimed. Device 57 only speaks SNMP, with IF-MIB read back.
    $this->gnmi->verify(GNMI_DEVICE, RegistryFixture::OC_INTERFACES_NS, 'openconfig-interfaces', RegistryFixture::OC_INTERFACES_REV);
    $this->gnmi->advertise(GNMI_DEVICE, RegistryFixture::OC_TYPES_NS, 'openconfig-types', RegistryFixture::OC_TYPES_REV);
    $this->snmp->advertise(GNMI_DEVICE, RegistryFixture::IF_MIB_NS, 'IF-MIB', RegistryFixture::IF_MIB_REV);
    $this->snmp->verify(SNMP_DEVICE, RegistryFixture::IF_MIB_NS, 'IF-MIB', RegistryFixture::IF_MIB_REV);
});

test('given simulated devices when the whole workflow runs then both protocols yield exact intervals under the same metric ids', function (): void {
    foreach ((new JsonPackReader())->readDirectory(dirname(PackDocuments::EXAMPLE)) as $path => $document) {
        $this->lifecycle->install($document, $path);
    }
    $planner = new MonitoringPlanner(new RecordingExistingMonitoring());

    $gnmiPlan = $planner->plan(request(GNMI_DEVICE, ($this->discover)(GNMI_DEVICE), PlanningPolicy::verifiedOnly()))->plans[0];
    $snmpPlan = $planner->plan(request(SNMP_DEVICE, ($this->discover)(SNMP_DEVICE), PlanningPolicy::verifiedOnly()))->plans[0];

    expect(array_map(static fn(PlanTarget $t): string => $t->protocol, $gnmiPlan->targets))->toBe(['gnmi'])
        ->and(array_map(static fn(PlanTarget $t): string => $t->protocol, $snmpPlan->targets))->toBe(['snmp']);
    foreach ([$gnmiPlan, $snmpPlan] as $plan) {
        expect($plan->status)->toBe(PlanStatus::Proposed)
            ->and(PlanDocumentShape::violations(json_decode((new PlanSerializer())->toJson($plan), false, 512, JSON_THROW_ON_ERROR)))->toBe([]);
    }

    $responses = responses();
    $gnmi = normalizeAll(gnmiSamples($gnmiPlan, $responses['gnmi']['notifications']));
    $snmp = normalizeAll(snmpSamples($snmpPlan, $responses['snmp']));

    $counters = ['interface.in_errors', 'interface.in_octets', 'interface.out_octets'];
    expect(array_keys($gnmi))->toBe($counters)
        ->and(array_keys($snmp))->toBe($counters);
    // Above PHP_INT_MAX, exact.
    expect($gnmi['interface.in_octets']->intervals[0]->delta?->toString())->toBe('1000')
        ->and($gnmi['interface.out_octets']->intervals[0]->delta?->toString())->toBe('93')
        ->and($snmp['interface.in_octets']->intervals[0]->delta?->toString())->toBe('300000');
    // 32-bit rollover on both protocols.
    expect($gnmi['interface.in_errors']->intervals[0]->rolledOver)->toBeTrue()
        ->and($gnmi['interface.in_errors']->intervals[0]->delta?->toString())->toBe('10')
        ->and($snmp['interface.in_errors']->intervals[0]->rolledOver)->toBeTrue()
        ->and($snmp['interface.in_errors']->intervals[0]->delta?->toString())->toBe('1');
    foreach ([...$gnmi, ...$snmp] as $report) {
        expect($report->status())->toBe(CollectionStatus::Succeeded)
            ->and($report->intervals[0]->kind)->toBe(IntervalKind::Delta);
    }
});

test('given a device advertising open config when capabilities are discovered then advertised and verified models are recorded distinctly', function (): void {
    $result = ($this->discover)(GNMI_DEVICE);

    $byName = byName($result);
    expect($byName['openconfig-interfaces']->status)->toBe(CapabilityStatus::Verified)
        ->and($byName['openconfig-interfaces']->provides)->toBe(['openconfig-interfaces'])
        ->and($byName['openconfig-types']->status)->toBe(CapabilityStatus::Advertised)
        ->and($byName['IF-MIB']->status)->toBe(CapabilityStatus::Advertised)
        ->and($byName['IF-MIB']->source)->toBe('snmp')
        ->and($result->errors)->toBe([]);
});

test('given discovered capabilities when packs are recommended then plans are only proposed and nothing is activated', function (): void {
    $this->lifecycle->install(PackDocuments::example(), 'example.pack.json');
    $plans = new InMemoryCollectionPlanStore();

    $proposal = (new MonitoringPlanner(new RecordingExistingMonitoring()))->plan(request(GNMI_DEVICE, ($this->discover)(GNMI_DEVICE), PlanningPolicy::advertisedOrVerified()));

    expect($proposal->matches[0]->matched)->toBeTrue()
        ->and(array_map(static fn($g): string => $g->name, $proposal->matches[0]->graphs))->toBe(['Interface traffic', 'Interface errors'])
        ->and(array_map(static fn(CollectionPlan $p): PlanStatus => $p->status, $proposal->plans))->toBe([PlanStatus::Proposed])
        ->and($plans->forDevice(GNMI_DEVICE))->toBe([])
        ->and($this->packs->find('openconfig-interfaces')?->state)->toBe(PackState::Installed);
    // Even an attempt to approve is refused under the default policy.
    expect(fn() => (new ActivateCollectionPlan($plans, $this->packs, new ActivationPolicy(), new FakePlanActivationAuthorizer(['admin'])))->approve($proposal->plans[0], 'admin'))->toThrow(\Kadupul\Monitoring\Domain\PlanActivationDenied::class, message: 'The default activation policy allowed an approval.');
    expect($plans->forDevice(GNMI_DEVICE))->toBe([]);
});

test('given gnmi and snmp readings when normalized then they share metric ids and keep their original timestamps and precision', function (): void {
    $this->lifecycle->install(PackDocuments::example(), 'example.pack.json');
    $planner = new MonitoringPlanner(new RecordingExistingMonitoring());
    $gnmiPlan = $planner->plan(request(GNMI_DEVICE, ($this->discover)(GNMI_DEVICE), PlanningPolicy::verifiedOnly()))->plans[0];
    $snmpPlan = $planner->plan(request(SNMP_DEVICE, ($this->discover)(SNMP_DEVICE), PlanningPolicy::verifiedOnly()))->plans[0];
    $responses = responses();

    $gnmi = gnmiSamples($gnmiPlan, $responses['gnmi']['notifications']);
    $snmp = snmpSamples($snmpPlan, $responses['snmp']);

    $first = static fn(array $series, string $metric): Sample => $series[$metric][0];
    expect($first($gnmi, 'interface.in_octets')->metric->equals($first($snmp, 'interface.in_octets')->metric))->toBeTrue()
        ->and($first($gnmi, 'interface.in_octets')->resource->equals($first($snmp, 'interface.in_octets')->resource))->toBeTrue();
    // The readings come from two devices, so sharing metric and resource ids must not make them one series.
    expect($first($snmp, 'interface.in_octets')->seriesKey())->not->toBe($first($gnmi, 'interface.in_octets')->seriesKey())
        ->and([$first($gnmi, 'interface.in_octets')->deviceId, $first($gnmi, 'interface.in_octets')->protocol])->toBe([GNMI_DEVICE, CollectionProtocol::Gnmi])
        ->and([$first($snmp, 'interface.in_octets')->deviceId, $first($snmp, 'interface.in_octets')->protocol])->toBe([SNMP_DEVICE, CollectionProtocol::Snmp]);
    // gNMI's nanosecond timestamp keeps its microseconds; the fixture's last three digits are zero
    // because Sample holds a DateTimeImmutable, which stops at microseconds.
    expect($first($gnmi, 'interface.in_octets')->timestamp->format('Y-m-d\TH:i:s.u\Z'))->toBe('2026-10-23T14:05:00.123456Z')
        ->and($first($snmp, 'interface.in_octets')->timestamp->format('Y-m-d\TH:i:s.u\Z'))->toBe('2026-10-23T14:05:00.250000Z')
        ->and($first($gnmi, 'interface.in_octets')->value->toString())->toBe('18446744073709550000');
    $report = normalizeAll($gnmi)['interface.in_octets'];
    expect($report->intervals[0]->elapsedMicros)->toBe(60_530_865)
        ->and($report->intervals[0]->from)->toEqual($first($gnmi, 'interface.in_octets')->timestamp);
});

test('given an interface monitored by snmp when gnmi also offers it then an overlap is reported and no second entry is planned', function (): void {
    $this->lifecycle->install(PackDocuments::example(), 'example.pack.json');

    $proposal = (new MonitoringPlanner(RecordingExistingMonitoring::fromFixture(EXISTING)))
        ->plan(request(GNMI_DEVICE, ($this->discover)(GNMI_DEVICE), PlanningPolicy::verifiedOnly(), ['eth0']));

    expect(array_map(static fn($o): string => $o->metric->toString(), $proposal->overlaps))->toBe(['interface.in_octets', 'interface.out_octets'])
        ->and(array_map(static fn($o): string => $o->existingProtocol, $proposal->overlaps))->toBe(['snmp', 'snmp'])
        ->and(array_map(static fn($o): string => $o->offeredProtocol, $proposal->overlaps))->toBe(['gnmi', 'gnmi'])
        ->and($proposal->plans[0]->metricIds())->toBe(['interface.in_errors', 'interface.oper_status']);
});

test('given existing monitoring when the feature runs end to end then existing monitoring is only read and its configuration is unchanged', function (): void {
    $fixtureBefore = hash_file('sha256', EXISTING);
    $existing = RecordingExistingMonitoring::fromFixture(EXISTING);
    $seriesBefore = $existing->monitoredSeries(GNMI_DEVICE);
    $existing->calls = [];
    $this->lifecycle->install(PackDocuments::example(), 'example.pack.json');
    $plans = new InMemoryCollectionPlanStore();
    $planner = new MonitoringPlanner($existing);

    $proposal = $planner->plan(request(GNMI_DEVICE, ($this->discover)(GNMI_DEVICE), PlanningPolicy::verifiedOnly()));
    $activation = new ActivateCollectionPlan($plans, $this->packs, ActivationPolicy::allowApproved(), new FakePlanActivationAuthorizer(['admin']));
    $active = $activation->activate($activation->approve($proposal->plans[0], 'admin')->planId, 'admin');
    $planner->reconcile(request(GNMI_DEVICE, ($this->discover)(GNMI_DEVICE), PlanningPolicy::verifiedOnly(), currentPlans: $plans->forDevice(GNMI_DEVICE)));

    expect($active->status)->toBe(PlanStatus::Active)
        ->and($existing->calls)->toBe(['monitoredSeries(42)', 'monitoredSeries(42)'])
        ->and(array_values(array_filter(get_class_methods($existing), static fn(string $m): bool => !in_array($m, ['__construct', 'fromFixture', 'monitoredSeries'], true))))->toBe([])
        ->and($existing->monitoredSeries(GNMI_DEVICE))->toEqual($seriesBefore)
        ->and(hash_file('sha256', EXISTING))->toBe($fixtureBefore);
});

test('given failing collectors when discovery and normalization run then every error is reported and nothing is dropped silently', function (): void {
    $this->snmp->failWith(new \RuntimeException('no response from 192.0.2.7 after 3 retries'));

    $discovery = ($this->discover)(GNMI_DEVICE);

    expect($discovery->status())->toBe(CollectionStatus::Partial)
        ->and($discovery->errors[0]->code)->toBe(CollectionErrorCode::Unavailable)
        ->and($discovery->errors[0]->message)->toContain('no response')
        ->and(byName($discovery)['openconfig-interfaces']->status)->toBe(CapabilityStatus::Verified);

    $this->lifecycle->install(PackDocuments::example(), 'example.pack.json');
    $plan = (new MonitoringPlanner(new RecordingExistingMonitoring()))->plan(request(GNMI_DEVICE, $discovery, PlanningPolicy::verifiedOnly()))->plans[0];
    $conflicting = responses()['gnmi_conflict']['notifications'];
    $report = normalizeAll(gnmiSamples($plan, $conflicting))['interface.out_octets'];

    expect($report->status())->toBe(CollectionStatus::Partial)
        ->and($report->errors)->toHaveCount(1)
        ->and($report->errors[0]->code)->toBe(CollectionErrorCode::Conflict)
        ->and($report->errors[0]->message)->toContain('160, 170');
    // Four readings in: two conflicting ones reported as an error, the other two make one interval.
    expect($report->intervals)->toHaveCount(1)
        ->and($report->intervals[0]->delta?->toString())->toBe('120');
});

test('given a known device when it is rediscovered then nothing is duplicated and verification is kept', function (): void {
    $first = ($this->discover)(GNMI_DEVICE);
    $stored = $this->capabilities->capabilitiesFor(GNMI_DEVICE);
    // The device now only claims the model it was verified on.
    $this->gnmi->advertise(GNMI_DEVICE, RegistryFixture::OC_INTERFACES_NS, 'openconfig-interfaces', RegistryFixture::OC_INTERFACES_REV);

    $second = ($this->discover)(GNMI_DEVICE);

    expect($second)->toEqual($first)
        ->and($this->capabilities->capabilitiesFor(GNMI_DEVICE))->toEqual($stored)
        ->and($this->capabilities->capabilitiesFor(GNMI_DEVICE))->toHaveCount(3);
});

test('given an active plan when the device capabilities change then replanning reports the change and leaves the active plan alone', function (): void {
    $this->lifecycle->install(PackDocuments::example(), 'example.pack.json');
    [$plans, $active] = activeGnmiPlan();
    // gNMI stops working on the device; IF-MIB is now read back over SNMP.
    $this->gnmi->report(GNMI_DEVICE, RegistryFixture::OC_INTERFACES_NS, 'openconfig-interfaces', RegistryFixture::OC_INTERFACES_REV, CapabilityStatus::Unsupported, 'Subscribe returned Unimplemented');
    $this->snmp->verify(GNMI_DEVICE, RegistryFixture::IF_MIB_NS, 'IF-MIB', RegistryFixture::IF_MIB_REV);

    $report = (new MonitoringPlanner(new RecordingExistingMonitoring()))->reconcile(request(GNMI_DEVICE, ($this->discover)(GNMI_DEVICE), PlanningPolicy::verifiedOnly(), currentPlans: $plans->forDevice(GNMI_DEVICE)));

    expect($report->changed)->toHaveCount(1)
        ->and($report->changed[0]->addedMetrics)->toContain('snmp:interface.in_octets')
        ->and($report->changed[0]->removedMetrics)->toContain('gnmi:interface.in_octets')
        ->and($report->changed[0]->proposed->status)->toBe(PlanStatus::Proposed)
        ->and($plans->find($active->planId))->toEqual($active)
        ->and($plans->find($active->planId)?->status)->toBe(PlanStatus::Active);
});

test('given an active plan when the pack is upgraded then the pack stays active and replanning reports the new metric', function (): void {
    $this->lifecycle->install(PackDocuments::example(), 'example.pack.json');
    [$plans, $active] = activeGnmiPlan();

    $upgrade = $this->lifecycle->upgrade(PackDocuments::exampleAt('1.1.0', PackDocuments::addingOutDiscards()), 'v1.1.pack.json');
    $report = (new MonitoringPlanner(new RecordingExistingMonitoring()))->reconcile(request(GNMI_DEVICE, ($this->discover)(GNMI_DEVICE), PlanningPolicy::verifiedOnly(), currentPlans: $plans->forDevice(GNMI_DEVICE)));

    expect($upgrade->pack->state)->toBe(PackState::Active)
        ->and($report->changed[0]->addedMetrics)->toBe(['gnmi:interface.out_discards'])
        ->and($plans->find($active->planId)?->packVersion)->toBe('1.0.0')
        ->and($plans->find($active->planId)?->status)->toBe(PlanStatus::Active);
});

test('given an approved binding when production writes are enabled then samples reach legacy rrd storage', function (): void {
    // Raw samples reach temporary RRD files through RecordSamples (see
    // tests/Symfony/Graphing/ModelDrivenRrdWriteWorkflowTest). What is left
    // is production wiring and a local_data_id to file adapter, both
    // deliberately absent while writes stay disabled by default.
    $this->markTestSkipped('Gap: no production wiring or legacy path adapter; model-driven writes to existing Cacti RRD files stay disabled (docs/model-driven-monitoring.md).');
});

/** @return array{InMemoryCollectionPlanStore, CollectionPlan} */
function activeGnmiPlan(): array
{
    $plans = new InMemoryCollectionPlanStore();
    $proposed = (new MonitoringPlanner(new RecordingExistingMonitoring()))->plan(request(GNMI_DEVICE, (test()->discover)(GNMI_DEVICE), PlanningPolicy::verifiedOnly()))->plans[0];
    $activation = new ActivateCollectionPlan($plans, test()->packs, ActivationPolicy::allowApproved(), new FakePlanActivationAuthorizer(['admin']));

    return [$plans, $activation->activate($activation->approve($proposed, 'admin')->planId, 'admin')];
}

/**
 * @param list<string> $interfaces
 * @param list<CollectionPlan> $currentPlans
 */
function request(int $deviceId, CapabilityDiscoveryResult $capabilities, PlanningPolicy $policy, array $interfaces = ['eth0'], array $currentPlans = []): PlanningRequest
{
    return new PlanningRequest(
        $deviceId,
        $capabilities,
        test()->packs->all(),
        PlanningFixture::interfaces(...$interfaces),
        PlanningFixture::endpoints(),
        $policy,
        new \DateTimeImmutable(PlanningFixture::GENERATED_AT),
        $currentPlans,
    );
}

/** @return array<string, Capability> */
function byName(CapabilityDiscoveryResult $result): array
{
    $byName = [];
    foreach ($result->capabilities as $capability) {
        $byName[$capability->model->name] = $capability;
    }

    return $byName;
}

/** @return array<string, mixed> */
function responses(): array
{
    return json_decode((string) file_get_contents(RESPONSES), true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
}

/**
 * Stands in for a gNMI collector: matches each notification path to the
 * plan metric whose source selects it and builds a Telemetry sample.
 *
 * @param list<array{timestamp_ns: string, path: string, uint_val: string}> $notifications
 * @return array<string, list<Sample>> by metric id
 */
function gnmiSamples(CollectionPlan $plan, array $notifications): array
{
    $samples = [];
    foreach ($notifications as $notification) {
        $seconds = substr($notification['timestamp_ns'], 0, -9);
        $micros = substr($notification['timestamp_ns'], -9, 6);
        $at = \DateTimeImmutable::createFromFormat('U.u', $seconds . '.' . $micros, new \DateTimeZone('UTC'));
        expect($at)->toBeInstanceOf(\DateTimeImmutable::class);
        foreach ($plan->targets[0]->metrics as $metric) {
            [$prefix, $suffix] = explode('[name=*]', $metric->source, 2) + [1 => ''];
            $path = $notification['path'];
            if ($metric->type !== MetricType::Counter || !str_starts_with($path, $prefix . '[name=') || !str_ends_with($path, ']' . $suffix)) {
                continue;
            }
            $name = substr($path, strlen($prefix) + 6, -strlen(']' . $suffix));
            $samples[$metric->id->toString()][] = sample($plan, $metric->id, $name, $metric->unit, $at, $notification['uint_val'], $metric->counterBits);
        }
    }
    ksort($samples);

    return $samples;
}

/**
 * Stands in for an SNMP poller: an instance OID is the plan's column OID
 * plus ifIndex, and ifName gives the interface identity.
 *
 * @param array{if_name: array<string, string>, polls: list<array{polled_at: string, varbinds: list<array{oid: string, value: string}>}>} $response
 * @return array<string, list<Sample>> by metric id
 */
function snmpSamples(CollectionPlan $plan, array $response): array
{
    $samples = [];
    foreach ($response['polls'] as $poll) {
        $at = new \DateTimeImmutable($poll['polled_at']);
        foreach ($poll['varbinds'] as $varbind) {
            foreach ($plan->targets[0]->metrics as $metric) {
                if ($metric->type !== MetricType::Counter || !str_starts_with($varbind['oid'], $metric->source . '.')) {
                    continue;
                }
                $index = substr($varbind['oid'], strlen($metric->source) + 1);
                $samples[$metric->id->toString()][] = sample($plan, $metric->id, $response['if_name'][$index], $metric->unit, $at, $varbind['value'], $metric->counterBits);
            }
        }
    }
    ksort($samples);

    return $samples;
}

/** Device and protocol come from the plan, as a collector executing it would take them. */
function sample(CollectionPlan $plan, MetricId $metric, string $interface, string $unit, \DateTimeImmutable $at, string $value, ?int $bits): Sample
{
    $protocol = $plan->targets[0]->protocol;

    return new Sample(
        $plan->deviceId,
        CollectionProtocol::fromName($protocol),
        $metric,
        new ResourceId('interface', $interface),
        MetricType::Counter,
        Unit::from($unit),
        $at,
        CounterValue::fromString($value),
        ['name' => $interface],
        source: $protocol,
        counterWidth: $bits === null ? null : CounterWidth::from($bits),
    );
}

/**
 * @param array<string, list<Sample>> $samples
 * @return array<string, NormalizationReport> by metric id
 */
function normalizeAll(array $samples): array
{
    $normalizer = new CounterNormalizer(new FixedClock(new \DateTimeImmutable('2026-10-23T14:15:00Z')), new CardinalityGuard(100));
    $policy = new CounterNormalizationPolicy(600, 3600);
    $reports = [];
    foreach ($samples as $metric => $series) {
        $reports[$metric] = $normalizer->normalize($series, $policy);
    }

    return $reports;
}
