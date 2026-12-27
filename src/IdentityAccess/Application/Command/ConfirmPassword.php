<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Application\Command;

use Kadupul\IdentityAccess\Application\Port\Clock;
use Kadupul\IdentityAccess\Application\Port\LocalPasswordAccount;
use Kadupul\IdentityAccess\Application\Port\PasswordCredentialStore;
use Kadupul\IdentityAccess\Application\Port\PasswordVerifier;

/**
 * Asks a signed-in account for its password before a sensitive change. A wrong
 * password counts toward the lockout, as it does in ChangePassword. Only local
 * accounts with a stored password can answer.
 */
final readonly class ConfirmPassword
{
    public function __construct(
        private PasswordCredentialStore $accounts,
        private PasswordVerifier $verifier,
        private RecordLocalLoginFailure $recordFailure,
        private Clock $clock,
    ) {}

    public function available(int $userId): bool
    {
        return $this->account($userId) !== null;
    }

    public function __invoke(int $userId, #[\SensitiveParameter] string $password, string $address): bool
    {
        $account = $this->account($userId);
        if ($account === null) {
            return false;
        }
        if ($this->verifier->verify($account->storedPasswordHash(), $password)) {
            return true;
        }
        // An unfilled field is not a guess.
        if ($password !== '') {
            ($this->recordFailure)($account->user->username, 0, $this->clock->now()->getTimestamp(), $address);
        }

        return false;
    }

    private function account(int $userId): ?LocalPasswordAccount
    {
        $account = $this->accounts->findAccountById($userId);

        return $account !== null && $account->user->isEligibleForLogin($account->isGuestAccount)
            && $account->user->accountRealm === 0 && $account->storedPasswordHash() !== '' ? $account : null;
    }
}
