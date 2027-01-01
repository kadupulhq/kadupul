<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Infrastructure\Symfony\Api;

/** One page of graph resources. */
final readonly class GraphNodeList
{
    /**
     * @param list<GraphNode> $resources
     * @param ?string $nextPageToken null on the last page
     */
    public function __construct(
        public array $resources,
        public ?string $nextPageToken,
        public GraphReadMetadata $readMetadata,
    ) {}
}
