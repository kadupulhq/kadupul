<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Application\Command;

use Kadupul\IdentityAccess\Application\Port\ApiTokenStore;
use Kadupul\IdentityAccess\Application\Port\Clock;
use Kadupul\IdentityAccess\Application\Port\LoginActivity;
use Kadupul\IdentityAccess\Application\Port\PasswordCredentialStore;
use Kadupul\IdentityAccess\Domain\ApiToken\ApiToken;
use Kadupul\IdentityAccess\Domain\ApiToken\ApiTokenSecret;
use Kadupul\IdentityAccess\Domain\AuthMethod;

/**
 * Finds the token a request presents and records the use (ADR 0016,
 * decision 2). A token works only while its account could sign in, and only
 * under the credential generation it was issued for.
 */
final readonly class AuthenticateApiToken
{
    public function __construct(
        private ApiTokenStore $tokens,
        private PasswordCredentialStore $accounts,
        private LoginActivity $signIn,
        private Clock $clock,
    ) {}

    /** Null for every token that does not work; callers must not say why. */
    public function __invoke(ApiTokenSecret $secret): ?ApiToken
    {
        $now = $this->clock->now()->getTimestamp();
        $token = $this->tokens->findByHash($secret->hash());
        if ($token === null || !$token->isUsableAt($now) || AuthMethod::tryFrom($this->signIn->authMethod()) === null) {
            return null;
        }
        $account = $this->accounts->findAccountById($token->userId);
        if ($account === null
            || !$account->user->isEligibleForLogin($account->isGuestAccount)
            || $account->user->mustChangePassword
            || !$account->generation->matches($token->generation)) {
            return null;
        }
        $this->tokens->touch($token->id, $now);

        return $token;
    }
}
