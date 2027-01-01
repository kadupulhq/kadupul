<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Domain;

final readonly class Source
{
    /** @param string $revision an unsigned decimal string */
    public function __construct(public string $id, public SourceDefinition $definition, public string $revision) {}
}
