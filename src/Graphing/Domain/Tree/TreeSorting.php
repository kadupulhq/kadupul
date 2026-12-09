<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Domain\Tree;

/** The TREE_ORDERING_* values graph_tree.sort_type and graph_tree_items.sort_children_type store. */
enum TreeSorting: int
{
    case Inherit = 0;
    case Manual = 1;
    case Alphabetic = 2;
    case Numeric = 3;
    case Natural = 4;

    /** The legacy form's label, also the message key. */
    public function label(): string
    {
        return match ($this) {
            self::Inherit => 'Inherit Parent Sorting',
            self::Manual => 'Manual Ordering (No Sorting)',
            self::Alphabetic => 'Alphabetic Ordering',
            self::Natural => 'Natural Ordering',
            self::Numeric => 'Numeric Ordering',
        };
    }

    /**
     * A whole tree has no parent to inherit from, so its form leaves Inherit
     * out. The order is the legacy drop-down's.
     *
     * @return list<self>
     */
    public static function forTree(): array
    {
        return [self::Manual, self::Alphabetic, self::Natural, self::Numeric];
    }
}
