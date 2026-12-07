<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Crypto;

use Kadupul\IdentityAccess\Application\Port\RecoveryCodeHasher;

/** Recovery codes are hashed like passwords, with PHP's default algorithm. */
final readonly class PasswordRecoveryCodeHasher implements RecoveryCodeHasher
{
    #[\Override]
    public function hash(#[\SensitiveParameter] string $normalizedCode): string
    {
        return password_hash($normalizedCode, PASSWORD_DEFAULT);
    }

    #[\Override]
    public function verify(#[\SensitiveParameter] string $normalizedCode, string $hash): bool
    {
        return password_verify($normalizedCode, $hash);
    }
}
