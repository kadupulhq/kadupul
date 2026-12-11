<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Application\Port;

use Kadupul\Graphing\Domain\Tree\GraphTree;
use Kadupul\Graphing\Domain\Tree\TreeBulkOperation;

/**
 * Writes throw \InvalidArgumentException for a refusal the user can correct,
 * including a stale revision or a lock held by someone else, and
 * TreeAccessDenied when the actor may not change the tree. Any other
 * exception leaves the outcome uncertain.
 */
interface TreeStore
{
    public const int MAX_SELECTION = 100;

    public function find(int $id): ?GraphTree;

    /**
     * @param list<int> $ids
     * @return array<int, GraphTree> keyed by ID, only for IDs that exist
     */
    public function findMany(array $ids): array;

    /** The owner, or a user holding User Management (realm 1) directly, may change a tree's settings and run bulk actions on it. */
    public function canManage(int $actorId, GraphTree $tree): bool;

    /**
     * Creates a tree, or saves an existing one the actor has locked.
     */
    public function save(int $actorId, ?int $id, string $name, int $sortType, bool $published, ?string $revision): TreeSaved;

    /** Take the editing lock; a tree another account has locked must be unlocked first. */
    public function lock(int $actorId, int $id): void;

    /** Anyone holding the Trees realm may release a lock, as legacy allowed. */
    public function unlock(int $actorId, int $id): void;

    /**
     * @param list<int> $ids
     * @param array<int, string> $revisions
     */
    public function apply(int $actorId, TreeBulkOperation $operation, array $ids, array $revisions): void;

    /** Swap the tree with its neighbour in display order; $offset is -1 or 1. $sequence is the order the list showed, so a moved row is refused. */
    public function move(int $actorId, int $id, int $offset, int $sequence): void;

    /** Renumber every tree by name. */
    public function sortByName(int $actorId, bool $descending): void;
}
