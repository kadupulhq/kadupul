<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Application\Port;

/** Limits password confirmations for each account. The account lockout may be turned off. */
interface PasswordConfirmationLimiter
{
    /** Counts one attempt. Null when it may go ahead, otherwise the seconds to wait. */
    public function consume(int $userId): ?int;

    public function reset(int $userId): void;
}
