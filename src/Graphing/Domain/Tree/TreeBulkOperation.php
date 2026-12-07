<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Domain\Tree;

/** The tree list's drop-down actions; the legacy drp_action numbers are kept for old links. */
enum TreeBulkOperation: string
{
    case Delete = 'delete';
    case Publish = 'publish';
    case Unpublish = 'unpublish';
    case Unlock = 'unlock';

    public static function fromLegacy(string $action): ?self
    {
        return match ($action) {
            '1' => self::Delete,
            '2' => self::Publish,
            '3' => self::Unpublish,
            '4' => self::Unlock,
            default => null,
        };
    }

    /** Graph view caches trees by these stamps; legacy left them alone when unlocking. */
    public function changesTrees(): bool
    {
        return $this !== self::Unlock;
    }
}
