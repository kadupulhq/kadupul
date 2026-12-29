<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

use Kadupul\IdentityAccess\Contract\VisibilityClause;
use Kadupul\IdentityAccess\Contract\VisibilitySql;

const VISIBILITY_POLICIES = [
    ['id' => 5, 'kind' => 'user', 'policy_graphs' => 1, 'policy_hosts' => 2, 'policy_graph_templates' => '1'],
    ['id' => '6', 'kind' => 'group', 'policy_graphs' => 2, 'policy_hosts' => 1, 'policy_graph_templates' => 2],
];

test('a policy allows any of its alternatives', function (int $mode, string $user, string $group) {
    $name = static fn(VisibilityClause $clause): string => ($clause->allowsByDefault ? '' : '!') . $clause->subject->name . ($clause->isGroup ? ' of group ' : ' of user ') . $clause->holderId;
    $read = array_map(
        static fn(array $alternatives): string => implode(' or ', array_map(static fn(array $all): string => implode(' and ', array_map($name, $all)), $alternatives)),
        VisibilitySql::rule($mode, VISIBILITY_POLICIES),
    );

    expect($read)->toBe([$user, $group]);
})->with([
    [1, 'Graph of user 5 or !Device of user 5 or GraphTemplate of user 5', '!Graph of group 6 or Device of group 6 or !GraphTemplate of group 6'],
    [2, 'Graph of user 5 or !Device of user 5 and GraphTemplate of user 5', '!Graph of group 6 or Device of group 6 and !GraphTemplate of group 6'],
    [3, 'Graph of user 5 or !Device of user 5', '!Graph of group 6 or Device of group 6'],
    [4, 'Graph of user 5 or GraphTemplate of user 5', '!Graph of group 6 or !GraphTemplate of group 6'],
]);

test('the SQL text says the same', function () {
    expect(VisibilitySql::predicate(2, VISIBILITY_POLICIES))->toBe(
        '(gl.id NOT IN (SELECT item_id FROM user_auth_perms WHERE user_id = 5 AND type = 1)'
        . ' OR (h.id IN (SELECT item_id FROM user_auth_perms WHERE user_id = 5 AND type = 3)'
        . ' AND gl.graph_template_id NOT IN (SELECT item_id FROM user_auth_perms WHERE user_id = 5 AND type = 4)))'
        . ' OR (gl.id IN (SELECT item_id FROM user_auth_group_perms WHERE group_id = 6 AND type = 1)'
        . ' OR (h.id NOT IN (SELECT item_id FROM user_auth_group_perms WHERE group_id = 6 AND type = 3)'
        . ' AND gl.graph_template_id IN (SELECT item_id FROM user_auth_group_perms WHERE group_id = 6 AND type = 4)))',
    )
        ->and(VisibilitySql::predicate(3, [VISIBILITY_POLICIES[0]], static fn(): string => ''))->toBe('(1 = 1 OR 1 = 0)')
        ->and(VisibilitySql::predicate(3, [VISIBILITY_POLICIES[0]], static fn(): string => '8,9'))->toBe('(gl.id NOT IN (8,9) OR h.id IN (8,9))')
        ->and(VisibilitySql::predicate(3, []))->toBe('1 = 0');
});

test('a policy that cannot be read allows nothing', function (int $mode, array $policy) {
    expect(fn() => VisibilitySql::rule($mode, [$policy + VISIBILITY_POLICIES[0]]))->toThrow(RuntimeException::class, 'Unsupported visibility policy.')
        ->and(fn() => VisibilitySql::predicate($mode, [$policy + VISIBILITY_POLICIES[0]]))->toThrow(RuntimeException::class, 'Unsupported visibility policy.');
})->with([[0, []], [5, []], [1, ['policy_hosts' => 3]], [4, ['policy_hosts' => 0]], [1, ['policy_graphs' => null]]]);
