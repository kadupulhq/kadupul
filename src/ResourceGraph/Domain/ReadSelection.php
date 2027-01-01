<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Domain;

/** The two-dimensional time selection of one read; zero means now, or everything recorded. */
final readonly class ReadSelection
{
    public function __construct(public int $effectiveTimeNs = 0, public int $knownAtNs = 0, public bool $includeAliases = false) {}
}
