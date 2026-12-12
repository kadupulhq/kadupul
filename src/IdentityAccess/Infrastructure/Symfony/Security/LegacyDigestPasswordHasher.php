<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Security;

use Symfony\Component\PasswordHasher\PasswordHasherInterface;

/**
 * Verifies the unsalted MD5 format that old installations may still store.
 *
 * Used only as a migrate_from hasher: a successful login rehashes to the
 * current format, and this class never produces a hash.
 */
final readonly class LegacyDigestPasswordHasher implements PasswordHasherInterface
{
    #[\Override]
    public function hash(#[\SensitiveParameter] string $plainPassword): string
    {
        throw new \LogicException('MD5 password hashes are never created.');
    }

    #[\Override]
    public function verify(string $hashedPassword, #[\SensitiveParameter] string $plainPassword): bool
    {
        return hash_equals(md5($plainPassword), $hashedPassword);
    }

    #[\Override]
    public function needsRehash(string $hashedPassword): bool
    {
        return true;
    }
}
