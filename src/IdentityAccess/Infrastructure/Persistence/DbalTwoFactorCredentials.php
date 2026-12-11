<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Kadupul\IdentityAccess\Application\Port\TwoFactorCredentials;
use Kadupul\IdentityAccess\Application\Port\TwoFactorRecord;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** user_auth_two_factor and user_auth_two_factor_recovery on the main database. */
final readonly class DbalTwoFactorCredentials implements TwoFactorCredentials
{
    public function __construct(
        #[Autowire(service: 'doctrine.dbal.main_connection')]
        private Connection $database,
    ) {}

    #[\Override]
    public function find(int $userId): ?TwoFactorRecord
    {
        $row = $this->database->fetchAssociative(
            'SELECT secret, confirmed, must_enrol, last_step FROM user_auth_two_factor WHERE user_id = ?',
            [$userId],
        );
        if ($row === false) {
            return null;
        }

        return new TwoFactorRecord(
            $userId,
            is_string($row['secret']) ? $row['secret'] : null,
            self::integer($row['confirmed']) === 1,
            self::integer($row['must_enrol']) === 1,
            $row['last_step'] === null ? null : self::integer($row['last_step']),
        );
    }

    #[\Override]
    public function savePendingSecret(int $userId, string $ciphertext): bool
    {
        // The upsert leaves a confirmed secret alone; must_enrol is kept.
        $this->database->executeStatement(
            'INSERT INTO user_auth_two_factor (user_id, secret, confirmed, must_enrol, last_step, updated)
             VALUES (?, ?, 0, 0, NULL, UNIX_TIMESTAMP())
             ON DUPLICATE KEY UPDATE
                secret = IF(confirmed = 1, secret, VALUES(secret)),
                last_step = IF(confirmed = 1, last_step, NULL),
                updated = IF(confirmed = 1, updated, VALUES(updated))',
            [$userId, $ciphertext],
            [ParameterType::INTEGER, ParameterType::BINARY],
        );

        return self::integer($this->database->fetchOne(
            'SELECT COUNT(*) FROM user_auth_two_factor WHERE user_id = ? AND confirmed = 0 AND secret = ?',
            [$userId, $ciphertext],
            [ParameterType::INTEGER, ParameterType::BINARY],
        )) === 1;
    }

    #[\Override]
    public function confirm(int $userId, string $ciphertext, int $step, array $recoveryHashes): bool
    {
        return $this->database->transactional(function (Connection $database) use ($userId, $ciphertext, $step, $recoveryHashes): bool {
            $updated = $database->executeStatement(
                'UPDATE user_auth_two_factor SET confirmed = 1, must_enrol = 0, last_step = ?, updated = UNIX_TIMESTAMP()
                 WHERE user_id = ? AND confirmed = 0 AND secret = ?',
                [$step, $userId, $ciphertext],
                [ParameterType::INTEGER, ParameterType::INTEGER, ParameterType::BINARY],
            );
            if ($updated !== 1) {
                return false;
            }
            $this->writeRecoveryCodes($database, $userId, $recoveryHashes);

            return true;
        });
    }

    #[\Override]
    public function advanceStep(int $userId, int $step): bool
    {
        return $this->database->executeStatement(
            'UPDATE user_auth_two_factor SET last_step = ?, updated = UNIX_TIMESTAMP()
             WHERE user_id = ? AND confirmed = 1 AND (last_step IS NULL OR last_step < ?)',
            [$step, $userId, $step],
        ) === 1;
    }

    #[\Override]
    public function unusedRecoveryCodes(int $userId): array
    {
        $codes = [];
        foreach ($this->database->fetchAllAssociative(
            'SELECT id, code_hash FROM user_auth_two_factor_recovery WHERE user_id = ? AND used IS NULL ORDER BY id',
            [$userId],
        ) as $row) {
            $codes[self::integer($row['id'])] = self::text($row['code_hash']);
        }

        return $codes;
    }

    #[\Override]
    public function useRecoveryCode(int $userId, int $codeId, int $now): bool
    {
        return $this->database->executeStatement(
            'UPDATE user_auth_two_factor_recovery SET used = ? WHERE id = ? AND user_id = ? AND used IS NULL',
            [$now, $codeId, $userId],
        ) === 1;
    }

    #[\Override]
    public function replaceRecoveryCodes(int $userId, array $hashes): bool
    {
        return $this->database->transactional(function (Connection $database) use ($userId, $hashes): bool {
            // Lock the enrolment row so a concurrent reset or removal is ordered with this write.
            $confirmed = $database->fetchOne('SELECT confirmed FROM user_auth_two_factor WHERE user_id = ? FOR UPDATE', [$userId]);
            if (self::integer($confirmed) !== 1) {
                return false;
            }
            $this->writeRecoveryCodes($database, $userId, $hashes);

            return true;
        });
    }

    #[\Override]
    public function reset(int $userId): void
    {
        $this->database->transactional(function (Connection $database) use ($userId): void {
            $database->executeStatement(
                'INSERT INTO user_auth_two_factor (user_id, secret, confirmed, must_enrol, last_step, updated)
                 VALUES (?, NULL, 0, 1, NULL, UNIX_TIMESTAMP())
                 ON DUPLICATE KEY UPDATE secret = NULL, confirmed = 0, must_enrol = 1, last_step = NULL, updated = VALUES(updated)',
                [$userId],
            );
            $database->executeStatement('DELETE FROM user_auth_two_factor_recovery WHERE user_id = ?', [$userId]);
        });
    }

    #[\Override]
    public function remove(int $userId): void
    {
        $this->database->transactional(function (Connection $database) use ($userId): void {
            $database->executeStatement('DELETE FROM user_auth_two_factor WHERE user_id = ?', [$userId]);
            $database->executeStatement('DELETE FROM user_auth_two_factor_recovery WHERE user_id = ?', [$userId]);
        });
    }

    #[\Override]
    public function secretsAfter(int $afterUserId, int $limit): array
    {
        $rows = $this->database->fetchAllAssociative(
            'SELECT user_id, secret FROM user_auth_two_factor WHERE user_id > ? AND secret IS NOT NULL ORDER BY user_id LIMIT ?',
            [$afterUserId, max(1, $limit)],
            [ParameterType::INTEGER, ParameterType::INTEGER],
        );

        return array_map(static fn(array $row): array => ['userId' => self::integer($row['user_id']), 'ciphertext' => self::text($row['secret'])], $rows);
    }

    #[\Override]
    public function replaceCiphertext(int $userId, string $old, string $new): bool
    {
        return $this->database->executeStatement(
            'UPDATE user_auth_two_factor SET secret = ? WHERE user_id = ? AND secret = ?',
            [$new, $userId, $old],
            [ParameterType::BINARY, ParameterType::INTEGER, ParameterType::BINARY],
        ) === 1;
    }

    /** @param list<string> $hashes */
    private function writeRecoveryCodes(Connection $database, int $userId, array $hashes): void
    {
        $database->executeStatement('DELETE FROM user_auth_two_factor_recovery WHERE user_id = ?', [$userId]);
        foreach ($hashes as $hash) {
            $database->insert('user_auth_two_factor_recovery', ['user_id' => $userId, 'code_hash' => $hash]);
        }
    }

    private static function integer(mixed $value): int
    {
        return is_int($value) || is_string($value) && preg_match('/\A-?[0-9]+\z/D', $value) === 1 ? (int) $value : -1;
    }

    private static function text(mixed $value): string
    {
        if (!is_string($value)) {
            throw new \UnexpectedValueException('A second-factor column held an unexpected value.');
        }

        return $value;
    }
}
