<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Infrastructure\Symfony\Api;

/** Where a property came from. */
final readonly class GraphProvenanceView
{
    public function __construct(
        public ?string $source,
        public ?string $observation,
        public ?string $schemaPath,
        public ?string $sourceTime,
    ) {}
}
