<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\ResourceGraph\GrpcWebClientContract;

use Kadupul\Graph\Rpc\V1 as Wire;
use Kadupul\IdentityAccess\Contract\GraphAccessGrants;
use Kadupul\IdentityAccess\Contract\GraphScopeGrant;
use Kadupul\ResourceGraph\Application\Error\GraphDeadlineExceeded;
use Kadupul\ResourceGraph\Application\Error\GraphInternal;
use Kadupul\ResourceGraph\Application\Error\GraphNotFound;
use Kadupul\ResourceGraph\Application\Error\GraphResourceExhausted;
use Kadupul\ResourceGraph\Application\Error\GraphUnavailable;
use Kadupul\ResourceGraph\Domain\PageCursor;
use Kadupul\ResourceGraph\Domain\PropertyState;
use Kadupul\ResourceGraph\Domain\ReadSelection;
use Kadupul\ResourceGraph\Domain\ResourceFilter;
use Kadupul\ResourceGraph\Domain\SourceDefinition;
use Kadupul\ResourceGraph\Domain\SourcePhase;
use Kadupul\ResourceGraph\Infrastructure\Grpc\GrpcGraphAdministration;
use Kadupul\ResourceGraph\Infrastructure\Grpc\GrpcGraphReader;
use Kadupul\ResourceGraph\Infrastructure\Grpc\GrpcWebClient;
use Kadupul\ResourceGraph\Infrastructure\Grpc\GrpcWebCodec;
use Kadupul\Tests\ResourceGraph\CannedResponder;
use Kadupul\Tests\ResourceGraph\GraphFixtures;
use PHPUnit\Framework\TestCase;

// The real client against a canned responder on a real Unix socket. The daemon is not involved.

abstract class ResponderFixture extends TestCase
{
    use CannedResponder;

    protected function setUp(): void
    {
        $this->startResponder();
    }

    protected function tearDown(): void
    {
        $this->stopResponder();
    }

    protected static function access(): GraphAccessGrants
    {
        return new GraphAccessGrants('user:12', [new GraphScopeGrant(GraphFixtures::SCOPE, true, false)], 7);
    }
}

uses(ResponderFixture::class);

function wireResource(): Wire\Resource
{
    $value = new Wire\Value();
    $value->setUintValue(-1);

    return new Wire\Resource([
        'id' => GraphFixtures::RESOURCE, 'type' => 'ietf.network/Node', 'schema_version' => '1', 'scope_id' => GraphFixtures::SCOPE,
        'lifecycle' => Wire\Lifecycle::LIFECYCLE_ACTIVE, 'revision' => 2, 'name' => 'switch1', 'path' => 'lab/switch1',
        'properties' => [
            new Wire\Property(['name' => 'octets', 'facet' => Wire\Facet::FACET_OBSERVED_STATE, 'state' => Wire\PropertyState::PROPERTY_STATE_PRESENT, 'value' => $value]),
            // A value sent with UNKNOWN is not passed on.
            new Wire\Property(['name' => 'speed', 'facet' => Wire\Facet::FACET_OBSERVED_STATE, 'state' => Wire\PropertyState::PROPERTY_STATE_UNKNOWN, 'value' => $value]),
        ],
    ]);
}

test('a read sends gRPC-Web with its deadline and the access context', function (): void {
    $this->reply(new Wire\GetResourceResponse(['resource' => wireResource(), 'metadata' => new Wire\ReadMetadata(['position' => 9])]));

    $result = (new GrpcGraphReader($this->client(1500)))->getResource(self::access(), GraphFixtures::RESOURCE, new ReadSelection(5, 6, true));

    [$head, $request] = $this->received(new Wire\GetResourceRequest());
    expect($head)->toStartWith('POST /kadupul.graph.v1.GraphRead/GetResource HTTP/1.1')
        ->toContain('Content-Type: application/grpc-web+proto')
        ->toContain('grpc-timeout: 1500m')
        ->and($request->getId())->toBe(GraphFixtures::RESOURCE)
        ->and($request->getAccess()->getPrincipal())->toBe('user:12')
        ->and((int) $request->getAccess()->getPolicyVersion())->toBe(7)
        ->and($request->getAccess()->getRequestId())->toMatch('/\A[0-9a-f]{32}\z/')
        ->and($request->getAccess()->getGrants()[0]->getEffect())->toBe(Wire\Effect::EFFECT_DENY)
        ->and($request->getAccess()->getGrants()[0]->getInherit())->toBeFalse()
        ->and($request->getOptions()->getIncludeAliases())->toBeTrue()
        ->and($result->resource->properties[0]->value?->value)->toBe('18446744073709551615')
        ->and($result->resource->properties[1]->state)->toBe(PropertyState::Unknown)
        ->and($result->resource->properties[1]->value)->toBeNull()
        ->and($result->metadata->position)->toBe('9');
});

test('a list sends its filter and page and reads the next token', function (): void {
    $this->reply(new Wire\ListResourcesResponse(['resources' => [wireResource()], 'next_page_token' => 'n', 'metadata' => new Wire\ReadMetadata()]));

    $page = (new GrpcGraphReader($this->client()))->listResources(self::access(), new ResourceFilter('ietf.network/Node', GraphFixtures::SCOPE, true), new PageCursor(25, 't'), new ReadSelection());

    [, $request] = $this->received(new Wire\ListResourcesRequest());
    expect($request->getType())->toBe('ietf.network/Node')
        ->and($request->getIncludeDescendantScopes())->toBeTrue()
        ->and($request->getPage()->getPageSize())->toBe(25)
        ->and($request->getPage()->getPageToken())->toBe('t')
        ->and($page->nextPageToken)->toBe('n')
        ->and($page->resources)->toHaveCount(1);
});

test('administrative calls carry the actor, the key and an exact revision', function (): void {
    $admin = new GrpcGraphAdministration($this->client());
    $this->reply(new Wire\ScopeChange(['scope' => new Wire\Scope(['id' => GraphFixtures::SCOPE, 'name' => 'lab', 'revision' => 4]), 'position' => 11]));

    $change = $admin->renameScope('user:1', 'key-1', GraphFixtures::SCOPE, 'lab', '18446744073709551615');

    [$head, $request] = $this->received(new Wire\RenameScopeRequest());
    expect($head)->toStartWith('POST /kadupul.graph.v1.GraphAdmin/RenameScope ')
        ->and($request->getActor()->getPrincipal())->toBe('user:1')
        ->and($request->getIdempotencyKey())->toBe('key-1')
        ->and((string) $request->getExpectedRevision())->toBe('-1')
        ->and($change->position)->toBe('11')
        ->and($change->scope->revision)->toBe('4');

    $this->reply(new Wire\SourceChange(['source' => new Wire\Source(['id' => GraphFixtures::SOURCE, 'name' => 'sw', 'settings' => ['target' => 'sw'], 'enabled' => true]), 'position' => 12]));
    $source = $admin->upsertSource('user:1', 'key-2', new SourceDefinition('sw', 'gnmi', GraphFixtures::SCOPE, 'sw:57400', 'file:sw.toml', ['target' => 'sw'], true));
    [, $upsert] = $this->received(new Wire\UpsertSourceRequest());
    expect($upsert->getSource()->getCredentialRef())->toBe('file:sw.toml')
        ->and($source->source->definition->settings)->toBe(['target' => 'sw']);

    $this->reply(new Wire\SourceStatus(['source_id' => GraphFixtures::SOURCE, 'phase' => Wire\SourceStatus\Phase::PHASE_LIVE, 'resources_observed' => 3]));
    expect($admin->sourceStatus('sw')->phase)->toBe(SourcePhase::Live);

    $this->reply(new Wire\GetStatusResponse(['ready' => true, 'root_scope_id' => GraphFixtures::ROOT, 'contract_versions' => ['v1']]));
    expect($admin->status()->rootScopeId)->toBe(GraphFixtures::ROOT);
});

test('a trailers-only status in the HTTP headers is an exception', function (): void {
    $this->answer('', ['grpc-status: 5', 'grpc-message: gone']);

    expect(fn() => (new GrpcGraphReader($this->client()))->listResourceTypes())->toThrow(GraphNotFound::class, 'gone');
});

test('a response over the limit is refused while it is read', function (): void {
    $this->answer(GrpcWebCodec::frame(str_repeat('x', 2000)));

    expect(fn() => (new GrpcGraphReader($this->client(limit: 1000)))->listResourceTypes())->toThrow(GraphResourceExhausted::class);
});

test('the deadline is enforced by the client', function (): void {
    $this->answer('', delayMs: 3000);
    $started = microtime(true);

    expect(fn() => (new GrpcGraphReader($this->client(200)))->listResourceTypes())->toThrow(GraphDeadlineExceeded::class)
        ->and(microtime(true) - $started)->toBeLessThan(2.0);
});

test('a broken or failing server is an error', function (): void {
    $this->answer(GrpcWebCodec::frame('abc'));
    expect(fn() => (new GrpcGraphReader($this->client()))->listResourceTypes())->toThrow(GraphInternal::class);

    $this->answer('nope', status: '500 Internal Server Error');
    expect(fn() => (new GrpcGraphReader($this->client()))->listResourceTypes())->toThrow(GraphUnavailable::class);
});

test('an unset or absent socket is unavailable and the path is not named', function (?string $socket): void {
    try {
        (new GrpcGraphReader(new GrpcWebClient($socket, 500)))->listResourceTypes();
        $this->fail('The call succeeded.');
    } catch (GraphUnavailable $error) {
        expect($error->getMessage())->not->toContain('/nonexistent');
    }
})->with([null, '', '/nonexistent/graphd.sock']);

test('the resource type list reads its position and time selection', function (): void {
    $this->reply(new Wire\ListResourceTypesResponse([
        'resource_types' => [new Wire\ResourceType(['type' => 'ietf.network/Node'])],
        'read_metadata' => new Wire\ReadMetadata(['position' => 17, 'effective_time_ns' => 1_798_761_600_000_000_000, 'known_at_ns' => 1_798_761_600_000_000_000]),
    ]));

    $catalog = (new GrpcGraphReader($this->client()))->listResourceTypes();

    expect($catalog->types[0]->type)->toBe('ietf.network/Node')
        ->and($catalog->metadata->position)->toBe('17')
        ->and($catalog->metadata->effectiveTime)->toBe('2027-01-01T00:00:00Z')
        ->and($catalog->metadata->knownAt)->toBe('2027-01-01T00:00:00Z');
});

test('a resource type list without its position is outside the contract', function (): void {
    $this->reply(new Wire\ListResourceTypesResponse());

    expect(fn() => (new GrpcGraphReader($this->client()))->listResourceTypes())->toThrow(GraphInternal::class);
});

test('an unmodeled property has its state and no value, even if one is sent', function (): void {
    $value = new Wire\Value();
    $value->setStringValue('HALF');
    $resource = wireResource();
    $resource->setProperties([new Wire\Property(['name' => 'duplex', 'facet' => Wire\Facet::FACET_OBSERVED_STATE, 'state' => Wire\PropertyState::PROPERTY_STATE_UNMODELED, 'value' => $value])]);
    $this->reply(new Wire\GetResourceResponse(['resource' => $resource, 'metadata' => new Wire\ReadMetadata()]));

    $property = (new GrpcGraphReader($this->client()))->getResource(self::access(), GraphFixtures::RESOURCE, new ReadSelection())->resource->properties[0];

    expect($property->state)->toBe(PropertyState::Unmodeled)
        ->and($property->value)->toBeNull();
});

test('status answers carry the store state, refusals and advertised models', function (): void {
    $admin = new GrpcGraphAdministration($this->client());
    $this->reply(new Wire\SourceStatus([
        'source_id' => GraphFixtures::SOURCE, 'phase' => Wire\SourceStatus\Phase::PHASE_DEGRADED,
        'unmodeled_properties' => 2, 'last_refusal' => 'enum ietf.network/Node name',
        'advertised_models' => [new Wire\AdvertisedModel(['name' => 'openconfig-interfaces', 'organization' => 'OpenConfig', 'version' => '3.0.0'])],
        'advertised_at_ns' => 1_798_761_600_000_000_000,
    ]));
    $status = $admin->sourceStatus('sw');

    expect($status->unmodeledProperties)->toBe('2')
        ->and($status->lastRefusal)->toBe('enum ietf.network/Node name')
        ->and($status->advertisedModels[0]->name)->toBe('openconfig-interfaces')
        ->and($status->advertisedModels[0]->organization)->toBe('OpenConfig')
        ->and($status->advertisedModels[0]->version)->toBe('3.0.0')
        ->and($status->advertisedTime)->toBe('2027-01-01T00:00:00Z');

    $this->reply(new Wire\GetStatusResponse(['ready' => true, 'store_writable' => false, 'store_error' => 'locked']));
    $daemon = $admin->status();

    expect($daemon->storeWritable)->toBeFalse()
        ->and($daemon->storeError)->toBe('locked');
});

test('a scope read sends the access context, the id and the time selection', function (): void {
    $this->reply(new Wire\GetScopeResponse(['scope' => new Wire\Scope(['id' => GraphFixtures::SCOPE]), 'metadata' => new Wire\ReadMetadata()]));

    (new GrpcGraphReader($this->client()))->getScope(self::access(), GraphFixtures::SCOPE, new ReadSelection(5, 6));

    [$head, $request] = $this->received(new Wire\GetScopeRequest());
    $access = $request->getAccess();
    expect($head)->toStartWith('POST /kadupul.graph.v1.GraphRead/GetScope ')
        ->and($request->getId())->toBe(GraphFixtures::SCOPE)
        ->and($access?->getPrincipal())->toBe('user:12')
        ->and((int) $access?->getPolicyVersion())->toBe(7)
        ->and($access?->getGrants()[0]->getScopeId())->toBe(GraphFixtures::SCOPE)
        ->and($access?->getGrants()[0]->getEffect())->toBe(Wire\Effect::EFFECT_DENY)
        ->and((int) $request->getOptions()?->getEffectiveTimeNs())->toBe(5)
        ->and((int) $request->getOptions()?->getKnownAtNs())->toBe(6);
});

test('a resource list sends the parent filter', function (): void {
    $this->reply(new Wire\ListResourcesResponse(['metadata' => new Wire\ReadMetadata()]));

    (new GrpcGraphReader($this->client()))->listResources(self::access(), new ResourceFilter(parentId: GraphFixtures::PARENT), new PageCursor(25, ''), new ReadSelection());

    [, $request] = $this->received(new Wire\ListResourcesRequest());
    expect($request->getParentId())->toBe(GraphFixtures::PARENT);
});
