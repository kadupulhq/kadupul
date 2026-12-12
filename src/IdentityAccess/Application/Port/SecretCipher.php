<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Application\Port;

/** Authenticated encryption of second-factor secrets, bound to their account. */
interface SecretCipher
{
    /** @throws TwoFactorUnavailable */
    public function encrypt(#[\SensitiveParameter] string $plaintext, int $userId): string;

    /** @throws TwoFactorUnavailable when no key opens it or it belongs to another account */
    public function decrypt(string $ciphertext, int $userId): string;

    /** Whether $ciphertext is under the key new secrets are encrypted with. */
    public function isCurrent(string $ciphertext): bool;
}
