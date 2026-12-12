<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Legacy;

use Doctrine\DBAL\Connection;
use Kadupul\IdentityAccess\Contract\ResourceAccess;
use Kadupul\IdentityAccess\Infrastructure\Persistence\DbalManagementVisibility;
use Kadupul\Platform\Contract\DatabaseConnection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** Resource ownership complements the caller's authenticated console boundary. */
final readonly class LegacyResourceAccess implements ResourceAccess
{
    public function __construct(
        private DatabaseConnection $database,
        // Graph visibility is projected and evaluated on this one connection,
        // as ManagementVisibility requires.
        #[Autowire(service: 'doctrine.dbal.web_connection')]
        private ?Connection $graphs = null,
    ) {}
    public function canManageTree(int $actorId, int $ownerId): bool
    {
        return $this->realm($actorId, 1, false) || ($this->realm($actorId, 4) && $actorId === $ownerId);
    }
    public function canManageReport(int $actorId, int $ownerId): bool
    {
        // The owner matters only as "the actor or not": ReportGate::manageable() relies on that to decide bulk selections once.
        return $this->realm($actorId, 1, false) || $this->realm($actorId, 21)
            || ($this->realm($actorId, 22) && $actorId === $ownerId);
    }
    public function canViewGraph(int $actorId, int $localGraphId): bool
    {
        if ($actorId < 1 || $localGraphId < 1 || $this->graphs === null) {
            return false;
        }
        // The same projection of get_allowed_graphs() without view filters
        // that is_graph_allowed() evaluates, so the two cannot drift apart.
        try {
            $visible = (new DbalManagementVisibility($this->graphs))->forActor($actorId)['graphs'];
            return $this->graphs->fetchOne('SELECT 1 FROM (' . $visible . ') AS visible WHERE visible.id = ? LIMIT 1', [$localGraphId]) !== false;
        } catch (\RuntimeException|\Doctrine\DBAL\Exception) {
            // An unknown account or an unreadable policy grants nothing.
            return false;
        }
    }

    private function realm(int $actorId, int $realmId, bool $groups = true): bool
    {
        if ($actorId < 1) {
            return false;
        }
        $db = $this->database->get();
        $lock = $db->inTransaction() ? ' LOCK IN SHARE MODE' : '';
        $query = $db->prepare('SELECT realm_id FROM user_auth_realm WHERE user_id = ? AND realm_id = ?' . $lock);
        $query->execute([$actorId, $realmId]);
        if ($query->fetchColumn() !== false) {
            return true;
        }
        if (!$groups) {
            return false;
        }
        $query = $db->prepare("SELECT r.realm_id FROM user_auth_group_realm r INNER JOIN user_auth_group_members m ON m.group_id = r.group_id INNER JOIN user_auth_group g ON g.id = r.group_id WHERE g.enabled = 'on' AND m.user_id = ? AND r.realm_id = ? LIMIT 1" . $lock);
        $query->execute([$actorId, $realmId]);
        return $query->fetchColumn() !== false;
    }
}
