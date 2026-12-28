<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Application\Port;

use Kadupul\IdentityAccess\Application\Command\ApiTokenRefusal;
use Kadupul\IdentityAccess\Domain\ApiToken\ApiToken;
use Kadupul\IdentityAccess\Domain\CredentialGeneration;

/** The stored API tokens. Only hashes of token values cross this port. */
interface ApiTokenStore
{
    /**
     * The new token's id, or why there is none: the account is gone
     * or may no longer sign in, or at $now
     * it has a usable token of this name or $limit usable tokens. Tokens of
     * another generation are not usable.
     */
    public function add(int $userId, string $name, string $hash, CredentialGeneration $generation, int $now, int $expires, int $limit): int|ApiTokenRefusal;

    public function findByHash(string $hash): ?ApiToken;

    /** @return list<ApiToken> the account's tokens of this generation that are not revoked, newest first */
    public function forUser(int $userId, CredentialGeneration $generation): array;

    /** False when the account has no such token or it is already revoked. */
    public function revoke(int $userId, int $tokenId, int $now): bool;

    /** Records a use, at most once a minute for each token. */
    public function touch(int $tokenId, int $now): void;
}
