<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Platform\McpConfiguration;

use Kadupul\Platform\Infrastructure\Symfony\Mcp\AccountSessionStore;
use Kadupul\Platform\Infrastructure\Symfony\Mcp\McpConfiguration;
use Symfony\AI\McpBundle\McpBundle;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException;

const STORE = 'mcp.server.kadupul.session.store';
const MIDDLEWARE = 'mcp.server.kadupul.middleware_factory';

function container(string ...$services): ContainerBuilder
{
    $container = new ContainerBuilder();
    $extension = (new McpBundle())->getContainerExtension();
    \assert($extension !== null);
    $container->registerExtension($extension);
    foreach ($services as $service) {
        $container->register($service, \stdClass::class);
    }

    return $container;
}

test('a kernel without the bundle is left alone', function (): void {
    $container = new ContainerBuilder();
    McpConfiguration::register($container);

    expect($container->hasAlias(STORE))->toBeFalse();
});

test('the bundle gets the host list and the session store of Kadupul', function (): void {
    $container = container(STORE, MIDDLEWARE);
    McpConfiguration::register($container);

    expect((string) $container->getAlias(STORE))->toBe(AccountSessionStore::class)
        ->and($container->getDefinition(MIDDLEWARE)->getFactory()[1])->toBe('middleware');
});

// Skipping either would leave the bundle's own hosts or shared sessions in place.
test('a bundle that renamed a service stops the build', function (string $kept, string $renamed): void {
    expect(static fn() => McpConfiguration::register(container($kept)))
        ->toThrow(ServiceNotFoundException::class, $renamed);
})->with([
    'the session store' => [MIDDLEWARE, STORE],
    'the host check' => [STORE, MIDDLEWARE],
]);
