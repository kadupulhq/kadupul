<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Infrastructure\Symfony\Api;

/** A property a resource type has. */
final readonly class GraphPropertyTypeView
{
    /**
     * @param list<string> $facets
     * @param list<string> $enumValues
     */
    public function __construct(
        public string $name,
        public string $valueType,
        public array $facets,
        public string $unit,
        public array $enumValues,
        public string $schemaPath,
        public string $binding,
        public string $description,
    ) {}
}
