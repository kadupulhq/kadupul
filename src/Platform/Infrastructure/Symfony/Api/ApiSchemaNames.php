<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Symfony\Api;

use ApiPlatform\JsonSchema\DefinitionNameFactoryInterface;
use ApiPlatform\Metadata\Operation;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Contracts\Service\ResetInterface;

/** Names each schema after its class, so that a new resource cannot rename the schemas of another. */
#[AsDecorator('api_platform.json_schema.definition_name_factory')]
final class ApiSchemaNames implements DefinitionNameFactoryInterface, ResetInterface
{
    /** @var array<string, string> class by name */
    private array $classes = [];

    #[\Override]
    public function reset(): void
    {
        $this->classes = [];
    }

    /** @param array<string, mixed> $serializerContext */
    #[\Override]
    public function create(string $className, string $format = 'json', ?string $inputOrOutputClass = null, ?Operation $operation = null, array $serializerContext = []): string
    {
        $class = $inputOrOutputClass ?? $className;
        $name = substr((string) strrchr('\\' . $class, '\\'), 1);
        if (($this->classes[$name] ??= $class) !== $class) {
            throw new \LogicException(sprintf('The API types %s and %s need different names.', $this->classes[$name], $class));
        }

        return $name;
    }
}
