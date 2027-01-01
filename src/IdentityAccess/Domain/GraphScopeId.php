<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Domain;

/** The shape of a Kadupul Graph scope identifier. The daemon decides whether one exists. */
final class GraphScopeId
{
    public static function isValid(string $id): bool
    {
        return preg_match('/\Aks_[0-9a-hjkmnp-tv-z]{26}\z/D', $id) === 1;
    }

    private function __construct() {}
}
