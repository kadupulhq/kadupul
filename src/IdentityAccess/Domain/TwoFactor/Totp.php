<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Domain\TwoFactor;

/**
 * Time-based one-time passwords (RFC 6238, HOTP of RFC 4226 over 30-second
 * steps). Accounts use SHA-1, six digits and 30 seconds, the parameters every
 * authenticator application supports; the other algorithms and lengths exist
 * for the RFC test vectors.
 */
final class Totp
{
    public const int PERIOD = 30;
    public const int DIGITS = 6;
    public const int SECRET_BYTES = 20;
    /** Steps accepted either side of the current one, for clock drift. */
    public const int ALLOWED_SKEW = 1;

    private function __construct() {}

    public static function step(int $unixTime): int
    {
        return intdiv($unixTime, self::PERIOD);
    }

    /** @param 'sha1'|'sha256'|'sha512' $algorithm */
    public static function code(#[\SensitiveParameter] string $secret, int $step, int $digits = self::DIGITS, string $algorithm = 'sha1'): string
    {
        if ($step < 0 || $digits < 6 || $digits > 9) {
            throw new \InvalidArgumentException('A step must not be negative and a code has 6 to 9 digits.');
        }
        $hash = hash_hmac($algorithm, pack('J', $step), $secret, true);
        $offset = ord($hash[strlen($hash) - 1]) & 0x0f;
        $binary = ((ord($hash[$offset]) & 0x7f) << 24)
            | (ord($hash[$offset + 1]) << 16)
            | (ord($hash[$offset + 2]) << 8)
            | ord($hash[$offset + 3]);

        return str_pad((string) ($binary % (10 ** $digits)), $digits, '0', STR_PAD_LEFT);
    }

    /**
     * The step a submitted code matches within the allowed skew, or null.
     *
     * A step at or before $lastUsedStep is refused, so a code cannot be
     * replayed and a code for an earlier step cannot follow a later one. Every
     * candidate step is compared, so the time taken does not show which matched.
     */
    public static function verify(#[\SensitiveParameter] string $secret, #[\SensitiveParameter] string $code, int $unixTime, ?int $lastUsedStep): ?int
    {
        $code = self::normalize($code);
        if ($code === null || strlen($secret) < 16) {
            return null;
        }

        $current = self::step($unixTime);
        $matched = null;
        for ($step = $current - self::ALLOWED_SKEW; $step <= $current + self::ALLOWED_SKEW; $step++) {
            if ($step >= 0 && hash_equals(self::code($secret, $step), $code) && ($lastUsedStep === null || $step > $lastUsedStep)) {
                $matched ??= $step;
            }
        }

        return $matched;
    }

    /** Six digits, ignoring the spaces some applications display. */
    private static function normalize(string $code): ?string
    {
        $code = str_replace([' ', "\t"], '', $code);

        return preg_match('/\A[0-9]{' . self::DIGITS . '}\z/D', $code) === 1 ? $code : null;
    }
}
