<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Application\Command;

use Kadupul\IdentityAccess\Application\Port\SecretCipher;
use Kadupul\IdentityAccess\Application\Port\TwoFactorCredentials;
use Kadupul\IdentityAccess\Application\Port\TwoFactorUnavailable;
use Kadupul\IdentityAccess\Domain\TwoFactor\OtpAuthUri;
use Kadupul\IdentityAccess\Domain\TwoFactor\Totp;

/**
 * Issue the key for an account that is not enrolled. A pending key is shown
 * again on reload, so a key already added to an application stays valid until
 * the account confirms it.
 */
final readonly class BeginSecondFactorEnrolment
{
    public const string ISSUER = 'Kadupul';

    public function __construct(
        private TwoFactorCredentials $credentials,
        private SecretCipher $cipher,
    ) {}

    /**
     * @throws TwoFactorUnavailable
     * @throws \LogicException when the account is already enrolled
     */
    public function __invoke(int $userId, string $username): EnrolmentChallenge
    {
        $record = $this->credentials->find($userId);
        if ($record !== null && $record->isEnrolled()) {
            throw new \LogicException('The account is already enrolled.');
        }
        if ($record !== null && $record->ciphertext !== null) {
            try {
                return new EnrolmentChallenge(new OtpAuthUri($this->cipher->decrypt($record->ciphertext, $userId), self::ISSUER, $username));
            } catch (TwoFactorUnavailable) {
                // A pending key under a lost key file is replaced below.
            }
        }

        $secret = random_bytes(Totp::SECRET_BYTES);
        if (!$this->credentials->savePendingSecret($userId, $this->cipher->encrypt($secret, $userId))) {
            throw new \LogicException('The account is already enrolled.');
        }

        return new EnrolmentChallenge(new OtpAuthUri($secret, self::ISSUER, $username));
    }
}
