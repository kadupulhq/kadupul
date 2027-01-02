<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Domain;

use function max;
use function substr;

/**
 * The version the daemon binds page tokens to. It is a fingerprint of what the
 * account is granted now, not a counter, so no writer of group membership or
 * account state can forget to advance it. The account's permission generation
 * is included, so a grant removed and added again still moves it.
 */
final class GraphPolicyVersion
{
    /**
     * @param list<array{scope: string, deny: bool, inherit: bool}> $grants in a stable order
     * @return int<1, max>
     */
    public static function of(int $userId, string $generation, array $grants): int
    {
        $hash = hash('sha256', json_encode([$userId, $generation, $grants], JSON_THROW_ON_ERROR));

        // 60 bits stay a positive PHP integer, and zero is what the daemon reads as unset.
        return max(1, (int) hexdec(substr($hash, 0, 15)));
    }
}
