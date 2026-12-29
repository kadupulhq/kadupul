<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Symfony\Api;

use ApiPlatform\Metadata\IriConverterInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\UrlGeneratorInterface;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;

/**
 * Gives no address to an object without a route of its own. API Platform asks
 * for one for each object it writes, although JSON does not show it, and would
 * make a random one under a route that ApiResourceRoutes removes. The API
 * names its resources itself, such as devices/7.
 */
#[AsDecorator('api_platform.symfony.iri_converter.skolem')]
final class ApiResourceNames implements IriConverterInterface
{
    /** @param array<string, mixed> $context */
    #[\Override]
    public function getResourceFromIri(string $iri, array $context = [], ?Operation $operation = null): object
    {
        throw new \LogicException('The API names its resources itself.');
    }

    /** @param array<string, mixed> $context */
    #[\Override]
    public function getIriFromResource(object|string $resource, int $referenceType = UrlGeneratorInterface::ABS_PATH, ?Operation $operation = null, array $context = []): string
    {
        return '';
    }
}
