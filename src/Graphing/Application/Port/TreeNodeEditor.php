<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Application\Port;

use Kadupul\Graphing\Application\Command\TreeNodeOperation;

interface TreeNodeEditor
{
    public function treeOf(int $actorId, string $branch): int;

    public function canView(int $actorId, int $tree): bool;

    public function holdsEditingLock(int $actorId, int $tree): bool;

    public function nodeIdInTree(int $actorId, int $tree, string $branch): ?string;

    public function isDescendantInTree(int $actorId, int $tree, string $branch, string $candidate): bool;

    public function perform(int $actorId, TreeNodeOperation $operation): string;

    /**
     * @return list<array{id: string, node_id: string, parent: string, position: int, kind: string, label: string, sort_type: string, host_grouping: string, depth: int}>
     */
    public function items(int $actorId, int $tree): array;

    /**
     * @return array{html: string, items: list<array{node_id: string, id: int, label: string}>}
     */
    public function available(int $actorId, string $kind, string $filter, string $siteIds = '', string $hostIds = ''): array;
}
