<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Application\Command;

use Kadupul\IdentityAccess\Application\Port\Clock;
use Kadupul\IdentityAccess\Application\Port\RecoveryCodeHasher;
use Kadupul\IdentityAccess\Application\Port\SecondFactorAttemptLimiter;
use Kadupul\IdentityAccess\Application\Port\SecretCipher;
use Kadupul\IdentityAccess\Application\Port\TwoFactorCredentials;
use Kadupul\IdentityAccess\Application\Port\TwoFactorUnavailable;
use Kadupul\IdentityAccess\Application\Query\IsAccountLocked;
use Kadupul\IdentityAccess\Domain\TwoFactor\RecoveryCodes;
use Kadupul\IdentityAccess\Domain\TwoFactor\Totp;

/**
 * Check a code or a recovery code for an account whose password was verified.
 *
 * The attempt limit is taken first and a refusal counts nothing else, like a
 * throttled login. A wrong code counts toward secpass_lockfailed exactly as a
 * wrong password does, so the account lockout bounds guessing across windows.
 * A code's time step can be used once; a recovery code is spent by a
 * conditional update, so two requests cannot both use it.
 */
final readonly class VerifySecondFactor
{
    public function __construct(
        private TwoFactorCredentials $credentials,
        private SecretCipher $cipher,
        private RecoveryCodeHasher $hasher,
        private SecondFactorAttemptLimiter $limiter,
        private RecordLocalLoginFailure $recordFailure,
        private Clock $clock,
        private IsAccountLocked $locked,
    ) {}

    public function __invoke(SecondFactorAccount $account, #[\SensitiveParameter] string $code): SecondFactorResult
    {
        $record = $this->credentials->find($account->userId);
        if ($record === null || !$record->isEnrolled()) {
            return new SecondFactorResult(SecondFactorOutcome::NotEnrolled);
        }
        // A lock since the password step refuses before a code or recovery code is spent.
        if (($this->locked)($account->username, $account->realm)) {
            return new SecondFactorResult(SecondFactorOutcome::Locked);
        }
        $retryAfter = $this->limiter->consume($account->userId);
        if ($retryAfter !== null) {
            return new SecondFactorResult(SecondFactorOutcome::RateLimited, $retryAfter);
        }

        $now = $this->clock->now()->getTimestamp();
        $recovery = RecoveryCodes::normalize($code);
        if ($recovery !== null) {
            foreach ($this->credentials->unusedRecoveryCodes($account->userId) as $id => $hash) {
                if ($this->hasher->verify($recovery, $hash)) {
                    if ($this->credentials->useRecoveryCode($account->userId, $id, $now)) {
                        $this->limiter->reset($account->userId);

                        return new SecondFactorResult(SecondFactorOutcome::VerifiedWithRecoveryCode);
                    }
                    break;
                }
            }

            return $this->wrong($account, $now);
        }

        try {
            $secret = $this->cipher->decrypt((string) $record->ciphertext, $account->userId);
        } catch (TwoFactorUnavailable) {
            return new SecondFactorResult(SecondFactorOutcome::Unavailable);
        }
        $step = Totp::verify($secret, $code, $now, $record->lastStep);
        if ($step !== null && $this->credentials->advanceStep($account->userId, $step)) {
            $this->limiter->reset($account->userId);

            return new SecondFactorResult(SecondFactorOutcome::Verified);
        }

        return $this->wrong($account, $now);
    }

    private function wrong(SecondFactorAccount $account, int $now): SecondFactorResult
    {
        $failure = ($this->recordFailure)($account->username, $account->realm, $now, $account->address);

        return new SecondFactorResult($failure !== null && $failure->locked ? SecondFactorOutcome::Locked : SecondFactorOutcome::Wrong);
    }
}
