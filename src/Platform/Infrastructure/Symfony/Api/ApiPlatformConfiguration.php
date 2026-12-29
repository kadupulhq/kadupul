<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Symfony\Api;

use Symfony\Component\DependencyInjection\ContainerBuilder;

/** Keeps API Platform and the serializer it turns on to the resources under /v1. */
final class ApiPlatformConfiguration
{
    public static function register(ContainerBuilder $container): void
    {
        // Its own error resources would be public pages at /v1/errors/{status}.
        // ApiExceptionSubscriber renders every API error.
        $container->setParameter('api_platform.class_name_resources', array_values(array_filter(
            $container->getParameter('api_platform.class_name_resources'),
            static fn(mixed $class): bool => is_string($class) && str_starts_with($class, 'Kadupul\\'),
        )));

        // The serializer would answer errors on every other page in the format of the Accept header.
        $container->setAlias('error_renderer', 'error_renderer.default');
    }
}
