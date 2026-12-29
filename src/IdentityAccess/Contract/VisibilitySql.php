<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Contract;

/**
 * Transitional projection of the legacy visibility rules, shared by the PDO
 * write path and the DBAL read path so the two cannot drift apart.
 * Identifiers and modes come from stored policies, never HTTP input. No
 * cached permission shortcut may bypass device exceptions.
 */
final class VisibilitySql
{
    public const MODE = "SELECT value FROM settings WHERE name = 'graph_auth_method'";
    public const USER_POLICY = "SELECT id, 'user' AS kind, policy_graphs, policy_hosts, policy_graph_templates FROM user_auth WHERE id = ?";
    public const GROUP_POLICY = "SELECT g.id, 'group' AS kind, g.policy_graphs, g.policy_hosts, g.policy_graph_templates
            FROM user_auth_group g JOIN user_auth_group_members m ON m.group_id = g.id WHERE m.user_id = ? AND g.enabled = 'on'";
    // Normal reads retain one statement snapshot for user/group policies.
    public const POLICIES = self::USER_POLICY . ' UNION ALL ' . self::GROUP_POLICY;

    public static function mode(mixed $stored): int
    {
        $mode = $stored === false ? 1 : (is_int($stored) || is_string($stored) ? (int) $stored : 0);
        if (!in_array($mode, [1, 2, 3, 4], true)) {
            throw new \RuntimeException('Unsupported visibility policy.');
        }

        return $mode;
    }

    /**
     * What each policy allows, one entry per policy: a graph is visible when
     * every clause of any alternative of any policy holds.
     *
     * @param list<array<string, mixed>> $policies rows selected by USER_POLICY and GROUP_POLICY
     * @return list<non-empty-list<non-empty-list<VisibilityClause>>>
     */
    public static function rule(int $mode, array $policies): array
    {
        $rule = [];
        foreach ($policies as $policy) {
            $rawId = $policy['id'];
            $id = is_int($rawId) || is_string($rawId) ? (int) $rawId : 0;
            $clause = static function (VisibilitySubject $subject, mixed $default) use ($policy, $id): VisibilityClause {
                $default = is_int($default) || is_string($default) ? (int) $default : 0;
                if (!in_array($default, [1, 2], true)) {
                    throw new \RuntimeException('Unsupported visibility policy.');
                }

                return new VisibilityClause($subject, $policy['kind'] !== 'user', $id, $default === 1);
            };
            $graph = $clause(VisibilitySubject::Graph, $policy['policy_graphs']);
            $device = $clause(VisibilitySubject::Device, $policy['policy_hosts']);
            $template = $clause(VisibilitySubject::GraphTemplate, $policy['policy_graph_templates']);
            $rule[] = match ($mode) {
                1 => [[$graph], [$device], [$template]],
                2 => [[$graph], [$device, $template]],
                3 => [[$graph], [$device]],
                4 => [[$graph], [$template]],
                default => throw new \RuntimeException('Unsupported visibility policy.'),
            };
        }

        return $rule;
    }

    /**
     * The rule as SQL text, with the host table as "h" and graph_local as "gl".
     *
     * @param list<array<string, mixed>> $policies rows selected by USER_POLICY and GROUP_POLICY
     * @param null|\Closure(string): string $exceptions turns an exception
     *        subquery into the SQL list placed inside IN (...); an empty
     *        string means the policy has no exceptions of that type
     */
    public static function predicate(int $mode, array $policies, ?\Closure $exceptions = null): string
    {
        $sql = static function (VisibilityClause $clause) use ($exceptions): string {
            $holder = $clause->isGroup ? 'group' : 'user';
            $subquery = 'SELECT item_id FROM user_auth_' . ($clause->isGroup ? 'group_' : '') . "perms WHERE {$holder}_id = $clause->holderId AND type = {$clause->subject->value}";
            $items = $exceptions === null ? $subquery : $exceptions($subquery);
            if ($items === '') {
                return $clause->allowsByDefault ? '1 = 1' : '1 = 0';
            }
            $field = match ($clause->subject) {
                VisibilitySubject::Graph => 'gl.id',
                VisibilitySubject::Device => 'h.id',
                VisibilitySubject::GraphTemplate => 'gl.graph_template_id',
            };

            return $field . ($clause->allowsByDefault ? ' NOT IN (' : ' IN (') . $items . ')';
        };
        $predicates = [];
        foreach (self::rule($mode, $policies) as $alternatives) {
            $predicates[] = '(' . implode(' OR ', array_map(static function (array $clauses) use ($sql): string {
                $all = implode(' AND ', array_map($sql, $clauses));

                return count($clauses) === 1 ? $all : "($all)";
            }, $alternatives)) . ')';
        }

        return $predicates === [] ? '1 = 0' : implode(' OR ', $predicates);
    }
}
