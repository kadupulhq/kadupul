<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Infrastructure\Symfony\Api;

/** Every registered resource type. */
final readonly class GraphResourceTypeList
{
    /** @param list<GraphResourceTypeView> $resourceTypes */
    public function __construct(
        public array $resourceTypes,
        public GraphReadMetadata $readMetadata,
    ) {}
}
