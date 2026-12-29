<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Graphing\GraphApi;

use Kadupul\Tests\Graphing\GraphApiTestCase;

uses(GraphApiTestCase::class);

test('graphs are listed by title', function (): void {
    $body = $this->get('/v1/graphs?pageSize=2');

    expect($this->response()->getStatusCode())->toBe(200)
        ->and($body['graphs'])->toBe([
            ['name' => 'graphs/1', 'displayName' => 'Graph 1', 'device' => 'devices/1', 'graphTemplateDisplayName' => 'Traffic', 'width' => 700, 'height' => 200],
            ['name' => 'graphs/2', 'displayName' => 'Graph 2', 'device' => 'devices/2', 'graphTemplateDisplayName' => 'Load', 'width' => 700, 'height' => 200],
        ])
        ->and($body['nextPageToken'])->toBeString()
        ->and((string) $this->response()->getContent())->not->toContain('secret');

    $rest = $this->get('/v1/graphs?pageSize=100&pageToken=' . $body['nextPageToken']);
    expect(array_column($rest['graphs'], 'name'))->toBe(['graphs/4', 'graphs/5', 'graphs/6', 'graphs/7', 'graphs/8'])
        ->and($rest)->toHaveKey('nextPageToken', null);
});

test('one graph has the fields of the list', function (): void {
    $listed = array_column($this->get('/v1/graphs')['graphs'], null, 'name');

    foreach ([1, 5, 6] as $id) {
        expect($this->get('/v1/graphs/' . $id))->toBe($listed['graphs/' . $id]);
    }
    expect($listed['graphs/5'])->toMatchArray(['device' => null, 'graphTemplateDisplayName' => null])
        ->and($listed['graphs/6']['device'])->toBeNull();
});

test('graphs with one title keep one order', function (): void {
    $this->database->executeStatement("UPDATE graph_templates_graph SET title_cache = 'Same'");

    expect(array_column($this->get('/v1/graphs')['graphs'], 'name'))->toBe(['graphs/1', 'graphs/2', 'graphs/4', 'graphs/5', 'graphs/6', 'graphs/7', 'graphs/8']);
});

test('graphs are filtered', function (string $query, array $expected): void {
    expect(array_column($this->get('/v1/graphs?' . $query)['graphs'], 'name'))->toBe($expected);
})->with([
    'by text' => ['query=graph%207', ['graphs/7']],
    'by a wildcard, literally' => ['query=%25', []],
    'by another wildcard, literally' => ['query=Graph_1', []],
    'by a backslash, literally' => ['query=%5C', []],
    'by device' => ['device=devices/1', ['graphs/1', 'graphs/7']],
    'by a deleted device' => ['device=devices/3', []],
    'by both' => ['device=devices/2&query=8', ['graphs/8']],
]);

test('a list request that cannot be read names the field', function (string $query, string $field): void {
    $error = $this->get('/v1/graphs?' . $query)['error'];

    expect($error['code'])->toBe(400)
        ->and(array_column($error['details'][0]['fieldViolations'], 'field'))->toBe([$field]);
})->with([['device=1', 'device'], ['device=sites/1', 'device'], ['query[]=x', 'query'], ['title=x', 'title'], ['pageToken=x', 'pageToken']]);

test('the graph view realm is the one that counts', function (): void {
    $this->addUser(2, 'viewer', [7]);
    $this->addUser(3, 'console', [8, 3, 5]);

    $this->get('/v1/graphs', 2);
    expect($this->response()->getStatusCode())->toBe(200);
    $this->get('/v1/devices', 2);
    expect($this->response()->getStatusCode())->toBe(403);
    foreach (['/v1/graphs', '/v1/graphs/1'] as $uri) {
        $this->get($uri, 3);
        $this->assertError(403, 'PERMISSION_DENIED');
        $this->get($uri, null);
        $this->assertError(401, 'UNAUTHENTICATED');
    }
});

test('a hidden, deleted or missing graph is the same refusal', function (): void {
    $this->account(2, 'account', 2, 2, 2, [1 => 1]);
    expect($this->get('/v1/graphs/1', 2)['name'])->toBe('graphs/1');

    $this->get('/v1/graphs/999', 2);
    $this->assertError(404, 'NOT_FOUND');
    $missing = (string) $this->response()->getContent();
    foreach (['2', '3', '0', '01', 'x', '4294967296', '9999999999'] as $id) {
        $this->get('/v1/graphs/' . $id, 2);
        $this->assertError(404, 'NOT_FOUND');
        expect((string) $this->response()->getContent())->toBe($missing);
    }
});

test('an empty Accept header asks for nothing in particular', function (): void {
    $this->get('/v1/graphs', accept: '');

    expect($this->response()->getStatusCode())->toBe(200)
        ->and($this->response()->headers->get('Content-Type'))->toStartWith('application/json');
});
