<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Application\Port;

/** The stored second factor of one account. */
final readonly class TwoFactorRecord
{
    public function __construct(
        public int $userId,
        /** The encrypted TOTP secret; null when only re-enrolment is pending. */
        public ?string $ciphertext,
        public bool $confirmed,
        /** An administrator reset the factor: enrol again at the next sign-in. */
        public bool $mustEnrol,
        public ?int $lastStep,
    ) {}

    public function isEnrolled(): bool
    {
        return $this->confirmed && $this->ciphertext !== null;
    }
}
