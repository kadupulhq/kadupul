<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Platform\ApiPlatformAdapters;

use ApiPlatform\OpenApi\Factory\OpenApiFactoryInterface;
use ApiPlatform\OpenApi\Model\Info;
use ApiPlatform\OpenApi\Model\Operation;
use ApiPlatform\OpenApi\Model\PathItem;
use ApiPlatform\OpenApi\Model\Paths;
use ApiPlatform\OpenApi\OpenApi;
use Kadupul\Platform\Infrastructure\Symfony\Api\ApiResourceNames;
use Kadupul\Platform\Infrastructure\Symfony\Api\ApiResourceRoutes;
use Kadupul\Platform\Infrastructure\Symfony\Api\ApiSchemaNames;
use Kadupul\Platform\Infrastructure\Symfony\Api\KadupulOpenApi;
use Symfony\Component\Config\Loader\LoaderInterface;

test('an object has no address and none can be read back', function (): void {
    $names = new ApiResourceNames();

    expect($names->getIriFromResource(new \stdClass()))->toBe('')
        ->and(fn() => $names->getResourceFromIri('/v1/devices/7'))->toThrow(\LogicException::class, 'The API names its resources itself.');
});

test('two types with one name are refused until the names are reset', function (): void {
    $names = new ApiSchemaNames();

    expect($names->create('App\\One\\Device'))->toBe('Device')
        ->and($names->create('App\\One\\Device'))->toBe('Device')
        ->and(fn() => $names->create('App\\Two\\Device'))->toThrow(\LogicException::class, 'App\\One\\Device and App\\Two\\Device need different names');
    $names->reset();
    expect($names->create('App\\Two\\Device'))->toBe('Device');
});

test('routes that cannot be read stop the start', function (): void {
    $loader = $this->createStub(LoaderInterface::class);
    $loader->method('load')->willReturn(null);

    expect(fn() => (new ApiResourceRoutes($loader))->load('.', 'api_platform'))->toThrow(\LogicException::class, 'API Platform loaded no route collection.');
});

test('an operation without a response body is refused', function (): void {
    $paths = new Paths();
    $paths->addPath('/v1/things', new PathItem(get: new Operation('listThings', responses: [])));
    $inner = $this->createStub(OpenApiFactoryInterface::class);
    $inner->method('__invoke')->willReturn(new OpenApi(new Info('API', '1'), [], $paths));

    expect(fn() => (new KadupulOpenApi($inner))())->toThrow(\LogicException::class, 'The operation at /v1/things has no response body.');
});
