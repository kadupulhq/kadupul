<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Application\Port;

/**
 * Five wrong codes per account in fifteen minutes (ADR 0015, decision 8).
 * Every attempt takes one; a verified code returns the account's allowance.
 */
interface SecondFactorAttemptLimiter
{
    /** @return int|null seconds to wait when the attempt is refused, or null when it may proceed */
    public function consume(int $userId): ?int;

    public function reset(int $userId): void;
}
