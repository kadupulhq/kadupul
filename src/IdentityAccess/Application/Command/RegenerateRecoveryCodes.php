<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Application\Command;

use Kadupul\IdentityAccess\Application\Port\RecoveryCodeHasher;
use Kadupul\IdentityAccess\Application\Port\TwoFactorCredentials;
use Kadupul\IdentityAccess\Domain\TwoFactor\RecoveryCodes;

/** Replace all ten recovery codes; the earlier ones stop working. */
final readonly class RegenerateRecoveryCodes
{
    public function __construct(
        private TwoFactorCredentials $credentials,
        private RecoveryCodeHasher $hasher,
    ) {}

    /** @return list<string>|null the new codes, or null when the account is not enrolled */
    public function __invoke(int $userId): ?array
    {
        $codes = RecoveryCodes::generate();
        $hashes = array_map(fn(string $code): string => $this->hasher->hash((string) RecoveryCodes::normalize($code)), $codes);

        return $this->credentials->replaceRecoveryCodes($userId, $hashes) ? $codes : null;
    }
}
