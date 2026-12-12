<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Application\Command;

use Kadupul\IdentityAccess\Application\Port\SecretCipher;
use Kadupul\IdentityAccess\Application\Port\TwoFactorCredentials;
use Kadupul\IdentityAccess\Application\Port\TwoFactorKeyRing;

/**
 * Re-encrypt every second-factor secret under a new key (ADR 0015, decision 8).
 *
 * The next key is added beside the current one and both decrypt. Each secret
 * is replaced on its own, only if it is unchanged, so an interrupted run
 * leaves every secret readable and a rerun continues with the ones still
 * under the old key. The old key is dropped only after a full pass finds
 * none left.
 */
final readonly class RotateSecondFactorKey
{
    private const int BATCH = 200;

    public function __construct(
        private TwoFactorKeyRing $keys,
        private TwoFactorCredentials $credentials,
        private SecretCipher $cipher,
    ) {}

    /**
     * @param int|null $limit stop after this many re-encryptions without completing (an interruption, for tests)
     * @return array{reencrypted: int, completed: bool}
     */
    public function __invoke(?int $limit = null): array
    {
        $this->keys->prepareRotation();
        $done = 0;
        $after = 0;
        do {
            $batch = $this->credentials->secretsAfter($after, self::BATCH);
            foreach ($batch as ['userId' => $userId, 'ciphertext' => $ciphertext]) {
                $after = $userId;
                if ($this->cipher->isCurrent($ciphertext)) {
                    continue;
                }
                if ($limit !== null && $done >= $limit) {
                    return ['reencrypted' => $done, 'completed' => false];
                }
                $plaintext = $this->cipher->decrypt($ciphertext, $userId);
                if ($this->credentials->replaceCiphertext($userId, $ciphertext, $this->cipher->encrypt($plaintext, $userId))) {
                    $done++;
                }
            }
        } while ($batch !== []);

        // A secret written or changed during the pass is checked again before the old key goes.
        foreach ($this->stale() as $userId) {
            throw new \RuntimeException(sprintf('The secret of account %d is still under the old key; run the rotation again.', $userId));
        }
        $this->keys->completeRotation();

        return ['reencrypted' => $done, 'completed' => true];
    }

    /** @return iterable<int> */
    private function stale(): iterable
    {
        $after = 0;
        do {
            $batch = $this->credentials->secretsAfter($after, self::BATCH);
            foreach ($batch as ['userId' => $userId, 'ciphertext' => $ciphertext]) {
                $after = $userId;
                if (!$this->cipher->isCurrent($ciphertext)) {
                    yield $userId;
                }
            }
        } while ($batch !== []);
    }
}
