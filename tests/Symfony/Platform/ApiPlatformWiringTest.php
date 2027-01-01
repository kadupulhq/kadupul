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
use Symfony\Component\Routing\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

uses(ApiTestCase::class);

test('API Platform serves no page of its own', function (string $path): void {
    $this->get($path);

    $this->assertError(404, 'NOT_FOUND');
})->with([
    '/v1', '/v1/', '/v1/index', '/v1/docs', '/v1/docs.json', '/v1/docs.jsonld', '/v1/docs.html', '/v1/docs.jsonopenapi',
    '/v1/contexts/Entrypoint', '/v1/errors/404', '/v1/validation_errors/1', '/v1/.well-known/genid/1', '/v1/unknown',
]);

test('every API route names the sign-in it needs', function (): void {
    $routes = array_filter($this->container->get('router')->getRouteCollection()->all(), static fn(Route $route): bool => str_starts_with($route->getPath(), '/v1'));

    expect($routes)->toHaveCount(14);
    foreach ($routes as $name => $route) {
        $granted = (new \ReflectionClass($route->getDefault('_controller')))->getAttributes(IsGranted::class);
        expect($granted)->toHaveCount(1, $name)->and($granted[0]->getArguments())->toBe(['IS_AUTHENTICATED_FULLY']);
    }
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

test('a failed query is a 503 for each database library', function (\Throwable $error): void {
    $this->get('/v1/graphs', controller: static fn(): never => throw $error);

    $this->assertError(503, 'UNAVAILABLE');
    expect((string) $this->response()->getContent())->not->toContain('secret_table');
})->with([
    'PDO' => [new \PDOException('no secret_table')],
    'DBAL' => [new \Doctrine\DBAL\Exception\InvalidArgumentException('no secret_table')],
]);
