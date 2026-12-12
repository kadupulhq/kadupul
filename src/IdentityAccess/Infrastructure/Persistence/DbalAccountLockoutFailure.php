<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Kadupul\IdentityAccess\Application\Port\AccountLockoutFailure;
use Kadupul\Platform\Contract\OperatorLog;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Counts a failed login against user_auth as NativeAccountLockoutFailure does,
 * for callers that run inside the kernel without the legacy bootstrap.
 */
final readonly class DbalAccountLockoutFailure implements AccountLockoutFailure
{
    public function __construct(
        #[Autowire(service: 'doctrine.dbal.main_connection')]
        private Connection $database,
        private OperatorLog $log,
    ) {}

    /** @return array{id: int|string, enabled: string, locked: string}|null */
    #[\Override]
    public function find(string $username, int|string $realm): ?array
    {
        $row = $this->database->fetchAssociative(
            'SELECT id, enabled, `locked` FROM user_auth WHERE username = ? AND realm = ?',
            [$username, $realm],
        );
        if ($row === false || !is_scalar($row['id'] ?? null) || !is_scalar($row['enabled'] ?? null) || !is_scalar($row['locked'] ?? null)) {
            return null;
        }

        return ['id' => is_int($row['id']) ? $row['id'] : (string) $row['id'], 'enabled' => (string) $row['enabled'], 'locked' => (string) $row['locked']];
    }

    #[\Override]
    public function increment(string $username, int|string $realm, int $timestamp): void
    {
        $this->database->executeStatement(
            'UPDATE user_auth SET lastfail = ?, failed_attempts = failed_attempts + 1 WHERE username = ? AND realm = ?',
            [$timestamp, $username, $realm],
        );
    }

    #[\Override]
    public function failedAttempts(string $username, int|string $realm): mixed
    {
        return $this->database->fetchOne(
            "SELECT failed_attempts FROM user_auth WHERE username = ? AND realm = ? AND enabled = 'on'",
            [$username, $realm],
        );
    }

    #[\Override]
    public function recordProgress(string $username, mixed $failedAttempts, int $limit): void
    {
        $progress = is_scalar($failedAttempts) ? (string) $failedAttempts : '';
        $this->log->record('AUTH', "LOGIN FAILED: User '$username' failed authentication, incrementing lockout ($progress of $limit)");
    }

    #[\Override]
    public function lock(string $username, int|string $realm): void
    {
        $this->database->executeStatement(
            "UPDATE user_auth SET `locked` = 'on' WHERE username = ? AND realm = ? AND enabled = 'on'",
            [$username, $realm],
        );
    }

    #[\Override]
    public function recordAudit(string $username, int|string $userId, string $address): void
    {
        $this->database->executeStatement(
            'INSERT IGNORE INTO user_log (username, user_id, result, ip, time) VALUES (?, ?, 0, ?, NOW())',
            [$username, $userId, $address],
        );
    }
}
