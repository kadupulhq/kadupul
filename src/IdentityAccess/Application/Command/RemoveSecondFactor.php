<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Application\Command;

use Kadupul\IdentityAccess\Application\Port\TwoFactorCredentials;
use Kadupul\IdentityAccess\Application\Port\TwoFactorPolicies;

/** An account removes its own second factor, which only an account outside every policy may do. */
final readonly class RemoveSecondFactor
{
    public function __construct(
        private TwoFactorCredentials $credentials,
        private TwoFactorPolicies $policies,
    ) {}

    public function __invoke(int $userId): bool
    {
        $record = $this->credentials->find($userId);
        if ($record === null || $record->mustEnrol || !$this->policies->forUser($userId)->allowsRemoval()) {
            return false;
        }
        $this->credentials->remove($userId);

        return true;
    }
}
