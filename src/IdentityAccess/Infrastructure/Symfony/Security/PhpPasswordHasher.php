<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Security;

use Symfony\Component\PasswordHasher\PasswordHasherInterface;

/**
 * The current account hasher: PHP's password_hash() with PASSWORD_DEFAULT on
 * the raw password bytes, as every legacy caller hashes.
 *
 * Symfony's "auto" hasher is not used because it prehashes long or
 * NUL-containing bcrypt input, which older releases could not verify after a
 * rollback (ADR 0015, decision 5). Unsalted MD5 is verified by
 * LegacyDigestPasswordHasher through migrate_from.
 */
final class PhpPasswordHasher implements PasswordHasherInterface
{
    private const string PADDING_PASSWORD = 'kadupul-login-timing-padding';

    private static ?string $paddingHash = null;

    #[\Override]
    public function hash(#[\SensitiveParameter] string $plainPassword): string
    {
        return password_hash($plainPassword, PASSWORD_DEFAULT);
    }

    #[\Override]
    public function verify(string $hashedPassword, #[\SensitiveParameter] string $plainPassword): bool
    {
        $padded = true;
        if (password_get_info($hashedPassword)['algo'] === null) {
            // An MD5, crypt(), empty or invalid hash costs at least as much as
            // a current one, so the response time does not reveal the stored
            // format. Client input may contain NUL, so the padding verifies
            // fixed safe bytes against a hash made at the current default cost.
            // It always succeeds; if it ever did not, verification fails closed.
            self::$paddingHash ??= password_hash(self::PADDING_PASSWORD, PASSWORD_DEFAULT);
            $padded = password_verify(self::PADDING_PASSWORD, self::$paddingHash);
        }

        // password_verify() also accepts crypt() formats such as $1$ and $6$,
        // which password_get_info() does not name, exactly as legacy did.
        return password_verify($plainPassword, $hashedPassword) && $padded;
    }

    #[\Override]
    public function needsRehash(string $hashedPassword): bool
    {
        return password_needs_rehash($hashedPassword, PASSWORD_DEFAULT);
    }
}
