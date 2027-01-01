<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Domain;

/** Empty strings leave a filter out. */
final readonly class ResourceFilter
{
    public function __construct(
        public string $type = '',
        public string $scopeId = '',
        public bool $includeDescendantScopes = false,
        public string $parentId = '',
    ) {}
}
