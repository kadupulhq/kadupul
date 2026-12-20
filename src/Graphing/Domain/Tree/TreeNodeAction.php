<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Domain\Tree;

enum TreeNodeAction: string
{
    case Children = 'get_node';
    case Copy = 'copy_node';
    case Create = 'create_node';
    case Delete = 'delete_node';
    case Move = 'move_node';
    case Rename = 'rename_node';
    case HostGrouping = 'get_host_sort';
    case SetHostGrouping = 'set_host_sort';
    case BranchOrder = 'get_branch_sort';
    case SetBranchOrder = 'set_branch_sort';

    public function writes(): bool
    {
        return match ($this) {
            self::Children, self::HostGrouping, self::BranchOrder => false,
            default => true,
        };
    }

    public function namesBranchOnly(): bool
    {
        return match ($this) {
            self::HostGrouping, self::SetHostGrouping, self::BranchOrder, self::SetBranchOrder => true,
            default => false,
        };
    }
}
