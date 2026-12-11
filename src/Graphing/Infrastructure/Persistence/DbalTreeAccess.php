<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Kadupul\Graphing\Application\Port\TreeAccess;
use Kadupul\Graphing\Application\Query\TreeAccessDenied;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsAlias(TreeAccess::class)]
final readonly class DbalTreeAccess implements TreeAccess
{
    private const int TREES_REALM = 4;

    private DbalRealmPolicy $policy;

    public function __construct(
        private ConsoleAccess $console,
        #[Autowire(service: 'doctrine.dbal.web_connection')]
        private Connection $database,
    ) {
        $this->policy = new DbalRealmPolicy($database);
    }

    #[\Override]
    public function authorize(): Actor
    {
        $actor = $this->console->consoleActor();
        if ($actor === null) {
            throw new TreeAccessDenied(true);
        }
        if (!$this->policy->allowsRead($actor->id, self::TREES_REALM)) {
            throw new TreeAccessDenied(false);
        }
        return $actor;
    }

    #[\Override]
    public function assertCurrent(int $actorId): void
    {
        $this->policy->assertTransaction();
        $actor = $this->console->consoleActor();
        if ($actor === null || $actor->id !== $actorId || !$this->policy->allowsWrite($actorId, self::TREES_REALM)) {
            throw new TreeAccessDenied($actor === null);
        }
    }

    #[\Override]
    public function allowsTree(int $actorId, int $treeId): bool
    {
        if ($actorId < 1 || $treeId < 1) {
            return false;
        }
        $lock = $this->database->isTransactionActive() && $this->database->getDatabasePlatform() instanceof AbstractMySQLPlatform ? ' LOCK IN SHARE MODE' : '';
        $policy = $this->database->fetchOne('SELECT policy_trees FROM user_auth WHERE id = ?' . $lock, [$actorId]);
        $excepted = $this->database->fetchOne('SELECT user_id FROM user_auth_perms WHERE user_id = ? AND type = 2 AND item_id = ?' . $lock, [$actorId, $treeId]) !== false;
        if (self::allows($policy, $excepted)) {
            return true;
        }
        // Each enabled group's policy applies to that group's own exceptions, as get_allowed_trees() reads them.
        $groups = $this->database->fetchAllAssociative("SELECT g.id, g.policy_trees FROM user_auth_group g
            INNER JOIN user_auth_group_members m ON m.group_id = g.id WHERE g.enabled = 'on' AND m.user_id = ? ORDER BY g.id" . $lock, [$actorId]);
        foreach ($groups as $group) {
            $excepted = $this->database->fetchOne('SELECT group_id FROM user_auth_group_perms WHERE group_id = ? AND type = 2 AND item_id = ?' . $lock, [$group['id'], $treeId]) !== false;
            if (self::allows($group['policy_trees'], $excepted)) {
                return true;
            }
        }
        return false;
    }

    /** auth_check_perms(): policy 1 allows all but the exceptions, policy 2 allows only them; any other value allows nothing. */
    private static function allows(mixed $policy, bool $excepted): bool
    {
        $policy = is_int($policy) || is_string($policy) ? (int) $policy : 0;
        return ($policy === 1 && !$excepted) || ($policy === 2 && $excepted);
    }
}
