<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Contract;

/** What the account of the current request may read in Kadupul Graph. */
interface GraphAccess
{
    /**
     * Null when no account is established or it may not read graph resources
     * at all. An account that may, but has no grant, gets an empty list.
     */
    public function forCurrentCaller(): ?GraphAccessGrants;
}
