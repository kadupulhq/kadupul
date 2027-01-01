<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Persistence;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Kadupul\IdentityAccess\Application\Port\GraphGrantStore;
use Kadupul\IdentityAccess\Domain\GraphGrant;
use Kadupul\IdentityAccess\Domain\GraphPrincipalType;

/** kadupul_graph_grant. Writes go to the main database; web reads use the web connection. */
final readonly class DbalGraphGrantStore implements GraphGrantStore
{
    public function __construct(private Connection $database, private Connection $reader) {}

    #[\Override]
    public function principalIds(GraphPrincipalType $type, string $name): array
    {
        $sql = $type === GraphPrincipalType::User
            ? 'SELECT id FROM user_auth WHERE username = ? ORDER BY id'
            : 'SELECT id FROM user_auth_group WHERE name = ? ORDER BY id';

        return array_map(self::integer(...), $this->database->fetchFirstColumn($sql, [$name]));
    }

    #[\Override]
    public function add(GraphGrant $grant, int $createdBy, int $created): void
    {
        $this->database->transactional(function () use ($grant, $createdBy, $created): void {
            $members = $this->lockAccounts($grant->principalType, $grant->principalId);
            $this->database->executeStatement(
                'INSERT INTO kadupul_graph_grant (principal_type, principal_id, scope_id, effect, inherit, created, created_by)
                VALUES (?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE inherit = VALUES(inherit), created = VALUES(created), created_by = VALUES(created_by)',
                [$grant->principalType->value, $grant->principalId, $grant->scopeId, $grant->deny ? 'deny' : 'allow', (int) $grant->inherit, $created, $createdBy],
            );
            $this->advance($members);
        });
    }

    #[\Override]
    public function remove(GraphPrincipalType $type, int $principalId, string $scopeId, bool $deny, ?bool $inherit): int
    {
        return $this->database->transactional(function () use ($type, $principalId, $scopeId, $deny, $inherit): int {
            $members = $this->lockAccounts($type, $principalId);
            $key = [$type->value, $principalId, $scopeId, $deny ? 'deny' : 'allow'];
            $removed = $inherit === null
                ? $this->database->executeStatement('DELETE FROM kadupul_graph_grant WHERE principal_type = ? AND principal_id = ? AND scope_id = ? AND effect = ?', $key)
                : $this->database->executeStatement('DELETE FROM kadupul_graph_grant WHERE principal_type = ? AND principal_id = ? AND scope_id = ? AND effect = ? AND inherit = ?', [...$key, (int) $inherit]);
            if ($removed > 0) {
                $this->advance($members);
            }

            return (int) $removed;
        });
    }

    #[\Override]
    public function list(?GraphPrincipalType $type, ?int $principalId, ?string $scopeId): array
    {
        $where = $parameters = [];
        foreach (['g.principal_type' => $type?->value, 'g.principal_id' => $principalId, 'g.scope_id' => $scopeId] as $column => $value) {
            if ($value !== null) {
                $where[] = $column . ' = ?';
                $parameters[] = $value;
            }
        }
        $rows = $this->database->fetchAllAssociative(
            "SELECT g.principal_type, g.principal_id, g.scope_id, g.effect, g.inherit,
                CASE g.principal_type WHEN 'user' THEN u.username ELSE ug.name END AS name
            FROM kadupul_graph_grant AS g
            LEFT JOIN user_auth AS u ON g.principal_type = 'user' AND u.id = g.principal_id
            LEFT JOIN user_auth_group AS ug ON g.principal_type = 'group' AND ug.id = g.principal_id"
            . ($where === [] ? '' : ' WHERE ' . implode(' AND ', $where))
            . ' ORDER BY g.principal_type, g.principal_id, g.scope_id, g.effect',
            $parameters,
        );

        return array_map(static fn(array $row): GraphGrant => new GraphGrant(
            GraphPrincipalType::from(self::text($row['principal_type'])),
            self::integer($row['principal_id']),
            self::text($row['scope_id']),
            $row['effect'] === 'deny',
            self::integer($row['inherit']) === 1,
            $row['name'] === null ? null : self::text($row['name']),
        ), $rows);
    }

    #[\Override]
    public function effective(int $userId): ?array
    {
        $account = $this->reader->fetchAssociative('SELECT enabled, locked, reset_perms FROM user_auth WHERE id = ?', [$userId]);
        if ($account === false || $account['enabled'] !== 'on' || $account['locked'] === 'on') {
            return null;
        }
        $rows = $this->reader->fetchAllAssociative(
            "SELECT scope_id, effect, inherit FROM kadupul_graph_grant WHERE principal_type = 'user' AND principal_id = ?
            UNION SELECT g.scope_id, g.effect, g.inherit FROM kadupul_graph_grant AS g
            INNER JOIN user_auth_group AS ug ON g.principal_type = 'group' AND ug.id = g.principal_id
            INNER JOIN user_auth_group_members AS m ON m.group_id = ug.id
            WHERE ug.enabled = 'on' AND m.user_id = ?
            ORDER BY scope_id, effect, inherit",
            [$userId, $userId],
        );

        return [
            'generation' => self::text($account['reset_perms']),
            'grants' => array_map(static fn(array $row): array => [
                'scope' => self::text($row['scope_id']),
                'deny' => $row['effect'] === 'deny',
                'inherit' => self::integer($row['inherit']) === 1,
            ], $rows),
        ];
    }

    /**
     * Locks the accounts a grant reaches, in id order, before the grant rows.
     *
     * @return list<int>
     */
    private function lockAccounts(GraphPrincipalType $type, int $principalId): array
    {
        $members = $type === GraphPrincipalType::User
            ? [$principalId]
            : array_map(self::integer(...), $this->database->fetchFirstColumn('SELECT user_id FROM user_auth_group_members WHERE group_id = ? ORDER BY user_id', [$principalId]));
        if ($members === []) {
            return [];
        }
        $lock = $this->database->getDatabasePlatform() instanceof AbstractMySQLPlatform ? ' FOR UPDATE' : '';

        return array_map(self::integer(...), $this->database->fetchFirstColumn(
            'SELECT id FROM user_auth WHERE id IN (?) ORDER BY id' . $lock,
            [$members],
            [ArrayParameterType::INTEGER],
        ));
    }

    /**
     * The permission generation the account's cached permissions are tied to,
     * with the same uint32 wrap as the other writers.
     *
     * @param list<int> $userIds
     */
    private function advance(array $userIds): void
    {
        if ($userIds !== []) {
            $this->database->executeStatement(
                'UPDATE user_auth SET reset_perms = (reset_perms % 4294967295) + 1 WHERE id IN (?)',
                [$userIds],
                [ArrayParameterType::INTEGER],
            );
        }
    }

    private static function integer(mixed $value): int
    {
        return is_int($value) || is_string($value) ? (int) $value : throw new \RuntimeException('Stored graph grant data is not valid.');
    }

    private static function text(mixed $value): string
    {
        return is_int($value) || is_string($value) ? (string) $value : throw new \RuntimeException('Stored graph grant data is not valid.');
    }
}
