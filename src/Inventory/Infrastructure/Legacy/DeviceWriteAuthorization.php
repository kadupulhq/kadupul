<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Infrastructure\Legacy;

use PDO;

/** Lock every grant and policy input used by a device-management write. */
final class DeviceWriteAuthorization
{
    /**
     * Checks that the actor may manage devices, locking the rows it reads.
     * The actor must exist, be enabled and unlocked, not be the guest user, hold the realms for device management (3 and 8), and the authentication method must be a supported one.
     */
    public function allows(PDO $connection, int $actorId): bool
    {
        $settingsQuery = $connection->query("SELECT name, value FROM settings WHERE name IN ('auth_method', 'guest_user') LOCK IN SHARE MODE");
        if ($settingsQuery === false) {
            return false;
        }
        $policy = $settingsQuery->fetchAll(PDO::FETCH_KEY_PAIR);
        $query = $connection->prepare('SELECT id, username, enabled, locked FROM user_auth WHERE id = ? FOR UPDATE');
        $query->execute([$actorId]);
        $actor = $query->fetch(PDO::FETCH_ASSOC);
        $hasRealm = static function (int $realm) use ($connection, $actorId): bool {
            $query = $connection->prepare('SELECT realm_id FROM user_auth_realm WHERE user_id = ? AND realm_id = ? LOCK IN SHARE MODE');
            $query->execute([$actorId, $realm]);
            if ($query->fetchColumn() !== false) {
                return true;
            }
            $query = $connection->prepare("SELECT r.realm_id FROM user_auth_group_realm r
                INNER JOIN user_auth_group_members m ON m.group_id = r.group_id
                INNER JOIN user_auth_group g ON g.id = r.group_id
                WHERE g.enabled = 'on' AND m.user_id = ? AND r.realm_id = ? LIMIT 1 LOCK IN SHARE MODE");
            $query->execute([$actorId, $realm]);
            return $query->fetchColumn() !== false;
        };
        $guestRaw = $policy['guest_user'] ?? '0';
        $guest = is_scalar($guestRaw) ? (string) $guestRaw : '0';
        $authMethodRaw = $policy['auth_method'] ?? 1;
        $authMethod = is_scalar($authMethodRaw) ? (int) $authMethodRaw : 0;
        return is_array($actor) && $actor !== [] && ($actor['enabled'] ?? null) === 'on' && ($actor['locked'] ?? null) !== 'on'
            && in_array($authMethod, [1, 2, 3, 4], true)
            && (int) $guest !== $actorId && $guest !== ($actor['username'] ?? null)
            && $hasRealm(8) && $hasRealm(3);
    }
}
