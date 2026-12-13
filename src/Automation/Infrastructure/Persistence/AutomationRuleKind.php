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

    public function plural(): string
    {
        return match ($this) {
            self::Graph => 'Graph Rules',
            self::Tree => 'Tree Rules',
        };
    }

    public function auditAction(): string
    {
        return match ($this) {
            self::Graph => 'automation.graph_rule',
            self::Tree => 'automation.tree_rule',
        };
    }

    public function stale(): string
    {
        return match ($this) {
            self::Graph => 'The graph rule changed since you opened this form. Reload before saving.',
            self::Tree => 'The tree rule changed since you opened this form. Reload before saving.',
        };
    }

    public function notFound(): string
    {
        return match ($this) {
            self::Graph => 'Graph rule not found.',
            self::Tree => 'Tree rule not found.',
        };
    }

    public function selectionInvalid(): string
    {
        return match ($this) {
            self::Graph => 'Invalid Graph Rule selection.',
            self::Tree => 'Invalid Tree Rule selection.',
        };
    }

    public function selectionMissing(): string
    {
        return match ($this) {
            self::Graph => 'One or more selected Graph Rules no longer exist.',
            self::Tree => 'One or more selected Tree Rules no longer exist.',
        };
    }
}
