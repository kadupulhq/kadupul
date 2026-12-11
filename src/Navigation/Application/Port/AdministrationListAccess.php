<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

namespace Kadupul\Navigation\Application\Port;

use Kadupul\Navigation\Contract\Administration\ListScreen;

/** Decides whether the signed-in user may view an administration list. */
interface AdministrationListAccess
{
    /**
     * Checks the console and screen permissions for the current user.
     *
     * @throws \Kadupul\Navigation\Application\Query\AdministrationListDenied when there is no user or the user lacks access
     */
    public function authorize(ListScreen $screen): void;

    /**
     * Rechecks the account and both realms with shared locks inside the caller's transaction, so a revocation waits for the write.
     *
     * @throws \Kadupul\Navigation\Application\Query\AdministrationListDenied when the signed-in user is not this actor or lacks a grant
     * @throws \LogicException when no transaction is active
     */
    public function assertCurrent(ListScreen $screen, int $actorId): void;
}
