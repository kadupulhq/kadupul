<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

// Graph access as get_permission_string() words it, for the user and user
// group workers: every policy, the graph, device and template exceptions, the
// system graph policy and, for a user, that account's Hide Disabled setting.
// The name is not legacy-*.php, so the worker runner
// refuses to start it as a worker.

namespace Kadupul\LegacyWorker;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/**
 * @param list<int> $graphIds
 * @return array<int, array{effective: string, reason: string}>
 */
function user_graph_access(int $userId, array $graphIds): array
{
    // get_permission_string() reads this account's "hide disabled" setting.
    set_request_var('user_id', $userId);

    return graph_access(array_reverse(get_policies($userId)), $graphIds, 'h.disabled');
}

/**
 * A disabled group grants nothing yet; its rows show what enabling it would grant.
 * Hide Disabled belongs to an account, so a disabled device does not restrict a group.
 *
 * @param list<int> $graphIds
 * @return array<int, array{effective: string, reason: string}>
 */
function group_graph_access(int $groupId, array $graphIds): array
{
    return graph_access(db_fetch_assoc_prepared(
        "SELECT id, 'group' AS type, name, policy_graphs, policy_hosts, policy_graph_templates
         FROM user_auth_group
         WHERE id = ?",
        [$groupId],
    ), $graphIds, "''");
}

/**
 * @param list<array<string, mixed>> $policies
 * @param list<int> $graphIds
 * @param 'h.disabled'|"''" $disabled
 * @return array<int, array{effective: string, reason: string}>
 */
function graph_access(array $policies, array $graphIds, string $disabled): array
{
    if ($policies === [] || $graphIds === []) {
        return [];
    }
    $details = get_policy_join_select($policies);
    $rows = db_fetch_assoc_prepared(
        "SELECT gl.id, {$disabled} AS disabled, {$details['sql_select']}
         FROM graph_local AS gl
         LEFT JOIN host AS h ON h.id = gl.host_id
         {$details['sql_join']}
         WHERE gl.id IN (" . implode(',', array_fill(0, count($graphIds), '?')) . ')',
        $graphIds,
    );
    $access = [];
    foreach ($rows as $row) {
        $access[(int) $row['id']] = graph_access_text(get_permission_string($row, $policies));
    }

    return $access;
}

/**
 * The label and plain-text reason in get_permission_string() markup. The
 * reason is unescaped, so whoever prints it must escape it.
 *
 * @return array{effective: string, reason: string}
 */
function graph_access_text(string $markup): array
{
    if (preg_match('/\A<span data-tooltip=\'([^\']*)\' class=\'access(?:Granted|Restricted)\'>([^<]*)<\/span>\z/', $markup, $match) !== 1) {
        return ['effective' => $markup, 'reason' => ''];
    }

    return ['effective' => $match[2], 'reason' => htmlspecialchars_decode($match[1], ENT_QUOTES)];
}
