<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\ResourceGraph\MessageMapping;

use Kadupul\Graph\Rpc\V1 as Wire;
use Kadupul\ResourceGraph\Application\Error\GraphInternal;
use Kadupul\ResourceGraph\Domain\Alias;
use Kadupul\ResourceGraph\Domain\PropertyType;
use Kadupul\ResourceGraph\Domain\Provenance;
use Kadupul\ResourceGraph\Infrastructure\Grpc\MessageMapper;

// What resource.proto and registry.proto say an answer carries, read into the
// domain. Each field gets its own text so a swapped pair is visible.

/** @param array<string, mixed> $with */
function resource(array $with): Wire\Resource
{
    return new Wire\Resource($with + ['lifecycle' => Wire\Lifecycle::LIFECYCLE_ACTIVE, 'revision' => 1]);
}

test('an alias keeps every part of its identity and its validity interval', function (): void {
    $mapped = MessageMapper::resource(resource(['aliases' => [new Wire\Alias([
        'provider' => 'openconfig', 'authority' => 'kr_node', 'scope_id' => 'ks_lab',
        'resource_type' => 'openconfig.interfaces/Interface', 'kind' => 'yang-key', 'value' => 'name=Ethernet1',
        'incarnation' => 'boot-7', 'valid_from_ns' => 1_798_761_600_000_000_001,
        'recorded_at_ns' => 1_798_761_600_500_000_000,
    ])]]));

    // valid_to_ns is zero, which means not set: the alias is still current.
    expect($mapped->aliases)->toEqual([new Alias(
        'openconfig',
        'kr_node',
        'ks_lab',
        'openconfig.interfaces/Interface',
        'yang-key',
        'name=Ethernet1',
        'boot-7',
        '2027-01-01T00:00:00.000000001Z',
        null,
        '2027-01-01T00:00:00.5Z',
    )]);
});

test('provenance names the source, the observation and the path, with the source time when there is one', function (int $nanos, ?string $time): void {
    $mapped = MessageMapper::resource(resource(['properties' => [new Wire\Property([
        'name' => 'oper-status', 'facet' => Wire\Facet::FACET_OBSERVED_STATE, 'state' => Wire\PropertyState::PROPERTY_STATE_UNKNOWN,
        'provenance' => new Wire\Provenance([
            'source_id' => 'kc_source', 'observation_id' => 'ko_observation',
            'schema_path' => '/interfaces/interface/state/oper-status', 'source_time_ns' => $nanos,
        ]),
    ])]]));

    expect($mapped->properties[0]->provenance)
        ->toEqual(new Provenance('kc_source', 'ko_observation', '/interfaces/interface/state/oper-status', $time));
})->with([
    'reported by the source' => [1_798_761_600_000_000_000, '2027-01-01T00:00:00Z'],
    'not set' => [0, null],
]);

test('a property without provenance has none', function (): void {
    $mapped = MessageMapper::resource(resource(['properties' => [new Wire\Property([
        'name' => 'mtu', 'facet' => Wire\Facet::FACET_REPORTED_CONFIG, 'state' => Wire\PropertyState::PROPERTY_STATE_UNSUPPORTED,
    ])]]));

    expect($mapped->properties[0]->provenance)->toBeNull()->and($mapped->properties[0]->value)->toBeNull();
});

test('a registered property keeps its type, facets, unit and binding', function (): void {
    $type = MessageMapper::resourceType(new Wire\ResourceType([
        'type' => 'openconfig.interfaces/Interface',
        'properties' => [new Wire\PropertyType([
            'name' => 'oper-status', 'value_type' => 'enum', 'facets' => ['OBSERVED_STATE', 'DERIVED'], 'unit' => 'none',
            'enum_values' => ['UP', 'DOWN'], 'schema_path' => '/interfaces/interface/state/oper-status',
            'binding' => 'state/oper-status', 'description' => 'Operational state.',
        ])],
    ]));

    expect($type->properties)->toEqual([new PropertyType(
        'oper-status',
        'enum',
        ['OBSERVED_STATE', 'DERIVED'],
        'none',
        ['UP', 'DOWN'],
        '/interfaces/interface/state/oper-status',
        'state/oper-status',
        'Operational state.',
    )]);
});

test('a resource whose lifecycle is not stated is outside the contract', function (): void {
    expect(fn() => MessageMapper::resource(resource(['lifecycle' => Wire\Lifecycle::LIFECYCLE_UNSPECIFIED])))
        ->toThrow(GraphInternal::class);
});
