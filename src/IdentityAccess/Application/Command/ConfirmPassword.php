<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Application\Command;

use Kadupul\IdentityAccess\Application\Port\Clock;
use Kadupul\IdentityAccess\Application\Port\LocalPasswordAccount;
use Kadupul\IdentityAccess\Application\Port\PasswordConfirmationLimiter;
use Kadupul\IdentityAccess\Application\Port\PasswordCredentialStore;
use Kadupul\IdentityAccess\Application\Port\PasswordVerifier;
use Kadupul\IdentityAccess\Domain\CredentialGeneration;

/**
 * Asks a signed-in account for its password before a sensitive change. A wrong
 * password counts toward the lockout, as it does in ChangePassword, and attempts
 * are limited when the lockout is turned off. Only local accounts with a stored
 * password can answer.
 */
final readonly class ConfirmPassword
{
    public function __construct(
        private PasswordCredentialStore $accounts,
        private PasswordVerifier $verifier,
        private RecordLocalLoginFailure $recordFailure,
        private Clock $clock,
        private PasswordConfirmationLimiter $limiter,
    ) {}

    public function available(int $userId): bool
    {
        return $this->account($userId) !== null;
    }

    /**
     * The credential generation the password belongs to, or null when it is
     * wrong. A change that needs the password must hold only for that generation.
     *
     * @throws PasswordConfirmationLimited
     */
    public function __invoke(int $userId, #[\SensitiveParameter] string $password, string $address): ?CredentialGeneration
    {
        $account = $this->account($userId);
        // An unfilled field is not a guess.
        if ($account === null || $password === '') {
            return null;
        }
        // Counted before the password is checked, so concurrent guesses cannot pass together.
        $wait = $this->limiter->consume($userId);
        if ($wait !== null) {
            throw new PasswordConfirmationLimited($wait);
        }
        if ($this->verifier->verify($account->storedPasswordHash(), $password)) {
            $this->limiter->reset($userId);

            // The hash is read before the generation. Only an unchanged hash
            // shows that no password change came between the two.
            return $this->account($userId)?->storedPasswordHash() === $account->storedPasswordHash() ? $account->generation : null;
        }
        ($this->recordFailure)($account->user->username, 0, $this->clock->now()->getTimestamp(), $address);

        return null;
    }

    private function account(int $userId): ?LocalPasswordAccount
    {
        $account = $this->accounts->findAccountById($userId);

        return $account !== null && $account->user->isEligibleForLogin($account->isGuestAccount)
            && $account->user->accountRealm === 0 && $account->storedPasswordHash() !== '' ? $account : null;
    }
}
