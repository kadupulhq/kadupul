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
use Kadupul\IdentityAccess\Domain\TwoFactor\RecoveryCodes;
use Kadupul\IdentityAccess\Domain\TwoFactor\Totp;

/**
 * Confirm a pending key with a code from the application. On success the
 * account is enrolled and receives its ten recovery codes, shown only now.
 * A wrong code takes from the attempt limit but not from the account
 * lockout: until the key is confirmed it protects nothing.
 */
final readonly class ConfirmSecondFactorEnrolment
{
    public function __construct(
        private TwoFactorCredentials $credentials,
        private SecretCipher $cipher,
        private RecoveryCodeHasher $hasher,
        private SecondFactorAttemptLimiter $limiter,
        private Clock $clock,
    ) {}

    /** @return list<string>|SecondFactorResult the recovery codes, or why confirmation failed */
    public function __invoke(int $userId, #[\SensitiveParameter] string $code): array|SecondFactorResult
    {
        $record = $this->credentials->find($userId);
        if ($record === null || $record->ciphertext === null || $record->confirmed) {
            return new SecondFactorResult(SecondFactorOutcome::NotEnrolled);
        }
        $retryAfter = $this->limiter->consume($userId);
        if ($retryAfter !== null) {
            return new SecondFactorResult(SecondFactorOutcome::RateLimited, $retryAfter);
        }
        try {
            $secret = $this->cipher->decrypt($record->ciphertext, $userId);
        } catch (TwoFactorUnavailable) {
            return new SecondFactorResult(SecondFactorOutcome::Unavailable);
        }
        $step = Totp::verify($secret, $code, $this->clock->now()->getTimestamp(), null);
        if ($step === null) {
            return new SecondFactorResult(SecondFactorOutcome::Wrong);
        }

        $codes = RecoveryCodes::generate();
        $hashes = array_map(fn(string $code): string => $this->hasher->hash((string) RecoveryCodes::normalize($code)), $codes);
        if (!$this->credentials->confirm($userId, $record->ciphertext, $step, $hashes)) {
            return new SecondFactorResult(SecondFactorOutcome::NotEnrolled);
        }
        $this->limiter->reset($userId);

        return $codes;
    }
}
