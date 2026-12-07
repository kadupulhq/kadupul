<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Legacy;

use Kadupul\Graphing\Application\Port\TreeBranchSorter;
use Kadupul\Platform\Contract\LegacyWorkerRunner;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/** Runs api_tree_sort_recursive() in the tree save worker, where automation's branch sorting also runs. */
#[AsAlias(TreeBranchSorter::class)]
final readonly class LegacyTreeBranchSorter implements TreeBranchSorter
{
    public function __construct(private LegacyWorkerRunner $worker) {}

    #[\Override]
    public function resort(int $treeId): void
    {
        // No timeout: stopping branch sorting half way would leave the positions inconsistent.
        $run = $this->worker->run('legacy-tree-save.php', LegacyTreeWriter::MARKER, ['database' => 'local', 'kind' => 'resort', 'tree_id' => $treeId], null);
        if (!$run['ok'] || ($run['result']['status'] ?? null) !== 'ok' || ($run['result']['id'] ?? null) !== $treeId) {
            throw new \RuntimeException('The tree branches could not be sorted.');
        }
    }
}
