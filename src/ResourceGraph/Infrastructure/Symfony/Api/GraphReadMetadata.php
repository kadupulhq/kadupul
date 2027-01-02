<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Infrastructure\Symfony\Api;

/** The change position and time selection an answer reflects. */
final readonly class GraphReadMetadata
{
    /**
     * @param string $position an unsigned decimal number
     * @param list<string> $warnings warning codes, such as TRUNCATED
     */
    public function __construct(
        public string $position,
        public ?string $effectiveTime,
        public ?string $knownAt,
        public array $warnings,
    ) {}
}
