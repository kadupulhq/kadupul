<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Application\Command;

use Kadupul\IdentityAccess\Application\Port\TwoFactorCredentials;

/**
 * An administrator's reset: the secret and recovery codes are removed and
 * the account enrols again at its next sign-in, whatever the policy says.
 * Callers authorize the administrator first.
 */
final readonly class ResetSecondFactor
{
    public function __construct(private TwoFactorCredentials $credentials) {}

    public function __invoke(int $userId): void
    {
        $this->credentials->reset($userId);
    }
}
