<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Domain\ApiToken;

use Kadupul\IdentityAccess\Domain\CredentialGeneration;

/**
 * One stored API token, without its value. The credential generation is the
 * account's when the token was issued: a password change or Logout Everywhere
 * replaces the account's generation and so ends the token.
 */
final readonly class ApiToken
{
    public function __construct(
        public int $id,
        public int $userId,
        public string $name,
        public CredentialGeneration $generation,
        public int $created,
        public int $expires,
        public ?int $lastUsed,
        public ?int $revoked,
    ) {}

    public function isUsableAt(int $now): bool
    {
        return $this->revoked === null && $now < $this->expires;
    }
}
