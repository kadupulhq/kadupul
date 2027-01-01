<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Domain;

/** One page of a list. The token is the daemon's own and is passed through unread. */
final readonly class PageCursor
{
    public function __construct(public int $size, public string $token = '') {}
}
