<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Platform\OpenApiContract;

use Kadupul\Tests\IdentityAccess\ApiTestCase;
use Symfony\Component\HttpFoundation\Request;

uses(ApiTestCase::class);

const COMMITTED = __DIR__ . '/../../../docs/api/openapi.json';

/** @return array<string, mixed> */
function committed(): array
{
    return json_decode((string) file_get_contents(COMMITTED), true, flags: JSON_THROW_ON_ERROR);
}

/**
 * The operation of each path.
 *
 * @return array<string, array<string, mixed>>
 */
function operations(): array
{
    return array_map(static fn(array $path): array => $path['get'], committed()['paths']);
}

/**
 * Every place where a schema has a $ref.
 *
 * @param array<array-key, mixed> $node
 * @return list<string>
 */
function references(array $node): array
{
    $found = [];
    array_walk_recursive($node, static function (mixed $value, string|int $key) use (&$found): void {
        if ($key === '$ref') {
            $found[] = $value;
        }
    });

    return array_values(array_unique($found));
}

test('the document needs a token', function (): void {
    $this->get('/v1/openapi.json', userId: null);

    $this->assertError(401, 'UNAUTHENTICATED');
});

test('the served document is the committed one', function (): void {
    $this->get('/v1/openapi.json');

    expect($this->response()->getStatusCode())->toBe(200)
        ->and($this->response()->headers->get('Content-Type'))->toBe('application/json')
        ->and($this->response()->headers->hasCacheControlDirective('no-store'))->toBeTrue();
    self::assertSame(
        rtrim((string) file_get_contents(COMMITTED)),
        $this->response()->getContent(),
        'The API changed. Review the change, then run: php bin/console api:openapi:export --output=docs/api/openapi.json',
    );
});

test('the document names the directory Kadupul is installed in', function (): void {
    $request = Request::create('http://localhost/monitor/v1/openapi.json', server: [
        'SCRIPT_NAME' => '/monitor/index.php', 'SCRIPT_FILENAME' => '/srv/monitor/index.php', 'PHP_SELF' => '/monitor/index.php',
        'HTTP_AUTHORIZATION' => 'Bearer ' . $this->issue(), 'REMOTE_ADDR' => '192.0.2.1',
    ]);
    $document = json_decode((string) $this->kernel->handle($request)->getContent(), true);

    expect($document['servers'])->toBe([['url' => '/monitor', 'description' => '']]);
});

test('the document lists the read operations and nothing else', function (): void {
    $document = committed();

    expect($document['openapi'])->toBe('3.1.0')
        ->and(array_keys($document['paths']))->toEqualCanonicalizing([
            '/v1/alertRules', '/v1/devices', '/v1/devices/{device}', '/v1/graphs', '/v1/graphs/{graph}', '/v1/incidents', '/v1/openapi.json', '/v1/sites',
            '/v1/graph/resourceTypes', '/v1/graph/resources', '/v1/graph/resources/{resource}', '/v1/graph/resources:resolve', '/v1/graph/scopes', '/v1/graph/scopes/{scope}',
        ])
        ->and(array_unique(array_merge(...array_values(array_map(array_keys(...), $document['paths'])))))->toBe(['get'])
        ->and(array_column(operations(), 'operationId'))->toEqualCanonicalizing([
            'listAlertRules', 'listDevices', 'getDevice', 'listGraphs', 'getGraph', 'listIncidents', 'getOpenApi', 'listSites',
            'getGraphResourceTypes', 'listGraphResources', 'getGraphResource', 'resolveGraphResource', 'listGraphScopes', 'getGraphScope',
        ]);
});

test('every operation needs the bearer token', function (): void {
    $document = committed();

    expect($document['components']['securitySchemes'])->toHaveCount(1)
        ->and($document['components']['securitySchemes']['apiToken'])->toMatchArray(['type' => 'http', 'scheme' => 'bearer'])
        ->and($document['security'])->toBe([['apiToken' => []]])
        ->and(array_filter(operations(), static fn(array $operation): bool => isset($operation['security'])))->toBe([]);
});

test('every operation documents its errors with the error body', function (): void {
    foreach (operations() as $path => $operation) {
        $list = str_starts_with($operation['operationId'], 'list');
        $invalid = $list || str_starts_with($path, '/v1/graph/');
        $missing = str_contains($path, '{') || str_starts_with($operation['operationId'], 'resolve');
        $expected = [200, ...($invalid ? [400] : []), 401, 403, ...($missing ? [404] : []), 429, 'default'];
        expect(array_keys($operation['responses']))->toBe($expected, $path);
        foreach (array_slice($operation['responses'], 1, preserve_keys: true) as $status => $response) {
            expect($response['content'])->toBe(['application/json' => ['schema' => ['$ref' => '#/components/schemas/Error']]], "$path $status");
        }
        expect(array_keys($operation['responses'][429]['headers']))->toBe(['Retry-After']);
    }
});

test('every list operation documents paging', function (): void {
    $lists = array_filter(operations(), static fn(array $operation): bool => str_starts_with($operation['operationId'], 'list'));

    expect($lists)->toHaveCount(7);
    foreach (operations() as $path => $operation) {
        $parameters = array_column($operation['parameters'] ?? [], null, 'name');
        expect(isset($parameters['pageSize'], $parameters['pageToken']))->toBe(isset($lists[$path]), $path);
        if (isset($lists[$path])) {
            expect($parameters['pageSize']['schema'])->toBe(['type' => 'integer', 'minimum' => 0, 'default' => 25]);
        }
    }
});

test('schemas have the names of the types they describe and all of them exist', function (): void {
    $document = committed();
    $schemas = $document['components']['schemas'];

    expect(array_keys($schemas))->toEqualCanonicalizing([
        'AlertRule', 'AlertRuleList', 'BaselineCondition', 'Device', 'DeviceDetail', 'DeviceList', 'Error',
        'Graph', 'GraphList', 'Incident',
        'GraphAliasView', 'GraphNode', 'GraphNodeDetail', 'GraphNodeList', 'GraphPropertyTypeView', 'GraphPropertyView', 'GraphProvenanceView',
        'GraphReadMetadata', 'GraphResourceTypeList', 'GraphResourceTypeView', 'GraphScopeDetail', 'GraphScopeList', 'GraphScopeView', 'IncidentList', 'Site', 'SiteList', 'ThresholdCondition',
    ])->and(references($document))->toEqualCanonicalizing(array_map(static fn(string $name): string => "#/components/schemas/$name", array_keys($schemas)));
    foreach ($schemas as $name => $schema) {
        // Every field is always in the response; one without a value is null.
        expect($schema['required'])->toBe(array_keys($schema['properties']), $name);
        foreach ($schema['properties'] as $field => $property) {
            expect($property)->not->toBe([], "$name.$field")->and($property['items'] ?? ['type'])->not->toBe([], "$name.$field");
        }
    }
});

test('the fields that need explaining are explained', function (): void {
    $schemas = committed()['components']['schemas'];

    expect($schemas['DeviceList']['properties']['nextPageToken']['description'])->toBe('null on the last page')
        ->and($schemas['Incident']['properties']['endTime']['description'])->toBe('null while the incident is active')
        ->and($schemas['ThresholdCondition']['properties']['comparator']['enum'])->toBe(['GREATER_THAN', 'GREATER_OR_EQUAL', 'LESS_THAN', 'LESS_OR_EQUAL'])
        ->and($schemas['BaselineCondition']['properties']['direction']['enum'])->toBe(['ABOVE', 'BELOW', 'BOTH'])
        ->and($schemas['Incident']['properties']['openTime']['format'])->toBe('date-time');
});

test('an error response has the documented fields', function (): void {
    $error = committed()['components']['schemas']['Error']['properties']['error'];
    $body = $this->get('/v1/devices?pageSize=-1');

    expect(array_keys($body))->toBe(['error'])
        ->and(array_keys($body['error']))->toBe(array_keys($error['properties']))
        ->and($error['required'])->toBe(['code', 'message', 'status'])
        ->and($error['properties']['status']['enum'])->toContain($body['error']['status'], 'UNAUTHENTICATED', 'NOT_FOUND', 'UNAVAILABLE')
        ->and(array_keys($body['error']['details'][0]))->toBe(array_keys($error['properties']['details']['items']['properties']))
        ->and(array_keys($body['error']['details'][0]['fieldViolations'][0]))->toBe(array_keys($error['properties']['details']['items']['properties']['fieldViolations']['items']['properties']));
});
