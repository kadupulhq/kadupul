<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Api;

/** One page of graphs. */
final readonly class GraphList
{
    /**
     * @param list<Graph> $graphs
     * @param ?string $nextPageToken null on the last page
     */
    public function __construct(public array $graphs, public ?string $nextPageToken) {}
}
