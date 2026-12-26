<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\Monitoring\PlanSerializer;

use Kadupul\Monitoring\Application\MonitoringPlanner;
use Kadupul\Monitoring\Domain\CollectionEndpoint;
use Kadupul\Monitoring\Domain\CollectionPlan;
use Kadupul\Monitoring\Domain\InvalidCollectionPlan;
use Kadupul\Monitoring\Domain\MonitoredSeries;
use Kadupul\Monitoring\Domain\PlanStatus;
use Kadupul\Monitoring\Infrastructure\Serialization\PlanSerializer;
use Kadupul\Telemetry\Contract\MetricId;
use Kadupul\Telemetry\Contract\ResourceId;
use Kadupul\Tests\Monitoring\Fakes\RecordingExistingMonitoring;
use Kadupul\Tests\Monitoring\JsonSchemaCheck;
use Kadupul\Tests\Monitoring\PackDocuments;
use Kadupul\Tests\Monitoring\PlanDocumentShape;
use Kadupul\Tests\Monitoring\PlanningFixture;

test('the shape check accepts the shipped examples and rejects broken variants', function (): void {
    foreach (['gnmi-interfaces.plan.json', 'snmp-interfaces.plan.json'] as $example) {
        expect(PlanDocumentShape::violations(example($example)))->toBe([], $example);
    }
    $broken = [
        'secret in endpoint' => static fn($d) => $d->targets[0]->endpoint->password = 'hunter2',
        'snmp with paths' => static fn($d) => $d->targets[0]->subscription->paths = ['/x'],
        'on_change with interval' => static fn($d) => $d->targets[0]->subscription->mode = 'on_change',
        'unknown status' => static fn($d) => $d->status = 'running',
        'gauge with width' => static fn($d) => $d->targets[0]->metrics[3]->counter_bits = 32,
    ];
    foreach ($broken as $name => $edit) {
        $document = example('snmp-interfaces.plan.json');
        $edit($document);
        expect(PlanDocumentShape::violations($document))->not->toBe([], $name);
    }
    $missing = example('gnmi-interfaces.plan.json');
    unset($missing->dedup_key);
    expect(PlanDocumentShape::violations($missing))->toBe(['/dedup_key is required']);
});

test('real planner output serializes to the schema shape', function (): void {
    foreach (plannerOutput() as $name => $plan) {
        $json = (new PlanSerializer())->toJson($plan);
        $document = json_decode($json, false, 512, JSON_THROW_ON_ERROR);

        expect(PlanDocumentShape::violations($document))->toBe([], $name . ': ' . $json)
            ->and($document->plan_id)->toBe($plan->planId)
            ->and($document->dedup_key)->toBe($plan->dedupKey)
            ->and($document->status)->toBe($plan->status->value);
    }
});

test('real planner output passes the json schema validator', function (): void {
    $reason = JsonSchemaCheck::skipReason();
    if ($reason !== null) {
        $this->markTestSkipped($reason);
    }
    $serializer = new PlanSerializer();
    $names = array_keys(plannerOutput());
    $documents = array_map(static fn(CollectionPlan $p): string => $serializer->toJson($p), array_values(plannerOutput()));
    $documents[] = (string) file_get_contents(dirname(PackDocuments::EXAMPLE) . '/gnmi-interfaces.plan.json');
    $documents[] = (string) file_get_contents(dirname(PackDocuments::EXAMPLE) . '/snmp-interfaces.plan.json');

    $verdicts = JsonSchemaCheck::errors(PackDocuments::PLAN_SCHEMA, $documents);

    foreach ($verdicts as $i => $errors) {
        expect($errors)->toBe([], ($names[$i] ?? 'shipped example ' . $i) . ': ' . $documents[$i]);
    }
});

test('the plan carries a credential reference and no address or secret', function (): void {
    $json = (new PlanSerializer())->toJson(plannerOutput()['gnmi proposed']);
    $endpoint = json_decode($json, true, 512, JSON_THROW_ON_ERROR)['targets'][0]['endpoint'];

    expect($endpoint)->toBe(['credential_ref' => 'gnmi/core-sw-01', 'port' => 9339, 'tls' => ['verify' => true]])
        ->and($json)->not->toMatch('/password|secret|community|token|address/i');
});

test('a credential reference that looks like a secret value is refused', function (): void {
    $this->expectException(InvalidCollectionPlan::class);
    $this->expectExceptionMessage('credential reference');

    new CollectionEndpoint('public community');
});

/** @return array<string, CollectionPlan> */
function plannerOutput(): array
{
    $planner = new MonitoringPlanner(new RecordingExistingMonitoring([42 => [new MonitoredSeries(new ResourceId('interface', 'eth0'), new MetricId('interface.in_octets'), 'legacy:data-query/SNMP - Interface Statistics', 'snmp')]]));
    $gnmi = $planner->plan(PlanningFixture::request([PlanningFixture::openConfig()], deviceId: 43))->plans[0];

    return [
        'gnmi proposed' => $gnmi,
        'gnmi narrowed by an overlap' => $planner->plan(PlanningFixture::request([PlanningFixture::openConfig()]))->plans[0],
        'snmp approved' => $planner->plan(PlanningFixture::request([PlanningFixture::ifMib()], deviceId: 57))->plans[0]->withStatus(PlanStatus::Approved),
    ];
}

function example(string $name): \stdClass
{
    return json_decode((string) file_get_contents(dirname(PackDocuments::EXAMPLE) . '/' . $name), false, 512, JSON_THROW_ON_ERROR);
}
