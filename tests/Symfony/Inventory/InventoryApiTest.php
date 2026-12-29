<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Inventory\InventoryApi;

use Kadupul\Tests\IdentityAccess\ApiTestCase;

// Devices and sites over /v1, from the firewall to the cacti.sql tables.

abstract class InventoryApiFixture extends ApiTestCase
{
    protected const array TABLES = [...parent::TABLES, 'host', 'sites', 'graph_local', 'user_auth_perms', 'user_auth_group_perms'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->database->insert('user_auth_realm', ['user_id' => 1, 'realm_id' => 3]);
        $this->database->insert('sites', ['id' => 3, 'name' => 'Oslo', 'city' => 'Oslo', 'state' => 'Viken', 'country' => 'Norway', 'notes' => 'secret site note']);
        $this->database->insert('sites', ['id' => 4, 'name' => 'Turin', 'city' => 'Torino', 'state' => '', 'country' => 'Italy']);
        $this->device(7, 'core', ['hostname' => '192.0.2.7', 'status' => 3, 'site_id' => 3, 'location' => 'Rack 1', 'external_id' => 'A-7', 'notes' => 'secret note', 'snmp_community' => 'secret-community', 'snmp_password' => 'secret-auth']);
        $this->device(8, 'edge', ['hostname' => 'edge.example', 'status' => 1, 'site_id' => 4]);
        $this->device(9, 'spare', ['status' => 0, 'disabled' => 'on']);
    }

    /** @param array<string, int|string> $values */
    protected function device(int $id, string $name, array $values = []): void
    {
        $this->database->insert('host', $values + ['id' => $id, 'description' => $name, 'hostname' => $name, 'location' => '', 'external_id' => '', 'site_id' => 0]);
    }

    /** Account 2 manages devices and may see only device 7. */
    protected function addScopedAccount(): void
    {
        $this->addUser(2, 'scoped', [8, 3]);
        $this->database->update('user_auth', ['policy_graphs' => 2, 'policy_hosts' => 2, 'policy_graph_templates' => 2], ['id' => 2]);
        $this->database->insert('user_auth_perms', ['user_id' => 2, 'item_id' => 7, 'type' => 3]);
    }

    /** @return list<string> */
    protected function names(string $uri, string $list = 'devices', int $userId = 1): array
    {
        $body = $this->get($uri, $userId);
        expect($this->response()->getStatusCode())->toBe(200, (string) $this->response()->getContent());

        return array_column($body[$list], 'name');
    }
}

uses(InventoryApiFixture::class);

test('devices are listed by name', function (): void {
    expect($this->get('/v1/devices?pageSize=2'))->toBe([
        'devices' => [
            ['name' => 'devices/7', 'displayName' => 'core', 'hostname' => '192.0.2.7', 'state' => 'UP', 'disabled' => false, 'location' => 'Rack 1', 'externalId' => 'A-7'],
            ['name' => 'devices/8', 'displayName' => 'edge', 'hostname' => 'edge.example', 'state' => 'DOWN', 'disabled' => false, 'location' => '', 'externalId' => ''],
        ],
        'nextPageToken' => json_decode((string) $this->response()->getContent(), true)['nextPageToken'],
    ])
        ->and($this->response()->getStatusCode())->toBe(200)
        ->and($this->response()->headers->get('Content-Type'))->toStartWith('application/json')
        ->and($this->response()->headers->hasCacheControlDirective('private'))->toBeTrue()
        ->and((string) $this->response()->getContent())->not->toContain('secret');
});

test('a device has its site', function (): void {
    expect($this->get('/v1/devices/7'))->toBe([
        'name' => 'devices/7', 'displayName' => 'core', 'hostname' => '192.0.2.7', 'state' => 'UP', 'disabled' => false,
        'location' => 'Rack 1', 'externalId' => 'A-7', 'site' => 'sites/3', 'siteDisplayName' => 'Oslo',
    ])
        ->and((string) $this->response()->getContent())->not->toContain('secret');
});

test('a device without a site has null for it', function (): void {
    $this->device(10, 'orphan', ['site_id' => 99]);

    foreach ([9, 10] as $id) {
        expect($this->get('/v1/devices/' . $id))->toMatchArray(['site' => null, 'siteDisplayName' => null]);
    }
});

test('pages follow each other until the last', function (string $list): void {
    $first = $this->get("/v1/$list?pageSize=1");
    $second = $this->get("/v1/$list?pageSize=1&pageToken=" . $first['nextPageToken']);
    $rest = $this->get("/v1/$list?pageSize=100&pageToken=" . $first['nextPageToken']);

    expect($first[$list])->toHaveCount(1)
        ->and($second[$list])->toHaveCount(1)
        ->and($second[$list][0]['name'])->not->toBe($first[$list][0]['name'])
        ->and($rest[$list][0])->toBe($second[$list][0])
        ->and($rest)->toHaveKey('nextPageToken', null);
})->with(['devices', 'sites']);

test('devices are filtered', function (string $query, array $expected): void {
    expect($this->names('/v1/devices?' . $query))->toBe($expected);
})->with([
    'by text' => ['query=EDGE', ['devices/8']],
    'by address' => ['query=192.0.2', ['devices/7']],
    'by a wildcard, literally' => ['query=%25', []],
    'up' => ['state=UP', ['devices/7']],
    'down' => ['state=DOWN', ['devices/8']],
    'recovering' => ['state=RECOVERING', []],
    'error' => ['state=ERROR', []],
    'disabled' => ['disabled=true', ['devices/9']],
    'enabled' => ['disabled=false', ['devices/7', 'devices/8']],
    'by site' => ['site=sites/4', ['devices/8']],
    'by a site that does not exist' => ['site=sites/99', []],
    'by several' => ['site=sites/3&state=UP&query=core', ['devices/7']],
]);

test('a list request that cannot be read names the field', function (string $uri, string $field): void {
    $this->get('/v1/' . $uri);
    $error = json_decode((string) $this->response()->getContent(), true)['error'];

    expect($this->response()->getStatusCode())->toBe(400)
        ->and($error['status'])->toBe('INVALID_ARGUMENT')
        ->and(array_column($error['details'][0]['fieldViolations'], 'field'))->toBe([$field]);
})->with([
    ['devices?state=SIDEWAYS', 'state'], ['devices?state=up', 'state'], ['devices?disabled=on', 'disabled'], ['devices?site=3', 'site'],
    ['devices?query[]=x', 'query'], ['devices?pageSize=-1', 'pageSize'], ['devices?pageToken=x', 'pageToken'], ['devices?colour=red', 'colour'],
    ['sites?query[]=x', 'query'], ['sites?state=UP', 'state'], ['sites?pageSize=x', 'pageSize'],
]);

test('a page token of one list is refused by another', function (): void {
    $token = $this->get('/v1/sites?pageSize=1')['nextPageToken'];

    $this->get('/v1/devices?pageSize=1&pageToken=' . $token);
    expect($this->response()->getStatusCode())->toBe(400);
    $token = $this->get('/v1/devices?pageSize=1')['nextPageToken'];
    $this->get('/v1/devices?pageSize=1&state=UP&pageToken=' . $token);
    expect($this->response()->getStatusCode())->toBe(400);
});

test('an account sees the devices the web shows it', function (): void {
    $this->addScopedAccount();

    expect($this->names('/v1/devices', userId: 2))->toBe(['devices/7'])
        ->and($this->get('/v1/devices/7', 2)['name'])->toBe('devices/7')
        ->and(array_column($this->get('/v1/sites', 2)['sites'], 'visibleDeviceCount', 'name'))->toBe(['sites/3' => 1, 'sites/4' => 0]);
});

test('a hidden, deleted or missing device is the same refusal', function (): void {
    $this->addScopedAccount();
    $this->device(11, 'gone', ['deleted' => 'on']);

    $this->get('/v1/devices/999', 2);
    $this->assertError(404, 'NOT_FOUND');
    $missing = (string) $this->response()->getContent();
    foreach ([8, 11] as $id) {
        $this->get('/v1/devices/' . $id, 2);
        expect((string) $this->response()->getContent())->toBe($missing)
            ->and($this->response()->getStatusCode())->toBe(404);
    }
});

test('a malformed device ID is not found', function (string $id): void {
    $this->get('/v1/devices/' . $id);

    $this->assertError(404, 'NOT_FOUND');
})->with(['0', '07', 'abc', '-1', '7.json', '99999999999', '9999999999', '7%0A']);

test('an account without device administration is refused', function (string $uri): void {
    $this->addUser(2, 'console only', [8]);
    $this->addUser(3, 'no console', [3]);

    $this->get($uri, 2);
    $this->assertError(403, 'PERMISSION_DENIED');
    $this->get($uri, 3);
    expect($this->response()->getStatusCode())->toBeIn([401, 403]);
    $this->get($uri, null);
    $this->assertError(401, 'UNAUTHENTICATED');
})->with(['/v1/devices', '/v1/devices/7', '/v1/sites']);

test('sites are listed by name', function (): void {
    expect($this->get('/v1/sites'))->toBe([
        'sites' => [
            ['name' => 'sites/3', 'displayName' => 'Oslo', 'city' => 'Oslo', 'region' => 'Viken', 'country' => 'Norway', 'visibleDeviceCount' => 1],
            ['name' => 'sites/4', 'displayName' => 'Turin', 'city' => 'Torino', 'region' => '', 'country' => 'Italy', 'visibleDeviceCount' => 1],
        ],
        'nextPageToken' => null,
    ])
        ->and((string) $this->response()->getContent())->not->toContain('secret')
        ->and($this->names('/v1/sites?query=italy', 'sites'))->toBe(['sites/4']);
});

test('text that is not UTF-8 does not fail the list', function (): void {
    $this->database->executeStatement('ALTER TABLE host MODIFY description VARBINARY(150) NOT NULL');
    $this->device(12, "a\xffb", ['hostname' => '192.0.2.12']);

    expect($this->get('/v1/devices/12')['displayName'])->toBe("a\u{FFFD}b")
        ->and($this->names('/v1/devices'))->toContain('devices/12');
});

test('only GET and JSON are served', function (): void {
    foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
        $this->get('/v1/devices', method: $method);
        $this->assertError(405, 'INVALID_ARGUMENT');
    }
    foreach (['application/ld+json', 'text/html', 'application/xml'] as $accept) {
        $this->get('/v1/devices', accept: $accept);
        $this->assertError(406, 'INVALID_ARGUMENT');
    }
    foreach (['*/*', 'application/*', 'text/html, */*;q=0.1'] as $accept) {
        $this->get('/v1/devices', accept: $accept);
        expect($this->response()->headers->get('Content-Type'))->toStartWith('application/json');
    }
});

test('every device state has its own name', function (): void {
    $this->device(10, 'returning', ['status' => 2]);
    $this->device(11, 'broken', ['status' => 4]);

    expect(array_column($this->get('/v1/devices')['devices'], 'state', 'displayName'))
        ->toBe(['broken' => 'ERROR', 'core' => 'UP', 'edge' => 'DOWN', 'returning' => 'RECOVERING', 'spare' => 'STATE_UNSPECIFIED'])
        ->and($this->names('/v1/devices?state=RECOVERING'))->toBe(['devices/10'])
        ->and($this->names('/v1/devices?state=ERROR'))->toBe(['devices/11']);
});
