<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Persistence;

use Kadupul\IdentityAccess\Contract\RealmGrantManager;
use Kadupul\Platform\Contract\DatabaseConnection;

/**
 * Manages user_auth_realm, user_auth_group_realm, and user_auth.reset_perms on
 * the installation PDO connection so mutations participate atomically in a
 * caller's transaction. Revocation reads user_auth_group_members to find the
 * group holders whose generation must move.
 */
final readonly class InstallationRealmGrantManager implements RealmGrantManager
{
    public function __construct(private DatabaseConnection $database) {}

    #[\Override]
    public function lockActorForGrant(int $actorId): void
    {
        $db = $this->database->get();
        $suffix = $db->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $actor = $db->prepare('SELECT id FROM user_auth WHERE id = ?' . $suffix);
        if (!$actor->execute([$actorId])) {
            throw new \RuntimeException('Actor lock was not confirmed.');
        }
        $actor->fetchColumn();
        $actor->closeCursor();
    }

    #[\Override]
    public function grantRealmAndInvalidateCache(int $userId, int $realmId): void
    {
        if ($userId < 1 || $realmId < 1) {
            throw new \InvalidArgumentException('User id and realm id must be positive.');
        }

        $db = $this->database->get();
        $db->prepare('REPLACE INTO user_auth_realm (user_id, realm_id) VALUES (?, ?)')->execute([$userId, $realmId]);
        $this->advanceEpochs($db, [$userId], true);
    }

    #[\Override]
    public function revokeRealm(int $realmId): void
    {
        if ($realmId < 1) {
            throw new \InvalidArgumentException('Realm id must be positive.');
        }

        $db = $this->database->get();
        $suffix = $db->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        // Read the holders before their grants go: a session keeps its cached
        // realm answers until the user's permission generation moves. Lock the
        // accounts before the grant rows, the order the membership writers use.
        foreach (array_chunk($this->holders($db, $realmId, ''), 1000) as $chunk) {
            $this->epochs($db, $chunk, $suffix);
        }
        $holders = $this->holders($db, $realmId, $suffix);

        $db->prepare('DELETE FROM user_auth_realm WHERE realm_id = ?')->execute([$realmId]);
        $db->prepare('DELETE FROM user_auth_group_realm WHERE realm_id = ?')->execute([$realmId]);
        // A grant row can outlive its account; only existing users have a generation.
        $this->advanceEpochs($db, $holders, false);
    }

    /**
     * Lists, in id order, the users granted $realmId directly or through a group.
     *
     * @return list<int>
     */
    private function holders(\PDO $db, int $realmId, string $lock): array
    {
        $direct = $db->prepare('SELECT user_id FROM user_auth_realm WHERE realm_id = ?' . $lock);
        $direct->execute([$realmId]);
        $members = $db->prepare('SELECT m.user_id FROM user_auth_group_realm AS r INNER JOIN user_auth_group_members AS m ON m.group_id = r.group_id WHERE r.realm_id = ?' . $lock);
        $members->execute([$realmId]);
        $holders = [];
        foreach ([...$direct->fetchAll(\PDO::FETCH_COLUMN), ...$members->fetchAll(\PDO::FETCH_COLUMN)] as $holder) {
            $holders[filter_var($holder, FILTER_VALIDATE_INT, ['options' => ['default' => 0]])] = true;
        }
        $holders = array_keys($holders);
        sort($holders, SORT_NUMERIC);

        return $holders;
    }

    /**
     * Advances reset_perms for $userIds with the uint32 wrap and confirms each
     * stored value, in bounded chunks on the caller's connection.
     *
     * @param list<int> $userIds
     */
    private function advanceEpochs(\PDO $db, array $userIds, bool $required): void
    {
        // A locking read sees the latest committed generation, not the transaction snapshot.
        $lock = $db->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        foreach (array_chunk($userIds, 1000) as $chunk) {
            $current = $this->epochs($db, $chunk, $lock);
            if ($required && count($current) !== count($chunk)) {
                throw new \RuntimeException('Permission generation unavailable.');
            }
            if ($current === []) {
                continue;
            }
            $expected = array_map(static fn(int $epoch): int => $epoch === 4294967295 ? 1 : $epoch + 1, $current);
            $ids = array_keys($expected);
            $epoch = $db->prepare('UPDATE user_auth SET reset_perms = (reset_perms % 4294967295) + 1 WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
            if (!$epoch->execute($ids) || $epoch->rowCount() !== count($ids)) {
                throw new \RuntimeException('Permission invalidation was not confirmed.');
            }
            if ($this->epochs($db, $ids, '') !== $expected) {
                throw new \RuntimeException('Permission invalidation readback changed.');
            }
        }
    }

    /**
     * Reads reset_perms for the existing users among $userIds, keyed by id in id order.
     *
     * @param list<int> $userIds
     *
     * @return array<int, int>
     */
    private function epochs(\PDO $db, array $userIds, string $lock): array
    {
        $query = $db->prepare('SELECT id, reset_perms FROM user_auth WHERE id IN (' . implode(',', array_fill(0, count($userIds), '?')) . ') ORDER BY id' . $lock);
        $query->execute($userIds);
        $epochs = [];
        foreach ($query->fetchAll(\PDO::FETCH_KEY_PAIR) as $id => $stored) {
            $epoch = filter_var($stored, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 4294967295]]);
            if ($epoch === false) {
                throw new \RuntimeException('Permission generation unavailable.');
            }
            $epochs[(int) $id] = $epoch;
        }

        return $epochs;
    }
}
