<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Symfony\Mcp;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/** Settings of the MCP server that the bundle's configuration cannot express. */
final class McpConfiguration
{
    public static function register(ContainerBuilder $container): void
    {
        // A kernel may be started without the bundle, as the upgrade's cache refresh is in its test.
        $bundles = $container->getParameter('kernel.bundles');
        if (!is_array($bundles) || !isset($bundles['McpBundle'])) {
            return;
        }

        // Both lookups fail the build when a new version of the bundle renames the service.
        $container->getDefinition('mcp.server.kadupul.session.store');
        $container->setAlias('mcp.server.kadupul.session.store', AccountSessionStore::class);

        // The bundle takes only hosts that are known when the container is compiled.
        $container->getDefinition('mcp.server.kadupul.middleware_factory')
            ->setFactory([new Reference(McpSwitch::class), 'middleware'])
            ->setArguments([]);
    }
}
