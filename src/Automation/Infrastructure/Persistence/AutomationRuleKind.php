<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Automation\Infrastructure\Persistence;

use Kadupul\Automation\Domain\GraphRule;
use Kadupul\Automation\Domain\TreeRule;

/**
 * The two rule tables that share one layout: <value>s holds the rules and
 * <value>_items their creation criteria, while both keep selection criteria
 * in automation_match_rule_items under their own rule_type. The value is also
 * the audited target type.
 */
enum AutomationRuleKind: string
{
    case Graph = 'automation_graph_rule';
    case Tree = 'automation_tree_rule';

    /** AUTOMATION_RULE_TYPE_GRAPH_MATCH or AUTOMATION_RULE_TYPE_TREE_MATCH. */
    public function matchType(): int
    {
        return match ($this) {
            self::Graph => 1,
            self::Tree => 3,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Graph => 'Graph Rule',
            self::Tree => 'Tree Rule',
        };
    }

    /** @param array<string, mixed> $row */
    public function revisionOf(array $row): string
    {
        return match ($this) {
            self::Graph => GraphRule::revisionOf($row),
            self::Tree => TreeRule::revisionOf($row),
        };
    }
}
