<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Kadupul\IdentityAccess\Application\Port\AccountLockoutRecovery;
use Kadupul\IdentityAccess\Application\Port\AccountLockoutStatus;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The lockout state on user_auth, read and recovered as the native adapters
 * do, for callers that run inside the kernel without the legacy bootstrap.
 *
 * secpass_lockfailed and secpass_unlocktime stay the authoritative lock: the
 * Symfony login rate limiter is additive and never writes these columns.
 */
final readonly class DbalAccountLockout implements AccountLockoutStatus, AccountLockoutRecovery
{
    public function __construct(
        #[Autowire(service: 'doctrine.dbal.main_connection')]
        private Connection $database,
    ) {}

    #[\Override]
    public function failureLimit(): int
    {
        $limit = $this->setting('secpass_lockfailed');

        // read_config_option() compares the stored string with > 0 and the
        // native adapter truncates a fractional value; keep both.
        return is_numeric($limit) && $limit > 0 ? (int) $limit : 0;
    }

    #[\Override]
    public function hasLockedEnabledAccount(string $username, int|string $realm): bool
    {
        return $this->database->fetchOne(
            "SELECT id FROM user_auth WHERE username = ? AND realm = ? AND `locked` = 'on' AND enabled = 'on'",
            [$username, $realm],
        ) !== false;
    }

    /** @return array{lastfail: int, failed_attempts: int}|null */
    #[\Override]
    public function find(string $username, int|string $realm): ?array
    {
        $row = $this->database->fetchAssociative(
            'SELECT id, enabled, `locked`, lastfail, failed_attempts FROM user_auth WHERE username = ? AND realm = ?',
            [$username, $realm],
        );
        if ($row === false || ($row['enabled'] ?? '') !== 'on') {
            return null;
        }
        if (!is_numeric($row['lastfail'] ?? null) || !is_numeric($row['failed_attempts'] ?? null)) {
            throw new \RuntimeException('Account lockout state is invalid.');
        }

        return ['lastfail' => (int) $row['lastfail'], 'failed_attempts' => (int) $row['failed_attempts']];
    }

    #[\Override]
    public function unlockMinutes(): int
    {
        $minutes = $this->setting('secpass_unlocktime');

        // An unset option reads as the settings default (60 minutes); an
        // explicit non-numeric value is zero, which means manual unlock only.
        return $minutes === null ? 60 : (is_numeric($minutes) ? (int) $minutes : 0);
    }

    #[\Override]
    public function recordCheck(string $username, int $elapsed, int $window): void
    {
        // The native adapter logs this at debug verbosity only.
    }

    #[\Override]
    public function clear(string $username, int|string $realm, int $lastFailure, int $failures): void
    {
        // Compare in the mutation itself, so a failure recorded after find()
        // survives recovery, including another failure in the same second.
        $this->database->executeStatement(
            "UPDATE user_auth
                SET lastfail = 0, failed_attempts = 0, `locked` = ''
                WHERE username = ?
                AND realm = ?
                AND enabled = 'on'
                AND lastfail = ?
                AND failed_attempts = ?",
            [$username, $realm, $lastFailure, $failures],
        );
    }

    private function setting(string $name): ?string
    {
        $value = $this->database->fetchOne('SELECT value FROM settings WHERE name = ?', [$name]);

        return is_string($value) ? $value : null;
    }
}
