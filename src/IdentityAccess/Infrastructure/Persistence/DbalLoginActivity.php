<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Kadupul\IdentityAccess\Application\Port\LoginActivity;
use Kadupul\IdentityAccess\Domain\AuthenticationLogResult;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsAlias(LoginActivity::class)]
final readonly class DbalLoginActivity implements LoginActivity
{
    public function __construct(
        #[Autowire(service: 'doctrine.dbal.main_connection')]
        private Connection $database,
    ) {}

    #[\Override]
    public function requiresHttps(): bool
    {
        return $this->setting('force_https') === 'on';
    }

    #[\Override]
    public function authMethod(): int
    {
        $method = $this->setting('auth_method');

        // The settings default is Builtin (1); an empty or other value is not.
        return $method === null ? 1 : (preg_match('/\A[0-9]+\z/D', $method) === 1 ? (int) $method : 0);
    }

    #[\Override]
    public function forcesComplexityOnLogin(): bool
    {
        return $this->setting('secpass_forceold') === 'on';
    }

    #[\Override]
    public function hasAnyAccess(int $userId): bool
    {
        if ($this->database->fetchOne('SELECT 1 FROM user_auth_realm WHERE user_id = ? LIMIT 1', [$userId]) !== false) {
            return true;
        }

        // PHP's loose comparison, as read_config_option('guest_user') > 0 was
        // written: a username names the guest as well as a numeric id.
        $guest = $this->setting('guest_user');
        if ($guest !== null && $guest > 0) {
            $views = $this->database->fetchAssociative(
                'SELECT show_tree, show_list, show_preview FROM user_auth WHERE id = ?',
                [$userId],
            );
            if ($views !== false && in_array('on', $views, true)) {
                return true;
            }
        }

        // Group realms count whether or not the group is enabled, as legacy
        // counted them; the per-request realm check still requires it.
        return $this->database->fetchOne(
            'SELECT 1
            FROM user_auth_group_realm AS r
            INNER JOIN user_auth_group_members AS m ON m.group_id = r.group_id
            WHERE m.user_id = ?
            LIMIT 1',
            [$userId],
        ) !== false;
    }

    #[\Override]
    public function recordAttempt(string $username, int $userId, AuthenticationLogResult $result, string $address): void
    {
        $this->database->executeStatement(
            'INSERT IGNORE INTO user_log (username, user_id, result, ip, time) VALUES (?, ?, ?, ?, NOW())',
            [$username, $userId, $result->value, $address],
        );
    }

    #[\Override]
    public function recordLastLogin(int $userId): void
    {
        $days = $this->setting('secpass_expireaccount');
        if ($days === null || !($days > 0)) {
            return;
        }

        $this->database->executeStatement(
            "UPDATE user_auth SET lastlogin = ? WHERE id = ? AND realm = 0 AND enabled = 'on'",
            [time(), $userId],
        );
    }

    #[\Override]
    public function loginOptions(int $userId): int
    {
        $group = $this->database->fetchOne(
            'SELECT MAX(g.login_opts)
            FROM user_auth_group AS g
            INNER JOIN user_auth_group_members AS m ON m.group_id = g.id
            WHERE m.user_id = ? AND g.login_opts != 4',
            [$userId],
        );
        if (is_numeric($group) && (int) $group !== 0) {
            return (int) $group;
        }

        $own = $this->database->fetchOne('SELECT login_opts FROM user_auth WHERE id = ?', [$userId]);

        return is_numeric($own) ? (int) $own : 1;
    }

    #[\Override]
    public function loginDomains(): array
    {
        $domains = [];
        foreach ($this->database->fetchAllAssociative(
            "SELECT domain_id, domain_name, defdomain FROM user_domains WHERE enabled = 'on' ORDER BY domain_name",
        ) as $row) {
            if (is_numeric($row['domain_id'] ?? null) && is_string($row['domain_name'] ?? null)) {
                $domains[] = ['id' => (int) $row['domain_id'], 'name' => $row['domain_name'], 'default' => is_numeric($row['defdomain'] ?? null) && (int) $row['defdomain'] === 1];
            }
        }

        return $domains;
    }

    private function setting(string $name): ?string
    {
        $value = $this->database->fetchOne('SELECT value FROM settings WHERE name = ?', [$name]);

        return is_string($value) ? $value : null;
    }
}
