<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Application\Query;

use Kadupul\IdentityAccess\Application\Port\Clock;
use Kadupul\IdentityAccess\Application\Port\TwoFactorCredentials;
use Kadupul\IdentityAccess\Application\Port\TwoFactorPolicies;
use Kadupul\IdentityAccess\Domain\TwoFactor\TwoFactorPolicy;
use Kadupul\IdentityAccess\Domain\TwoFactor\TwoFactorRequirement;

/** What the second factor requires of an account now. */
final readonly class SecondFactorStatus
{
    public function __construct(
        private TwoFactorCredentials $credentials,
        private TwoFactorPolicies $policies,
        private Clock $clock,
    ) {}

    public function requirement(int $userId): TwoFactorRequirement
    {
        $record = $this->credentials->find($userId);

        return $this->policy($userId)->requirement(
            $record !== null && $record->isEnrolled(),
            $record !== null && $record->mustEnrol,
            $this->clock->now()->getTimestamp(),
        );
    }

    public function policy(int $userId): TwoFactorPolicy
    {
        return $this->policies->forUser($userId);
    }

    public function enrolled(int $userId): bool
    {
        return $this->credentials->find($userId)?->isEnrolled() ?? false;
    }
}
