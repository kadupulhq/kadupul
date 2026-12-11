<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Legacy;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

/** Created by the physical page after its native guest or authenticated bootstrap. */
#[Exclude]
final readonly class GraphViewRequest
{
    /** @param array<int, int|string> $itemRows Available page sizes from the active installation. */
    public function __construct(public string $action, public int $actorId, public array $itemRows) {}
}
