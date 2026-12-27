<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Application\Command;

use Kadupul\IdentityAccess\Application\Port\ApiTokenStore;
use Kadupul\IdentityAccess\Application\Port\Clock;

final readonly class RevokeApiToken
{
    public function __construct(private ApiTokenStore $tokens, private Clock $clock) {}

    /** False when the account has no such token or it is already revoked. */
    public function __invoke(int $userId, int $tokenId): bool
    {
        return $this->tokens->revoke($userId, $tokenId, $this->clock->now()->getTimestamp());
    }
}
