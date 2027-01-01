<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Infrastructure\Symfony\Api;

/** One page of scopes. */
final readonly class GraphScopeList
{
    /**
     * @param list<GraphScopeView> $scopes
     * @param ?string $nextPageToken null on the last page
     */
    public function __construct(
        public array $scopes,
        public ?string $nextPageToken,
        public GraphReadMetadata $readMetadata,
    ) {}
}
