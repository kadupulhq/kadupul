<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Contract;

/** One allow or deny on one Kadupul Graph scope. */
final readonly class GraphScopeGrant
{
    /**
     * @param string $scopeId an opaque "ks_" identifier
     * @param bool $inherit whether the decision also covers descendant scopes
     */
    public function __construct(public string $scopeId, public bool $deny, public bool $inherit) {}
}
