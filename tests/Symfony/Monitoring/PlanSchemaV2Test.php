<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\Monitoring\PlanSchemaV2;

use Kadupul\Monitoring\Application\MonitoringPlanner;
use Kadupul\Monitoring\Application\ResolveBinding;
use Kadupul\Monitoring\Domain\BindingStatus;
use Kadupul\Monitoring\Domain\CollectionPlan;
use Kadupul\Monitoring\Domain\MonitoredSeries;
use Kadupul\Monitoring\Domain\PlannedMetric;
use Kadupul\Monitoring\Domain\WriterOwnership;
use Kadupul\Monitoring\Infrastructure\Persistence\InMemoryBindingRepository;
use Kadupul\Monitoring\Infrastructure\Persistence\WriterOwnershipRegistry;
use Kadupul\Monitoring\Infrastructure\Serialization\PlanSerializer;
use Kadupul\Telemetry\Contract\MetricId;
use Kadupul\Telemetry\Contract\ResourceId;
use Kadupul\Tests\Monitoring\BindingFixture;
use Kadupul\Tests\Monitoring\Fakes\FixedWriterOwnershipProbe;
use Kadupul\Tests\Monitoring\Fakes\RecordingExistingMonitoring;
use Kadupul\Tests\Monitoring\JsonSchemaCheck;
use Kadupul\Tests\Monitoring\PackDocuments;
use Kadupul\Tests\Monitoring\PlanDocumentShape;
use Kadupul\Tests\Monitoring\PlanningFixture;

const V2_EXAMPLES = ['gnmi-interfaces.plan.v2.json', 'snmp-interfaces.plan.v2.json'];

test('a plan with an approved binding is written as version2 with a logical reference', function (): void {
    $plan = boundPlan(BindingStatus::Approved);
    $document = json_decode((new PlanSerializer())->toJson($plan), true, 512, JSON_THROW_ON_ERROR);

    expect($document['plan_schema_version'])->toBe(2);
    $bound = array_values(array_filter($document['targets'][0]['metrics'], static fn(array $m): bool => isset($m['binding'])));
    expect($bound)->toBe([[
        'id' => 'interface.in_octets',
        'type' => 'counter',
        'unit' => 'octets',
        'source' => '/interfaces/interface[name=eth1]/state/counters/in-octets',
        'counter_bits' => 64,
        'labels' => ['name'],
        'binding' => ['binding_id' => BindingFixture::key(identity: 'eth1', protocol: 'gnmi')->bindingId(), 'resource' => ['kind' => 'interface', 'identity' => 'eth1']],
    ]]);
});

test('the bound plan carries no storage detail', function (): void {
    $json = (new PlanSerializer())->toJson(boundPlan(BindingStatus::Approved));

    expect(PlanDocumentShape::violations(json_decode($json, false, 512, JSON_THROW_ON_ERROR)))->toBe([], $json)
        ->and($json)->not->toMatch('/rrd|local_data|traffic_in|path_rra|legacy_poller|sql/i');
});

test('an unapproved binding is not referenced and the plan stays version1', function (): void {
    $plan = boundPlan(BindingStatus::Proposed);
    $document = json_decode((new PlanSerializer())->toJson($plan), true, 512, JSON_THROW_ON_ERROR);

    expect($document['plan_schema_version'])->toBe(1)
        ->and(array_filter($plan->targets[0]->metrics, static fn(PlannedMetric $m): bool => $m->binding !== null))->toBe([]);
});

test('a wildcard source is never bound to one resource', function (): void {
    $plan = boundPlan(BindingStatus::Approved);

    foreach ($plan->targets[0]->metrics as $metric) {
        if ($metric->binding !== null) {
            expect($metric->source)->not->toContain('=*]');
        }
    }
    expect(array_filter($plan->targets[0]->metrics, static fn(PlannedMetric $m): bool => $m->binding !== null))->toHaveCount(1);
});

test('binding a metric changes the dedup key but unbound plans keep their key', function (): void {
    $unbound = (new MonitoringPlanner(existing()))->plan(PlanningFixture::request([PlanningFixture::openConfig()]))->plans[0];
    $withoutApproval = boundPlan(BindingStatus::Proposed);

    expect($withoutApproval->dedupKey)->toBe($unbound->dedupKey)
        ->and(boundPlan(BindingStatus::Approved)->dedupKey)->not->toBe($unbound->dedupKey);
});

test('the shape check accepts the v2 examples and refuses storage keys', function (): void {
    foreach (V2_EXAMPLES as $example) {
        expect(PlanDocumentShape::violations(example($example)))->toBe([], $example);
    }
    foreach (storageLeaks() as $name => $edit) {
        $document = example('snmp-interfaces.plan.v2.json');
        $edit($document);
        expect(PlanDocumentShape::violations($document))->not->toBe([], $name);
    }
    $v1 = example('snmp-interfaces.plan.json');
    $v1->targets[0]->metrics[0]->binding = example('snmp-interfaces.plan.v2.json')->targets[0]->metrics[0]->binding;
    expect(PlanDocumentShape::violations($v1))->toInclude('/targets/0/metrics/0/binding is not allowed', 'version 1 has no bindings');
});

test('the json schema validator agrees for v2 and keeps v1 valid', function (): void {
    $reason = JsonSchemaCheck::skipReason();
    if ($reason !== null) {
        $this->markTestSkipped($reason);
    }
    $examples = dirname(PackDocuments::EXAMPLE);
    $valid = array_map(static fn(string $name): string => (string) file_get_contents($examples . '/' . $name), V2_EXAMPLES);
    $valid[] = (new PlanSerializer())->toJson(boundPlan(BindingStatus::Approved));
    foreach (JsonSchemaCheck::errors(PackDocuments::PLAN_SCHEMA_V2, $valid) as $i => $errors) {
        expect($errors)->toBe([], 'v2 document ' . $i);
    }

    $leaks = [];
    foreach (storageLeaks() as $edit) {
        $document = example('snmp-interfaces.plan.v2.json');
        $edit($document);
        $leaks[] = json_encode($document, JSON_THROW_ON_ERROR);
    }
    foreach (JsonSchemaCheck::errors(PackDocuments::PLAN_SCHEMA_V2, $leaks) as $i => $errors) {
        expect($errors)->not->toBe([], array_keys(storageLeaks())[$i]);
    }

    $v1 = [(string) file_get_contents($examples . '/snmp-interfaces.plan.json'), (string) file_get_contents($examples . '/gnmi-interfaces.plan.json')];
    foreach (JsonSchemaCheck::errors(PackDocuments::PLAN_SCHEMA, $v1) as $errors) {
        expect($errors)->toBe([]);
    }
    expect(JsonSchemaCheck::errors(PackDocuments::PLAN_SCHEMA, [$valid[0]])[0])->not->toBe([], 'a v2 document is not a valid v1 document');
});

/** @return array<string, \Closure(\stdClass): void> */
function storageLeaks(): array
{
    return [
        'local_data_id on a metric' => static fn(\stdClass $d) => $d->targets[0]->metrics[0]->local_data_id = 7,
        'rrd name in a binding' => static fn(\stdClass $d) => $d->targets[0]->metrics[0]->binding->rrd_name = 'traffic_in',
        'path in a binding resource' => static fn(\stdClass $d) => $d->targets[0]->metrics[0]->binding->resource->path = '/var/lib/rra/x.rrd',
        'extension rrd path on a target' => static fn(\stdClass $d) => $d->targets[0]->{'x-rrd_path'} = '<path_rra>/x.rrd',
        'extension path at the root' => static fn(\stdClass $d) => $d->{'x-path'} = '/var/lib/rra',
        'uppercase extension on the endpoint' => static fn(\stdClass $d) => $d->targets[0]->endpoint->{'x-RRD'} = 'x',
        'sql extension on the subscription' => static fn(\stdClass $d) => $d->targets[0]->subscription->{'x-sql'} = 'SELECT 1',
        'empty binding id' => static fn(\stdClass $d) => $d->targets[0]->metrics[0]->binding->binding_id = '',
    ];
}

function boundPlan(BindingStatus $status): CollectionPlan
{
    $bindings = new InMemoryBindingRepository();
    $binding = BindingFixture::binding(key: BindingFixture::key(identity: 'eth1', protocol: 'gnmi'));
    $bindings->save($status === BindingStatus::Proposed ? $binding : $binding->withStatus($status));
    $catalog = new ResolveBinding($bindings, new WriterOwnershipRegistry(new FixedWriterOwnershipProbe([BindingFixture::field()->toString() => WriterOwnership::LegacyPoller])));

    // eth0 is collected by legacy polling, so in_octets is narrowed to eth1 alone.
    return (new MonitoringPlanner(existing(), $catalog))->plan(PlanningFixture::request([PlanningFixture::openConfig()]))->plans[0];
}

function existing(): RecordingExistingMonitoring
{
    return new RecordingExistingMonitoring([42 => [new MonitoredSeries(new ResourceId('interface', 'eth0'), new MetricId('interface.in_octets'), 'legacy:data-query/SNMP - Interface Statistics', 'snmp')]]);
}

function example(string $name): \stdClass
{
    return json_decode((string) file_get_contents(dirname(PackDocuments::EXAMPLE) . '/' . $name), false, 512, JSON_THROW_ON_ERROR);
}
