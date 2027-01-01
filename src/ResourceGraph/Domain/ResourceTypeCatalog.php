<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Domain;

/** The registered types, with the position and time the daemon answered at. */
final readonly class ResourceTypeCatalog
{
    /** @param list<ResourceType> $types */
    public function __construct(public array $types, public ReadMetadata $metadata) {}
}
