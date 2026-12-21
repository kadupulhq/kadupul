<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\DataInput\Infrastructure\Legacy;

use Kadupul\DataInput\Application\Port\DataInputAccess;
use Kadupul\DataInput\Application\DataInputDenied;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Platform\Contract\DatabaseConnection;

final readonly class LegacyDataInputAccess implements DataInputAccess
{
    private const int REALM_ID = 2;

    /** @param int $realmId the feature realm: 2 for Data Input Methods, 13 for Data Queries through LegacyDataQueryAccess */
    public function __construct(private ConsoleAccess $console, private DatabaseConnection $database, private int $realmId = self::REALM_ID) {}

    public function authorize(): Actor
    {
        $actor = $this->console->consoleActor();
        if ($actor === null) {
            throw new DataInputDenied(true);
        }
        if (!$this->accountAllows($actor->id) || !$this->hasRealm($actor->id, 8, false) || !$this->hasRealm($actor->id, $this->realmId, false)) {
            throw new DataInputDenied(false);
        }
        return $actor;
    }

    public function assertCurrent(int $actorId): void
    {
        $db = $this->database->get();
        if (!$db->inTransaction()) {
            throw new \LogicException('Write authorization requires an active transaction.');
        }
        $actor = $this->console->consoleActor();
        if ($actor === null || $actor->id !== $actorId || !$this->accountAllows($actorId)
            || !$this->hasRealm($actorId, 8, true) || !$this->hasRealm($actorId, $this->realmId, true)) {
            throw new DataInputDenied($actor === null);
        }
    }

    private function accountAllows(int $actorId): bool
    {
        $db = $this->database->get();
        $suffix = $db->inTransaction() && $db->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $query = $db->prepare('SELECT id, username, enabled, locked, must_change_password, password_change FROM user_auth WHERE id = ?' . $suffix);
        $query->execute([$actorId]);
        $user = $query->fetch(\PDO::FETCH_ASSOC);
        if (!is_array($user) || ($user['enabled'] ?? null) !== 'on' || ($user['locked'] ?? null) === 'on') {
            return false;
        }
        $authStmt = $db->query("SELECT value FROM settings WHERE name = 'auth_method'" . $suffix);
        $auth = $authStmt === false ? false : $authStmt->fetchColumn();
        $authCode = self::int($auth);
        if ($auth !== false && !in_array($authCode, [1, 2, 3, 4], true)) {
            return false;
        }
        if (($user['must_change_password'] ?? '') === 'on' && ($auth === false || $authCode === 1) && ($user['password_change'] ?? '') === 'on') {
            return false;
        }
        $guestStmt = $db->query("SELECT value FROM settings WHERE name = 'guest_user'" . $suffix);
        $guest = $guestStmt === false ? false : $guestStmt->fetchColumn();
        return $actorId !== self::int($guest) && ($user['username'] ?? null) !== $guest;
    }

    private function hasRealm(int $actorId, int $realmId, bool $lock): bool
    {
        if ($actorId < 1) {
            return false;
        }
        $db = $this->database->get();
        $suffix = $lock && $db->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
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
            foreach (['user_auth_group_realm', 'user_auth_group_members', 'user_auth_group'] as $table) {
                $query = $db->query('SHOW TABLES LIKE ' . $db->quote($table));
                if ($query === false || $query->fetchColumn() === false) {
                    return false;
                }
            }
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    private static function int(mixed $value): int
    {
        return is_int($value) ? $value : (is_numeric($value) ? (int) $value : 0);
    }
}
