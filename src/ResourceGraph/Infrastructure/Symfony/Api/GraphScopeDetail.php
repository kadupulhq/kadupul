<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Infrastructure\Symfony\Api;

/** One scope. */
final readonly class GraphScopeDetail
{
    public function __construct(
        public string $name,
        public string $id,
        public ?string $parent,
        public string $displayName,
        public string $kind,
        public string $path,
        public string $revision,
        public GraphReadMetadata $readMetadata,
    ) {}
}
