<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Collection\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Kadupul\Collection\Application\Port\CollectorAccess;
use Kadupul\Collection\Application\Query\CollectorAccessDenied;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * An active, non-guest account with Console Access (8) and Sites/Devices/Data (3).
 * The write recheck takes shared locks on the policy rows, so a revocation
 * waits for the write instead of racing it.
 */
#[AsAlias(CollectorAccess::class)]
final readonly class DbalCollectorAccess implements CollectorAccess
{
    private const int CONSOLE_REALM = 8;
    private const int COLLECTOR_REALM = 3;

    public function __construct(
        private ConsoleAccess $console,
        #[Autowire(service: 'doctrine.dbal.web_connection')]
        private Connection $database,
    ) {}

    public function authorize(): Actor
    {
        $actor = $this->console->consoleActor();
        if ($actor === null) {
            throw new CollectorAccessDenied(true);
        }
        if (!$this->accountAllows($actor->id, false) || !$this->hasRealm($actor->id, self::CONSOLE_REALM, false)
            || !$this->hasRealm($actor->id, self::COLLECTOR_REALM, false)) {
            throw new CollectorAccessDenied(false);
        }
        return $actor;
    }

    public function assertCurrent(int $actorId): void
    {
        if (!$this->database->isTransactionActive()) {
            throw new \LogicException('Write authorization requires an active transaction.');
        }
        $lock = $this->database->getDatabasePlatform() instanceof AbstractMySQLPlatform;
        $actor = $this->console->consoleActor();
        if ($actor === null || $actor->id !== $actorId || !$this->accountAllows($actorId, $lock)
            || !$this->hasRealm($actorId, self::CONSOLE_REALM, $lock) || !$this->hasRealm($actorId, self::COLLECTOR_REALM, $lock)) {
            throw new CollectorAccessDenied($actor === null);
        }
    }

    private function accountAllows(int $actorId, bool $lock): bool
    {
        $user = $this->database->fetchAssociative('SELECT username, enabled, locked, must_change_password FROM user_auth WHERE id = ?' . ($lock ? ' LOCK IN SHARE MODE' : ''), [$actorId]);
        if ($user === false || $user['enabled'] !== 'on' || $user['locked'] === 'on' || $user['must_change_password'] === 'on') {
            return false;
        }
        $settings = $this->database->fetchAllKeyValue("SELECT name, value FROM settings WHERE name IN ('auth_method', 'guest_user')" . ($lock ? ' LOCK IN SHARE MODE' : ''));
        if (isset($settings['auth_method']) && !in_array($settings['auth_method'], ['1', '2', '3', '4', 1, 2, 3, 4], true)) {
            return false;
        }
        $guest = $settings['guest_user'] ?? null;
        return $guest === null || ((string) $actorId !== (is_scalar($guest) ? (string) $guest : '') && $user['username'] !== $guest);
    }

    private function hasRealm(int $actorId, int $realmId, bool $lock): bool
    {
        if ($this->database->fetchOne('SELECT realm_id FROM user_auth_realm WHERE user_id = ? AND realm_id = ?' . ($lock ? ' LOCK IN SHARE MODE' : ''), [$actorId, $realmId]) !== false) {
            return true;
        }
        return $this->database->fetchOne("SELECT r.realm_id FROM user_auth_group_realm r
            INNER JOIN user_auth_group_members m ON m.group_id = r.group_id
            INNER JOIN user_auth_group g ON g.id = r.group_id
            WHERE g.enabled = 'on' AND m.user_id = ? AND r.realm_id = ? LIMIT 1" . ($lock ? ' LOCK IN SHARE MODE' : ''), [$actorId, $realmId]) !== false;
    }
}
