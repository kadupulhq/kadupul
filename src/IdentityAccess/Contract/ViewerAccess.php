<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Contract;

/**
 * The account a page that native auth.php opened to guests ($guest_account)
 * serves: an eligible signed-in account, or the configured guest account
 * whose session a native page already started. It never starts a guest
 * session; that remains native login handling. No realm is implied.
 */
interface ViewerAccess
{
    public function viewer(): ?Actor;

    /** Whether the actor is the configured guest account, so chrome built for signed-in accounts can leave it out. */
    public function isGuest(Actor $actor): bool;
}
