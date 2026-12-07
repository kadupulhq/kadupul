<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Application\Command;

use Kadupul\IdentityAccess\Application\Port\Clock;
use Kadupul\IdentityAccess\Application\Port\LoginActivity;
use Kadupul\IdentityAccess\Application\Port\PasswordCredentialStore;
use Kadupul\IdentityAccess\Application\Port\PasswordVerifier;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Domain\AuthenticationLogResult;
use Kadupul\IdentityAccess\Domain\CredentialGeneration;
use Kadupul\IdentityAccess\Domain\Event\CredentialsRevoked;
use Kadupul\IdentityAccess\Domain\PasswordComplexity;

/**
 * The local password change of auth_changepassword.php, in its order: the
 * current password first (a miss counts toward the lockout, since every
 * later check also tests a guess against the stored hash), then complexity,
 * history, confirmation and reuse. A change rotates the credential
 * generation, which ends every other session and remembered login.
 */
final readonly class ChangePassword
{
    public function __construct(
        private PasswordCredentialStore $store,
        private PasswordVerifier $verifier,
        private PasswordComplexity $complexity,
        private AuditTrail $audit,
        private Clock $clock,
        private RecordLocalLoginFailure $recordFailure,
        private LoginActivity $activity,
    ) {}

    public function __invoke(
        int $userId,
        #[\SensitiveParameter]
        string $currentPassword,
        #[\SensitiveParameter]
        string $newPassword,
        #[\SensitiveParameter]
        string $confirmPassword,
        string $address,
    ): PasswordChangeResult {
        $account = $this->store->findAccountById($userId);
        if ($account === null || !$account->user->isEligibleForLogin($account->isGuestAccount)) {
            return PasswordChangeResult::accountIneligible();
        }
        if ($account->user->accountRealm !== 0 || !$account->user->passwordChangeAllowed) {
            return PasswordChangeResult::notAllowed();
        }

        $storedHash = $account->storedPasswordHash();
        // An account without a stored password and an empty answer skip the check, as legacy did.
        if (($storedHash !== '' || $currentPassword !== '') && !$this->verifier->verify($storedHash, $currentPassword)) {
            $failure = ($this->recordFailure)($account->user->username, 0, $this->clock->now()->getTimestamp(), $address);

            return $failure !== null && $failure->locked
                ? PasswordChangeResult::accountLocked()
                : PasswordChangeResult::currentPasswordInvalid();
        }

        if ($newPassword === '') {
            return PasswordChangeResult::complexityViolation(['min_length']);
        }
        $violations = $this->store->complexityPolicy()->violations($newPassword, $this->complexity);
        if ($violations !== []) {
            return PasswordChangeResult::complexityViolation($violations);
        }

        $depth = $this->store->passwordHistoryDepth();
        if ($depth > 0 && $this->inHistory($userId, $storedHash, $newPassword, $depth)) {
            return PasswordChangeResult::passwordInHistory();
        }
        if (!hash_equals($newPassword, $confirmPassword)) {
            return PasswordChangeResult::confirmationMismatch();
        }
        if ($this->verifier->verify($storedHash, $newPassword)) {
            return PasswordChangeResult::passwordReused();
        }

        $newHash = $this->verifier->hash($newPassword);
        $nextGeneration = CredentialGeneration::generate();
        while ($account->generation->matches($nextGeneration)) {
            $nextGeneration = CredentialGeneration::generate();
        }

        $changed = $this->store->changePasswordAndRotateGeneration(
            $userId,
            $storedHash,
            $newHash,
            $nextGeneration,
            $depth,
            $this->store->expiresPasswords(),
        );
        $now = $this->clock->now();
        $this->audit->record(new AuditEvent(
            bin2hex(random_bytes(16)),
            $userId,
            'authentication.change_password',
            'account',
            (string) $userId,
            AuditEvent::ALLOWED,
            $changed ? AuditEvent::SUCCEEDED : AuditEvent::FAILED,
            $now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s\\Z'),
        ));

        if (!$changed) {
            return PasswordChangeResult::conflict();
        }
        // auth_changepassword.php wrote this row without the account id.
        $this->activity->recordAttempt($account->user->username, 0, AuthenticationLogResult::PasswordChange, $address);

        return PasswordChangeResult::changed(
            $nextGeneration,
            new CredentialsRevoked($userId, $nextGeneration, 'password_changed', $now),
        );
    }

    /** secpass_check_history(): the current password and the last $depth earlier ones. */
    private function inHistory(int $userId, string $storedHash, #[\SensitiveParameter] string $password, int $depth): bool
    {
        if ($this->verifier->verify($storedHash, $password)) {
            return true;
        }
        foreach (array_slice($this->store->passwordHistory($userId), -$depth) as $hash) {
            if ($hash !== '' && $this->verifier->verify($hash, $password)) {
                return true;
            }
        }

        return false;
    }
}
