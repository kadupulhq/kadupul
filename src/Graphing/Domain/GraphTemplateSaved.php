<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Domain;

/** The confirmed outcome of saving a graph template. */
final readonly class GraphTemplateSaved
{
    /** @param int $graphs the graphs of the template that the save was pushed out to; 0 when no graph uses it */
    public function __construct(public int $id, public int $graphs) {}
}
