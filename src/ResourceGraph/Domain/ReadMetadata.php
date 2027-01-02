<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Domain;

final readonly class ReadMetadata
{
    /**
     * @param string $position an unsigned decimal string
     * @param list<Warning> $warnings
     */
    public function __construct(public string $position, public ?string $effectiveTime, public ?string $knownAt, public array $warnings) {}
}
