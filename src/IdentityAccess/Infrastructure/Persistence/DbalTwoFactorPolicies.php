<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Kadupul\IdentityAccess\Application\Port\TwoFactorPolicies;
use Kadupul\IdentityAccess\Domain\TwoFactor\TwoFactorPolicy;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The site setting two_factor_enrol_by (a Unix deadline; absent when off) and
 * user_auth_two_factor_policy, one deadline per group. A group's policy
 * applies to its members whether or not the group is enabled.
 */
final readonly class DbalTwoFactorPolicies implements TwoFactorPolicies
{
    public const string SITE_SETTING = 'two_factor_enrol_by';

    public function __construct(
        #[Autowire(service: 'doctrine.dbal.main_connection')]
        private Connection $database,
    ) {}

    #[\Override]
    public function forUser(int $userId): TwoFactorPolicy
    {
        $groups = $this->database->fetchFirstColumn(
            'SELECT p.enrol_by FROM user_auth_two_factor_policy AS p
             INNER JOIN user_auth_group_members AS m ON m.group_id = p.group_id
             WHERE m.user_id = ?',
            [$userId],
        );

        $deadlines = [];
        foreach ($groups as $deadline) {
            if (is_int($deadline) || is_string($deadline) && ctype_digit($deadline)) {
                $deadlines[] = (int) $deadline;
            }
        }

        return new TwoFactorPolicy($this->siteDeadline(), $deadlines);
    }

    #[\Override]
    public function siteDeadline(): ?int
    {
        $value = $this->database->fetchOne('SELECT value FROM settings WHERE name = ?', [self::SITE_SETTING]);

        return is_string($value) && preg_match('/\A[1-9][0-9]{0,10}\z/D', $value) === 1 ? (int) $value : null;
    }

    #[\Override]
    public function setSiteDeadline(?int $deadline): void
    {
        if ($deadline === null) {
            $this->database->executeStatement('DELETE FROM settings WHERE name = ?', [self::SITE_SETTING]);

            return;
        }
        $this->database->executeStatement(
            'INSERT INTO settings (name, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)',
            [self::SITE_SETTING, (string) $deadline],
        );
    }

    #[\Override]
    public function groupDeadline(int $groupId): ?int
    {
        $value = $this->database->fetchOne('SELECT enrol_by FROM user_auth_two_factor_policy WHERE group_id = ?', [$groupId]);

        return is_int($value) || is_string($value) && ctype_digit($value) ? (int) $value : null;
    }

    #[\Override]
    public function setGroupDeadline(int $groupId, ?int $deadline): bool
    {
        if ($deadline === null) {
            $this->database->executeStatement('DELETE FROM user_auth_two_factor_policy WHERE group_id = ?', [$groupId]);

            return true;
        }

        return $this->database->executeStatement(
            'INSERT INTO user_auth_two_factor_policy (group_id, enrol_by)
             SELECT id, ? FROM user_auth_group WHERE id = ?
             ON DUPLICATE KEY UPDATE enrol_by = VALUES(enrol_by)',
            [$deadline, $groupId],
        ) > 0 || $this->groupDeadline($groupId) === $deadline;
    }
}
