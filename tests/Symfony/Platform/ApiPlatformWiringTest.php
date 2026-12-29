<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Platform\ApiPlatformWiring;

use Kadupul\Platform\Contract\Api\InvalidPageRequest;
use Kadupul\Tests\IdentityAccess\ApiTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

uses(ApiTestCase::class);

test('API Platform serves no page of its own', function (string $path): void {
    $this->get($path);

    $this->assertError(404, 'NOT_FOUND');
})->with([
    '/v1', '/v1/', '/v1/index', '/v1/docs', '/v1/docs.json', '/v1/docs.jsonld', '/v1/docs.html', '/v1/docs.jsonopenapi',
    '/v1/contexts/Entrypoint', '/v1/errors/404', '/v1/validation_errors/1', '/v1/.well-known/genid/1', '/v1/unknown',
]);

test('those paths still need a token', function (): void {
    $this->get('/v1/docs', userId: null);

    $this->assertError(401, 'UNAUTHENTICATED');
});

test('an invalid list request names the field', function (): void {
    $this->get('/v1/probe', controller: static fn(): Response => throw new InvalidPageRequest('pageSize', 'pageSize is wrong.'));

    $this->assertError(400, 'INVALID_ARGUMENT', ['pageSize' => 'pageSize is wrong.']);
});

test('an error page outside the API does not change', function (string $accept): void {
    $response = $this->kernel->handle(Request::create('http://localhost/no-such-page', server: ['HTTP_ACCEPT' => $accept]));

    expect($response->getStatusCode())->toBe(404)
        ->and($response->headers->get('Content-Type'))->toStartWith('text/html')
        ->and((string) $response->getContent())->toContain('<html');
})->with(['text/html', 'application/json', 'application/ld+json', '*/*']);
