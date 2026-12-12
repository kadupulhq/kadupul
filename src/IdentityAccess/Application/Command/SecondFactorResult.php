<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Application\Command;

final readonly class SecondFactorResult
{
    public function __construct(
        public SecondFactorOutcome $outcome,
        public int $retryAfterSeconds = 0,
    ) {}

    public function verified(): bool
    {
        return $this->outcome === SecondFactorOutcome::Verified || $this->outcome === SecondFactorOutcome::VerifiedWithRecoveryCode;
    }
}
