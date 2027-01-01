<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Domain;

final readonly class Resource
{
    /**
     * @param string $parentId empty for a top-level resource
     * @param string $revision an unsigned decimal string
     * @param list<Property> $properties
     * @param list<Alias> $aliases
     */
    public function __construct(
        public string $id,
        public string $type,
        public string $schemaVersion,
        public string $scopeId,
        public string $parentId,
        public string $name,
        public string $path,
        public Lifecycle $lifecycle,
        public string $revision,
        public array $properties,
        public array $aliases,
    ) {}
}
