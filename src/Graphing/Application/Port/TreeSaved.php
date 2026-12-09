<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Application\Port;

/** A committed tree save, and whether its branches must be sorted again because the sorting type changed. */
final readonly class TreeSaved
{
    public function __construct(public int $id, public bool $resort) {}
}
