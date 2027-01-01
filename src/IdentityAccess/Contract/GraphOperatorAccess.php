<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Contract;

/**
 * The command-line side of graph access: who may administer scopes and
 * sources. Command-line use only, as ConsoleOperator is.
 */
interface GraphOperatorAccess
{
    /**
     * The named account, or the admin_user setting when null, if it may
     * administer the installation. Null otherwise.
     */
    public function administrator(?string $username): ?Actor;

    /**
     * The read authority of an administrator: the whole scope tree below the
     * installation root, which the daemon names. Only an account returned by
     * administrator() may be passed.
     */
    public function grantsFor(Actor $administrator, string $rootScopeId): GraphAccessGrants;
}
