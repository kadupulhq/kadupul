<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Application\Query;

use Kadupul\IdentityAccess\Application\Port\ApiTokenStore;
use Kadupul\IdentityAccess\Application\Port\PasswordCredentialStore;
use Kadupul\IdentityAccess\Domain\ApiToken\ApiToken;

final readonly class ListApiTokens
{
    public function __construct(private ApiTokenStore $tokens, private PasswordCredentialStore $accounts) {}

    /** @return list<ApiToken> without revoked tokens and those a password change or Logout Everywhere ended */
    public function __invoke(int $userId): array
    {
        $account = $this->accounts->findAccountById($userId);

        return $account === null ? [] : $this->tokens->forUser($userId, $account->generation);
    }
}
