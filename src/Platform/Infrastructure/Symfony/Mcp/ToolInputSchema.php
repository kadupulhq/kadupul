<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Symfony\Mcp;

use ApiPlatform\JsonSchema\Schema;
use ApiPlatform\JsonSchema\SchemaFactoryInterface;
use ApiPlatform\Metadata\McpTool;
use ApiPlatform\Metadata\Operation;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\ContainerInterface;

/** Refuses arguments a tool does not have, so a misspelt filter is an error and not a longer list. */
#[AsDecorator('api_platform.mcp.json_schema.schema_factory', onInvalid: ContainerInterface::IGNORE_ON_INVALID_REFERENCE)]
final readonly class ToolInputSchema implements SchemaFactoryInterface
{
    public function __construct(private SchemaFactoryInterface $inner) {}

    /** @param array<string, mixed>|null $serializerContext */
    #[\Override]
    public function buildSchema(string $className, string $format = 'json', string $type = Schema::TYPE_OUTPUT, ?Operation $operation = null, ?Schema $schema = null, ?array $serializerContext = null, bool $forceCollection = false): Schema
    {
        $built = $this->inner->buildSchema($className, $format, $type, $operation, $schema, $serializerContext, $forceCollection);
        if ($type === Schema::TYPE_INPUT && $operation instanceof McpTool) {
            // API Platform drops the operation's allow_extra_attributes for a class that is not a resource.
            $built['additionalProperties'] = false;
        }

        return $built;
    }
}
