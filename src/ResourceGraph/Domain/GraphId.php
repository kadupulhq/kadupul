<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Domain;

use function preg_match;

/** The shapes of graph identifiers. They are opaque; only the daemon knows which exist. */
enum GraphId: string
{
    case Resource = 'kr';
    case Scope = 'ks';
    case Source = 'kc';

    public function matches(string $id): bool
    {
        return preg_match('/\A' . $this->value . '_[0-9a-hjkmnp-tv-z]{26}\z/D', $id) === 1;
    }
}
