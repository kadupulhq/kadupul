<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\ResourceGraph\GraphApi;

use Kadupul\IdentityAccess\Contract\GraphAccessGrants;
use Kadupul\IdentityAccess\Contract\GraphScopeGrant;
use Kadupul\ResourceGraph\Application\Error\GraphAlreadyExists;
use Kadupul\ResourceGraph\Application\Error\GraphDeadlineExceeded;
use Kadupul\ResourceGraph\Application\Error\GraphFailedPrecondition;
use Kadupul\ResourceGraph\Application\Error\GraphInternal;
use Kadupul\ResourceGraph\Application\Error\GraphInvalidArgument;
use Kadupul\ResourceGraph\Application\Error\GraphNotFound;
use Kadupul\ResourceGraph\Application\Error\GraphPermissionDenied;
use Kadupul\ResourceGraph\Application\Error\GraphResourceExhausted;
use Kadupul\ResourceGraph\Application\Error\GraphUnauthenticated;
use Kadupul\ResourceGraph\Application\Error\GraphUnavailable;
use Kadupul\ResourceGraph\Application\Port\GraphReader;
use Kadupul\ResourceGraph\Domain\PageCursor;
use Kadupul\ResourceGraph\Domain\ReadSelection;
use Kadupul\ResourceGraph\Domain\ResourceFilter;
use Kadupul\ResourceGraph\Infrastructure\Grpc\GrpcGraphReader;
use Kadupul\ResourceGraph\Infrastructure\Symfony\Api\GraphApiCall;
use Kadupul\ResourceGraph\Infrastructure\Symfony\Api\GraphResourceTypesProvider;
use Kadupul\Tests\IdentityAccess\ApiTestCase;
use Kadupul\Tests\ResourceGraph\FakeGraphReader;
use Kadupul\Tests\ResourceGraph\GraphFixtures;
use Kadupul\Tests\ResourceGraph\WebServiceGraph;

// /v1/graph from the firewall and the grant table to the read port. The daemon is a fake.

abstract class GraphApiFixture extends ApiTestCase
{
    protected const array TABLES = [...parent::TABLES, 'kadupul_graph_grant'];

    protected FakeGraphReader $graph;

    protected function setUp(): void
    {
        parent::setUp();
        $this->graph = new FakeGraphReader();
        $this->container->set(GraphReader::class, $this->graph);
        $this->database->insert('user_auth_realm', ['user_id' => 1, 'realm_id' => 31]);
        $this->grant('user', 1, GraphFixtures::SCOPE);
    }

    protected function grant(string $type, int $id, string $scope, string $effect = 'allow', int $inherit = 1): void
    {
        $this->database->insert('kadupul_graph_grant', [
            'principal_type' => $type, 'principal_id' => $id, 'scope_id' => $scope, 'effect' => $effect,
            'inherit' => $inherit, 'created' => self::NOW, 'created_by' => 1,
        ]);
    }

    /** The authority the last read ran under. */
    protected function access(int $userId = 1): GraphAccessGrants
    {
        $this->get('/v1/graph/resources', $userId);
        expect($this->response()->getStatusCode())->toBe(200, (string) $this->response()->getContent());
        $call = $this->graph->calls[array_key_last($this->graph->calls)];

        return $call[1][0];
    }

    protected function assertNothingRead(): void
    {
        expect($this->graph->calls)->toBe([]);
    }
}

uses(GraphApiFixture::class);

test('a permitted read returns the resource with exact values', function (): void {
    $body = $this->get('/v1/graph/resources/' . GraphFixtures::RESOURCE);

    expect($this->response()->getStatusCode())->toBe(200, (string) $this->response()->getContent())
        ->and($body['name'])->toBe('graph/resources/' . GraphFixtures::RESOURCE)
        ->and($body['scope'])->toBe('graph/scopes/' . GraphFixtures::SCOPE)
        ->and($body['parent'])->toBe('graph/resources/' . GraphFixtures::PARENT)
        ->and($body['displayName'])->toBe('Ethernet1')
        ->and($body['revision'])->toBe('9007199254740993')
        ->and($body['aliases'])->toBeNull()
        ->and($body['readMetadata'])->toBe(['position' => '18446744073709551615', 'effectiveTime' => '2027-01-01T00:00:00Z', 'knownAt' => null, 'warnings' => ['TRUNCATED']])
        ->and(array_column($body['properties'], 'state'))->toBe(['PRESENT', 'STALE', 'PRESENT', 'PRESENT', 'PRESENT', 'UNKNOWN', 'UNSUPPORTED', 'DELETED', 'UNMODELED'])
        ->and(array_column($body['properties'], 'value'))->toBe(['18446744073709551615', '-9223372036854775808', 0.5, false, '', null, null, null, null])
        ->and($body['properties'][0]['valueType'])->toBe('uint64')
        ->and($body['properties'][0]['provenance'])->toBe(['source' => GraphFixtures::SOURCE, 'observation' => 'obs-1', 'schemaPath' => '/interfaces/interface/state', 'sourceTime' => '2026-12-31T23:59:59.5Z'])
        ->and((string) $this->response()->getContent())->toContain('"value":"18446744073709551615"')
        ->and($this->response()->headers->hasCacheControlDirective('private'))->toBeTrue();
});

test('the read runs under the account grants, and aliases come only on request', function (): void {
    $this->grant('user', 1, GraphFixtures::OTHER_SCOPE, 'deny', 0);
    $body = $this->get('/v1/graph/resources/' . GraphFixtures::RESOURCE . '?includeAliases=true&effectiveTime=2027-01-01T00:00:00Z&knownAt=2027-01-01T01:00:00%2B01:00');
    [$access, $id, $selection] = $this->graph->calls[0][1];

    expect($body['aliases'][0]['value'])->toBe('Ethernet1')
        ->and($id)->toBe(GraphFixtures::RESOURCE)
        ->and($selection)->toEqual(new ReadSelection(1_798_761_600_000_000_000, 1_798_761_600_000_000_000, true))
        ->and($access->principal)->toBe('user:1')
        ->and($access->grants)->toEqual([
            new GraphScopeGrant(GraphFixtures::SCOPE, false, true),
            new GraphScopeGrant(GraphFixtures::OTHER_SCOPE, true, false),
        ])
        ->and($access->policyVersion)->toBeGreaterThan(0);
});

test('lists pass filters and the daemon page token through', function (): void {
    $this->graph->nextPageToken = 'opaque.token_1';
    $body = $this->get('/v1/graph/resources?type=ietf.network/Node&scope=graph/scopes/' . GraphFixtures::SCOPE . '&parent=' . GraphFixtures::PARENT . '&includeDescendantScopes=true&pageSize=500&pageToken=previous');
    [, $filter, $page] = $this->graph->calls[0][1];

    expect($body['nextPageToken'])->toBe('opaque.token_1')
        ->and($body['resources'])->toHaveCount(1)
        ->and($filter)->toEqual(new ResourceFilter('ietf.network/Node', GraphFixtures::SCOPE, true, GraphFixtures::PARENT))
        ->and($page)->toEqual(new PageCursor(100, 'previous'));
});

test('scopes, paths and resource types are served', function (): void {
    expect($this->get('/v1/graph/scopes?parent=' . GraphFixtures::ROOT)['scopes'][0]['name'])->toBe('graph/scopes/' . GraphFixtures::SCOPE)
        ->and($this->get('/v1/graph/scopes/' . GraphFixtures::SCOPE)['parent'])->toBe('graph/scopes/' . GraphFixtures::ROOT)
        ->and($this->get('/v1/graph/resources:resolve?path=lab/switch1')['id'])->toBe(GraphFixtures::RESOURCE)
        ->and($this->get('/v1/graph/resourceTypes')['resourceTypes'][0]['type'])->toBe('ietf.network/Node')
        ->and(array_column($this->graph->calls, 0))->toBe(['listScopes', 'getScope', 'resolvePath', 'listResourceTypes'])
        ->and($this->graph->calls[2][1][1])->toBe('lab/switch1');
});

test('every successful graph route states its read position and time selection', function (): void {
    $published = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/docs/api/openapi.json'), true, flags: JSON_THROW_ON_ERROR);
    $parameters = ['{resource}' => GraphFixtures::RESOURCE, '{scope}' => GraphFixtures::SCOPE];
    $required = ['api_graph_resources_resolve' => '?path=lab:nodes/switch1'];
    $seen = 0;
    // Driven by the router, so that a route added later is checked without being listed here.
    foreach ($this->container->get('router')->getRouteCollection()->all() as $name => $route) {
        $path = preg_replace('/\.\{_format\}$/', '', $route->getPath());
        if (!str_starts_with((string) $path, '/v1/graph/')) {
            continue;
        }
        $seen++;
        $uri = strtr((string) $path, $parameters) . ($required[$name] ?? (str_ends_with((string) $path, ':resolve') ? '?path=lab:nodes/switch1' : ''));
        $body = $this->get($uri);

        expect($this->response()->getStatusCode())->toBe(200, "$name: " . $this->response()->getContent())
            ->and($body)->toHaveKey('readMetadata', message: (string) $name)
            ->and(array_keys($body['readMetadata']))->toBe(['position', 'effectiveTime', 'knownAt', 'warnings'], (string) $name)
            ->and($body['readMetadata']['position'])->toMatch('/\A[0-9]+\z/');

        $schema = $published['paths'][$path]['get']['responses']['200']['content']['application/json']['schema']['$ref'] ?? '';
        expect($published['components']['schemas'][basename((string) $schema)]['properties'] ?? [])->toHaveKey('readMetadata', message: "$path in openapi.json");
    }

    expect($seen)->toBeGreaterThanOrEqual(6);
});

test('no daemon message reaches the exception chain the kernel logs', function (string $class): void {
    $hidden = 'scope ks_0000000000000000000000000z "payroll" is hidden';
    try {
        GraphApiCall::run(static fn(): never => throw new $class($hidden));
    } catch (\Throwable $error) {
        $logged = '';
        for ($link = $error; $link !== null; $link = $link->getPrevious()) {
            $logged .= $link::class . ' ' . $link->getMessage() . "\n";
        }
        expect($logged)->not->toContain('payroll')->not->toContain('ks_');

        return;
    }
    $this->fail('The failure was not reported.');
})->with([
    GraphNotFound::class, GraphInvalidArgument::class, GraphFailedPrecondition::class, GraphResourceExhausted::class,
    GraphUnavailable::class, GraphDeadlineExceeded::class, GraphPermissionDenied::class, GraphUnauthenticated::class, GraphInternal::class,
]);

test('an account with no grant reads under an empty list', function (): void {
    $this->database->delete('kadupul_graph_grant', ['principal_id' => 1]);

    expect($this->access()->grants)->toBe([]);
});

test('a hidden resource and an absent one are the same NOT_FOUND', function (): void {
    $bodies = [];
    foreach (['resource is hidden from user:1 in ks_secret', 'no such resource'] as $message) {
        $this->graph->failure = new GraphNotFound($message);
        $this->get('/v1/graph/resources/' . GraphFixtures::RESOURCE);
        $this->assertError(404, 'NOT_FOUND');
        $bodies[] = (string) $this->response()->getContent();
    }

    expect($bodies[0])->toBe($bodies[1]);
});

test('daemon failures map to the error envelope without its message', function (string $class, int $code, string $status): void {
    $this->graph->failure = new $class('secret detail /run/kadupul/graphd.sock');
    foreach (['/v1/graph/resources', '/v1/graph/resources/' . GraphFixtures::RESOURCE, '/v1/graph/scopes', '/v1/graph/resourceTypes'] as $uri) {
        $this->get($uri);
        $this->assertError($code, $status);
        expect((string) $this->response()->getContent())->not->toContain('secret')->not->toContain('graphd');
    }
})->with([
    'unavailable' => [GraphUnavailable::class, 503, 'UNAVAILABLE'],
    'deadline' => [GraphDeadlineExceeded::class, 503, 'UNAVAILABLE'],
    'the daemon refuses this server' => [GraphPermissionDenied::class, 503, 'UNAVAILABLE'],
    'no peer identity' => [GraphUnauthenticated::class, 503, 'UNAVAILABLE'],
    'exhausted' => [GraphResourceExhausted::class, 429, 'RESOURCE_EXHAUSTED'],
    'invalid' => [GraphInvalidArgument::class, 400, 'INVALID_ARGUMENT'],
    'unexpected' => [GraphAlreadyExists::class, 500, 'INTERNAL'],
    'internal' => [GraphInternal::class, 500, 'INTERNAL'],
    'precondition without a token' => [GraphFailedPrecondition::class, 500, 'INTERNAL'],
]);

test('a stale page token is refused as not valid for the list', function (string $uri): void {
    $this->graph->failure = new GraphFailedPrecondition('policy_version changed');
    $this->get($uri . '?pageToken=old');

    $this->assertError(400, 'INVALID_ARGUMENT', ['pageToken' => 'pageToken is not valid for this list.']);
})->with(['/v1/graph/resources', '/v1/graph/scopes']);

test('without the realm nothing is read', function (): void {
    $this->database->delete('user_auth_realm', ['user_id' => 1, 'realm_id' => 31]);

    foreach (['/v1/graph/resources', '/v1/graph/resources/' . GraphFixtures::RESOURCE, '/v1/graph/resources:resolve?path=a', '/v1/graph/scopes', '/v1/graph/scopes/' . GraphFixtures::SCOPE, '/v1/graph/resourceTypes'] as $uri) {
        $this->get($uri);
        $this->assertError(403, 'PERMISSION_DENIED');
    }
    $this->assertNothingRead();
});

test('without a token nothing is read', function (string $uri): void {
    $this->get($uri, userId: null);

    $this->assertError(401, 'UNAUTHENTICATED');
    $this->assertNothingRead();
})->with(['/v1/graph/resources', '/v1/graph/resourceTypes']);

test('a disabled account cannot read', function (): void {
    $this->addUser(2, 'reader', [8, 31]);
    $token = $this->issue(2);
    $this->database->update('user_auth', ['enabled' => ''], ['id' => 2]);
    $request = \Symfony\Component\HttpFoundation\Request::create('http://localhost/v1/graph/resources', server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'REMOTE_ADDR' => '192.0.2.1']);

    expect($this->kernel->handle($request)->getStatusCode())->toBeIn([401, 403]);
    $this->assertNothingRead();
});

test('malformed input is refused before the daemon is asked', function (string $uri, string $field, string $message): void {
    $this->get($uri);

    $this->assertError(400, 'INVALID_ARGUMENT', [$field => $message]);
    $this->assertNothingRead();
})->with([
    ['/v1/graph/resources/kr_short', 'resource', 'resource is not a valid identifier.'],
    ['/v1/graph/resources/ks_00000000000000000000000001', 'resource', 'resource is not a valid identifier.'],
    ['/v1/graph/resources/kr_0000000000000000000000000i', 'resource', 'resource is not a valid identifier.'],
    ['/v1/graph/scopes/7', 'scope', 'scope is not a valid identifier.'],
    ['/v1/graph/resources?scope=kr_00000000000000000000000001', 'scope', 'scope is not a valid identifier.'],
    ['/v1/graph/resources?parent=1', 'parent', 'parent is not a valid identifier.'],
    ['/v1/graph/resources?type=Node', 'type', 'type must be a resource type such as ietf.network/Node.'],
    ['/v1/graph/resources?includeDescendantScopes=yes', 'includeDescendantScopes', 'includeDescendantScopes must be one of true, false.'],
    ['/v1/graph/resources?color=red', 'color', 'This request has no such parameter.'],
    ['/v1/graph/resources?type[]=a', 'type', 'type must have one value.'],
    ['/v1/graph/resources?pageSize=-1', 'pageSize', 'pageSize must be a whole number that is not negative.'],
    ['/v1/graph/resources?pageToken=%00', 'pageToken', 'pageToken must be UTF-8 text of at most 2048 bytes.'],
    ['/v1/graph/resources:resolve', 'path', 'path is required.'],
    ['/v1/graph/resources:resolve?path=a&effectiveTime=yesterday', 'effectiveTime', 'effectiveTime must be an RFC 3339 time such as 2027-01-01T00:00:00Z.'],
]);

test('the policy version changes with what the account is granted', function (): void {
    $seen = [$this->access()->policyVersion];
    $change = function (callable $apply) use (&$seen): void {
        $apply();
        $seen[] = $this->access()->policyVersion;
    };
    expect($this->access()->policyVersion)->toBe($seen[0]);

    $change(fn() => $this->grant('user', 1, GraphFixtures::OTHER_SCOPE));
    $change(fn() => $this->database->update('kadupul_graph_grant', ['inherit' => 0], ['scope_id' => GraphFixtures::OTHER_SCOPE]));
    $change(function (): void {
        $this->database->insert('user_auth_group', ['id' => 4, 'name' => 'net', 'enabled' => 'on']);
        $this->grant('group', 4, GraphFixtures::ROOT);
        $this->database->insert('user_auth_group_members', ['group_id' => 4, 'user_id' => 1]);
    });
    $change(fn() => $this->database->update('user_auth_group', ['enabled' => ''], ['id' => 4]));
    expect($seen[4])->toBe($seen[2]);
    $change(fn() => $this->database->update('user_auth_group', ['enabled' => 'on'], ['id' => 4]));
    $change(fn() => $this->database->delete('user_auth_group_members', ['group_id' => 4]));
    $change(fn() => $this->database->update('user_auth', ['reset_perms' => 5], ['id' => 1]));

    // Each step differs from the one before it.
    foreach (array_slice($seen, 1) as $index => $version) {
        expect($version)->not->toBe($seen[$index], "step $index");
    }
});

test('no service a web request reaches depends on graph administration', function (): void {
    [$reached, $forbidden] = WebServiceGraph::walk($this->kernel->getProjectDir());

    // The walk has to follow the real wiring for its silence to mean anything.
    expect($reached)->toContain(GrpcGraphReader::class, GraphResourceTypesProvider::class)
        ->and($forbidden)->toBe([]);
});
