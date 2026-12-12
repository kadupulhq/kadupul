<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Domain\TwoFactor;

/**
 * One-time recovery codes: ten per account, 80 random bits each, shown once
 * as four groups of four base32 characters and stored only as hashes.
 */
final class RecoveryCodes
{
    public const int COUNT = 10;
    private const int LENGTH = 16;

    private function __construct() {}

    /** @return list<string> */
    public static function generate(): array
    {
        $codes = [];
        while (count($codes) < self::COUNT) {
            $code = implode('-', str_split(substr(BaseThirtyTwo::encode(random_bytes(10)), 0, self::LENGTH), 4));
            $codes[$code] = $code;
        }

        return array_values($codes);
    }

    /**
     * The canonical form that is hashed: upper case without separators.
     * Null when the input cannot be a recovery code.
     */
    public static function normalize(#[\SensitiveParameter] string $code): ?string
    {
        $code = strtoupper(str_replace(['-', ' ', "\t"], '', $code));

        return strlen($code) === self::LENGTH && strspn($code, BaseThirtyTwo::ALPHABET) === self::LENGTH ? $code : null;
    }
}
