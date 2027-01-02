<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Infrastructure\Symfony\Api;

/** A registered resource type. */
final readonly class GraphResourceTypeView
{
    /**
     * @param list<GraphPropertyTypeView> $properties
     * @param list<string> $aliasKinds
     */
    public function __construct(
        public string $type,
        public string $schemaVersion,
        public string $collection,
        public ?string $parentType,
        public array $properties,
        public array $aliasKinds,
        public string $description,
        public bool $deprecated,
    ) {}
}
