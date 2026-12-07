<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Domain\Tree;

/** The tree list's drop-down actions. */
enum TreeBulkOperation: string
{
    case Delete = 'delete';
    case Publish = 'publish';
    case Unpublish = 'unpublish';
    case Unlock = 'unlock';

    /** Graph view caches trees by these stamps; legacy left them alone when unlocking. */
    public function changesTrees(): bool
    {
        return $this !== self::Unlock;
    }
}
