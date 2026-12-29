<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Symfony\Api;

use Kadupul\Platform\Infrastructure\Symfony\Controller\ApiResourceController;
use Symfony\Component\Config\Loader\Loader;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\Routing\RouteCollection;

/** The routes of the resource operations, without the documentation and error pages API Platform always adds. */
#[AsDecorator('api_platform.route_loader')]
final class ApiResourceRoutes extends Loader
{
    public function __construct(private readonly LoaderInterface $inner)
    {
        parent::__construct();
    }

    #[\Override]
    public function load(mixed $resource, ?string $type = null): RouteCollection
    {
        $routes = $this->inner->load($resource, $type);
        if (!$routes instanceof RouteCollection) {
            throw new \LogicException('API Platform loaded no route collection.');
        }
        foreach ($routes->all() as $name => $route) {
            if ($route->getDefault('_controller') !== ApiResourceController::class) {
                $routes->remove($name);
            }
        }

        return $routes;
    }

    #[\Override]
    public function supports(mixed $resource, ?string $type = null): bool
    {
        return $this->inner->supports($resource, $type);
    }
}
