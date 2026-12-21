<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Infrastructure\Legacy;

use Kadupul\Navigation\Application\Port\LinkAccess;
use Kadupul\Navigation\Application\Query\LinkAccessDenied;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Platform\Contract\DatabaseConnection;

/** Link access rules over the legacy user, realm and group tables. Managing links needs realm 15; writes also need realm 8 and are rechecked inside the transaction. */
final readonly class LegacyLinkAccess implements LinkAccess
{
    private const int REALM_ID = 15;

    /** Wires the console actor lookup and the legacy database. */
    public function __construct(private ConsoleAccess $console, private DatabaseConnection $database) {}

    /**
     * Returns the signed-in console user when their account is usable and holds the links realm.
     *
     * @throws LinkAccessDenied when nobody is signed in (unauthenticated) or the account or realm check fails
     */
    public function authorize(): Actor
    {
        $actor = $this->console->consoleActor();
        if ($actor === null) {
            throw new LinkAccessDenied(true);
        }
        if (!$this->accountAllows($actor->id) || !$this->hasRealm($actor->id, self::REALM_ID, false)) {
            throw new LinkAccessDenied(false);
        }
        return $actor;
    }

    /**
     * Rechecks the account and both realms with locking reads inside the active transaction.
     *
     * @throws LinkAccessDenied when the console user is not this actor or lacks a required grant
     * @throws \LogicException when no transaction is active
     */
    public function assertCurrent(int $actorId): void
    {
        $db = $this->database->get();
        if (!$db->inTransaction()) {
            throw new \LogicException('Write authorization requires an active transaction.');
        }
        $actor = $this->console->consoleActor();
        if ($actor === null || $actor->id !== $actorId || !$this->accountAllows($actorId)
            || !$this->hasRealm($actorId, 8, true) || !$this->hasRealm($actorId, self::REALM_ID, true)) {
            throw new LinkAccessDenied($actor === null);
        }
    }

    /** True when the account is enabled, unlocked, not awaiting a password change, not the guest, and the authentication method is a known one. */
    private function accountAllows(int $actorId): bool
    {
        $db = $this->database->get();
        // Match the console adapter's locking reads: policy remains current
        // and protected through commit without upgrading its shared locks.
        $suffix = $this->readLock($db->inTransaction());
        $query = $db->prepare('SELECT id, username, enabled, locked, must_change_password FROM user_auth WHERE id = ?' . $suffix);
        $query->execute([$actorId]);
        $user = $query->fetch(\PDO::FETCH_ASSOC);
        if (!is_array($user) || ($user['enabled'] ?? null) !== 'on' || ($user['locked'] ?? null) === 'on' || ($user['must_change_password'] ?? '') === 'on') {
            return false;
        }
        $auth = self::column($db->query("SELECT value FROM settings WHERE name = 'auth_method'" . $suffix));
        if ($auth !== false && !in_array(is_scalar($auth) ? (int) $auth : 0, [1, 2, 3, 4], true)) {
            return false;
        }
        $guest = self::column($db->query("SELECT value FROM settings WHERE name = 'guest_user'" . $suffix));
        return $actorId !== (is_scalar($guest) ? (int) $guest : 0) && ($user['username'] ?? null) !== $guest;
    }

    /** True when the user holds the realm directly or through an enabled group; $lock adds a share lock on MySQL. */
    private function hasRealm(int $actorId, int $realmId, bool $lock): bool
    {
        if ($actorId < 1) {
            return false;
        }
        $db = $this->database->get();
        $suffix = $this->readLock($lock);
        $query = $db->prepare('SELECT realm_id FROM user_auth_realm WHERE user_id = ? AND realm_id = ?' . $suffix);
        $query->execute([$actorId, $realmId]);
        if ($query->fetchColumn() !== false) {
            return true;
        }
        if (!$this->groupTablesExist($db)) {
            return false;
        }
        $query = $db->prepare("SELECT r.realm_id FROM user_auth_group_realm r
            INNER JOIN user_auth_group_members m ON m.group_id = r.group_id
            INNER JOIN user_auth_group g ON g.id = r.group_id
            WHERE g.enabled = 'on' AND m.user_id = ? AND r.realm_id = ? LIMIT 1" . $suffix);
        $query->execute([$actorId, $realmId]);
        return $query->fetchColumn() !== false;
    }

    /** The share-lock suffix for MySQL reads, or an empty string. */
    private function readLock(bool $lock): string
    {
        return $lock && $this->database->get()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' LOCK IN SHARE MODE' : '';
    }

    /** True when the user group tables are installed; older schemas have none. */
    private function groupTablesExist(\PDO $db): bool
    {
        if ($db->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $query = $db->prepare("SELECT name FROM sqlite_master WHERE type = 'table' AND name = ?");
            foreach (['user_auth_group_realm', 'user_auth_group_members', 'user_auth_group'] as $table) {
                $query->execute([$table]);
                if ($query->fetchColumn() === false) {
                    return false;
                }
            }
            return true;
        }
        try {
            return self::column($db->query("SHOW TABLES LIKE 'user_auth_group_realm'")) !== false
                && self::column($db->query("SHOW TABLES LIKE 'user_auth_group_members'")) !== false
                && self::column($db->query("SHOW TABLES LIKE 'user_auth_group'")) !== false;
        } catch (\Throwable) {
            return false;
        }
    }

    private static function column(\PDOStatement|false $query): mixed
    {
        return $query === false ? false : $query->fetchColumn();
    }
}
