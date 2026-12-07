<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Extensions\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Kadupul\Extensions\Application\Port\PluginManagementAccess;
use Kadupul\Extensions\Application\Query\PluginManagementAccessDenied;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Admits a console account to Plugin Management with the account and realm
 * rules include/auth.php applied to plugins.php: an enabled, unlocked, non-guest
 * account under a supported authentication method holding realm 101 directly
 * or through an enabled group.
 */
#[AsAlias(PluginManagementAccess::class)]
final readonly class DbalPluginManagementAccess implements PluginManagementAccess
{
    private const int REALM = 101;

    public function __construct(
        private ConsoleAccess $console,
        #[Autowire(service: 'doctrine.dbal.web_connection')]
        private Connection $database,
    ) {}

    #[\Override]
    public function authorize(): Actor
    {
        $actor = $this->console->consoleActor();
        if ($actor === null) {
            throw new PluginManagementAccessDenied(true);
        }
        if (!$this->accountAllows($actor->id) || !$this->hasRealm($actor->id)) {
            throw new PluginManagementAccessDenied();
        }

        return $actor;
    }

    private function accountAllows(int $actorId): bool
    {
        $user = $this->database->fetchAssociative('SELECT username, enabled, locked, must_change_password FROM user_auth WHERE id = ?', [$actorId]);
        if ($user === false || $user['enabled'] !== 'on' || $user['locked'] === 'on' || $user['must_change_password'] === 'on') {
            return false;
        }
        $method = $this->database->fetchOne("SELECT value FROM settings WHERE name = 'auth_method'");
        if ($method !== false && !in_array($method, ['1', '2', '3', '4', 1, 2, 3, 4], true)) {
            return false;
        }
        $guest = $this->database->fetchOne("SELECT value FROM settings WHERE name = 'guest_user'");

        // guest_user holds an account id; older installs stored the username.
        return !is_numeric($guest) || $actorId !== (int) $guest ? $user['username'] !== $guest : false;
    }

    private function hasRealm(int $actorId): bool
    {
        return $this->database->fetchOne('SELECT realm_id FROM user_auth_realm WHERE user_id = ? AND realm_id = ?
            UNION SELECT r.realm_id FROM user_auth_group_realm r
            INNER JOIN user_auth_group_members m ON m.group_id = r.group_id
            INNER JOIN user_auth_group g ON g.id = r.group_id
            WHERE g.enabled = \'on\' AND m.user_id = ? AND r.realm_id = ?', [$actorId, self::REALM, $actorId, self::REALM]) !== false;
    }
}
