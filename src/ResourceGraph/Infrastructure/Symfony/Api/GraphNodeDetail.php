<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Infrastructure\Symfony\Api;

use Kadupul\ResourceGraph\Domain\Lifecycle;

/** One graph resource. */
final readonly class GraphNodeDetail
{
    /**
     * @param string $name the resource name, such as graph/resources/kr_...
     * @param string $revision an unsigned decimal number
     * @param list<GraphPropertyView> $properties
     * @param ?list<GraphAliasView> $aliases only when includeAliases is true
     */
    public function __construct(
        public string $name,
        public string $id,
        public string $type,
        public string $schemaVersion,
        public string $scope,
        public ?string $parent,
        public string $displayName,
        public string $path,
        public Lifecycle $lifecycle,
        public string $revision,
        public array $properties,
        public ?array $aliases,
        public GraphReadMetadata $readMetadata,
    ) {}
}
