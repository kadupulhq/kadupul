<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Application\Port;

use Kadupul\IdentityAccess\Contract\Actor;

/** The Trees realm (4), as tree.php required it at every entry point. */
interface TreeAccess
{
    /** @throws \Kadupul\Graphing\Application\Query\TreeAccessDenied */
    public function authorize(): Actor;

    /**
     * Recheck the account, the console realm and the Trees realm inside the caller's write transaction.
     *
     * @throws \Kadupul\Graphing\Application\Query\TreeAccessDenied
     */
    public function assertCurrent(int $actorId): void;

    /**
     * is_tree_allowed(): the account's tree policy and exceptions, or any
     * enabled group's. Inside a write transaction the policy rows are
     * share-locked, so a revocation waits for the write.
     */
    public function allowsTree(int $actorId, int $treeId): bool;
}
