<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Application\Port;

/** Re-sorts a tree's branches with the legacy sorting code that automation and the item editor share. */
interface TreeBranchSorter
{
    /** @throws \RuntimeException when the outcome is not confirmed */
    public function resort(int $treeId): void;
}
