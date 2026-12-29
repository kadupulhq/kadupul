<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Application\ReadModel;

final readonly class GraphPage
{
    /** @param list<GraphSummary> $graphs */
    public function __construct(public array $graphs, public bool $hasNext) {}
}
