<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\ResourceGraph\WireToApi;

use Kadupul\Graph\Rpc\V1 as Wire;
use Kadupul\ResourceGraph\Application\Port\GraphReader;
use Kadupul\ResourceGraph\Infrastructure\Grpc\GrpcGraphReader;
use Kadupul\Tests\IdentityAccess\ApiTestCase;
use Kadupul\Tests\ResourceGraph\CannedResponder;
use Kadupul\Tests\ResourceGraph\GraphFixtures;

// Protobuf bytes on the daemon socket to the API's JSON, through the real client and mapper.

abstract class WireToApiFixture extends ApiTestCase
{
    use CannedResponder;

    protected const array TABLES = [...parent::TABLES, 'kadupul_graph_grant'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->startResponder();
        $this->container->set(GraphReader::class, new GrpcGraphReader($this->client()));
        $this->database->insert('user_auth_realm', ['user_id' => 1, 'realm_id' => 31]);
    }

    protected function tearDown(): void
    {
        $this->stopResponder();
        parent::tearDown();
    }

    /**
     * The contract's names for an enumeration, from the generated class, so that a value added later is included.
     *
     * @param class-string $enum
     * @return array<string, int>
     */
    protected static function values(string $enum, string $prefix): array
    {
        $values = [];
        foreach ((new \ReflectionClass($enum))->getConstants() as $name => $number) {
            if (is_int($number) && $number !== 0) {
                $values[substr((string) $name, strlen($prefix))] = $number;
            }
        }

        return $values;
    }

    protected function resource(int $lifecycle): Wire\Resource
    {
        $value = new Wire\Value();
        $value->setStringValue('x');
        $properties = [];
        foreach (self::values(Wire\PropertyState::class, 'PROPERTY_STATE_') as $name => $state) {
            $properties[] = new Wire\Property(['name' => strtolower($name), 'facet' => Wire\Facet::FACET_OBSERVED_STATE, 'state' => $state, 'value' => $value]);
        }

        return new Wire\Resource(['id' => GraphFixtures::RESOURCE, 'scope_id' => GraphFixtures::SCOPE, 'lifecycle' => $lifecycle, 'properties' => $properties]);
    }
}

uses(WireToApiFixture::class);

test('every property state and lifecycle on the wire stays distinct in the answer', function (): void {
    $states = array_keys(self::values(Wire\PropertyState::class, 'PROPERTY_STATE_'));
    $lifecycles = self::values(Wire\Lifecycle::class, 'LIFECYCLE_');
    expect($states)->toContain('UNMODELED', 'STALE', 'UNSUPPORTED')
        ->and(array_keys($lifecycles))->toContain('ACTIVE', 'DELETED', 'RETIRED', 'CONTESTED');

    foreach ($lifecycles as $name => $lifecycle) {
        $this->reply(new Wire\GetResourceResponse(['resource' => $this->resource($lifecycle), 'metadata' => new Wire\ReadMetadata()]));
        $body = $this->get('/v1/graph/resources/' . GraphFixtures::RESOURCE);

        expect($this->response()->getStatusCode())->toBe(200, (string) $this->response()->getContent())
            ->and($body['lifecycle'])->toBe($name)
            ->and(array_column($body['properties'], 'state'))->toBe($states);
        foreach ($body['properties'] as $property) {
            expect($property['value'])->toBe(in_array($property['state'], ['PRESENT', 'STALE'], true) ? 'x' : null, $property['state']);
        }
    }
});

test('a state or lifecycle the wire leaves unset is outside the contract', function (): void {
    $this->reply(new Wire\GetResourceResponse(['resource' => $this->resource(0), 'metadata' => new Wire\ReadMetadata()]));
    $this->get('/v1/graph/resources/' . GraphFixtures::RESOURCE);

    $this->assertError(500, 'INTERNAL');
});
