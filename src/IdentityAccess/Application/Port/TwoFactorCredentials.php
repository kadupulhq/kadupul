<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Application\Port;

/**
 * Second-factor secrets and recovery codes. Every write that a concurrent
 * request could race is conditional and reports whether it applied.
 */
interface TwoFactorCredentials
{
    public function find(int $userId): ?TwoFactorRecord;

    /** Store an unconfirmed secret; false when the account is already enrolled. */
    public function savePendingSecret(int $userId, string $ciphertext): bool;

    /**
     * Confirm the pending secret that is still $ciphertext, record $step as
     * used, clear an administrator's reset and replace the recovery codes, all
     * in one transaction. False when the pending secret changed or was confirmed.
     *
     * @param list<string> $recoveryHashes
     */
    public function confirm(int $userId, string $ciphertext, int $step, array $recoveryHashes): bool;

    /** Record a used step; false unless it is later than the stored one. */
    public function advanceStep(int $userId, int $step): bool;

    /** @return array<int, string> recovery code id => hash, unused codes only */
    public function unusedRecoveryCodes(int $userId): array;

    /** Mark a recovery code used; false when it was already used. */
    public function useRecoveryCode(int $userId, int $codeId, int $now): bool;

    /**
     * Replace every recovery code of an enrolled account.
     *
     * @param list<string> $hashes
     */
    public function replaceRecoveryCodes(int $userId, array $hashes): bool;

    /** Remove the secret and recovery codes and require enrolment at the next sign-in. */
    public function reset(int $userId): void;

    /** Remove the secret, recovery codes and any reset marker. */
    public function remove(int $userId): void;

    /**
     * Stored secrets in user order, for re-encryption.
     *
     * @return list<array{userId: int, ciphertext: string}>
     */
    public function secretsAfter(int $afterUserId, int $limit): array;

    /** Swap a ciphertext only if it is still $old. */
    public function replaceCiphertext(int $userId, string $old, string $new): bool;
}
