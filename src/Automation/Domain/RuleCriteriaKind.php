<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Automation\Domain;

/**
 * The four lists of criteria a rule owns. A graph rule has Device Selection
 * criteria (automation_match_rule_items, rule_type 1) and Graph Creation
 * criteria (automation_graph_rule_items); a tree rule has Object Selection
 * criteria (automation_match_rule_items, rule_type 3) and Tree Creation
 * criteria (automation_tree_rule_items). Match items of both rule kinds share a
 * table, so the type is part of every query that reads or writes them.
 */
enum RuleCriteriaKind: string
{
    case DeviceMatch = 'device';
    case GraphCreation = 'graph';
    case ObjectMatch = 'object';
    case TreeCreation = 'tree';

    /** AUTOMATION_RULE_TYPE_GRAPH_MATCH and AUTOMATION_RULE_TYPE_TREE_MATCH in include/global_constants.php. */
    private const int GRAPH_MATCH = 1;
    private const int TREE_MATCH = 3;

    /** Host credentials must never become rule data or projected tree headings. */
    public function permitsField(string $field): bool
    {
        return $this === self::GraphCreation || !in_array(strtolower($field), [
            'h.snmp_community', 'h.snmp_username', 'h.snmp_password', 'h.snmp_priv_passphrase',
        ], true);
    }

    public function ruleTable(): string
    {
        return $this->isGraphRule() ? 'automation_graph_rules' : 'automation_tree_rules';
    }

    public function itemTable(): string
    {
        return match ($this) {
            self::DeviceMatch, self::ObjectMatch => 'automation_match_rule_items',
            self::GraphCreation => 'automation_graph_rule_items',
            self::TreeCreation => 'automation_tree_rule_items',
        };
    }

    /** The rule_type that separates a match item's list from the other rule kind's, or null for a table of its own. */
    public function matchType(): ?int
    {
        return match ($this) {
            self::DeviceMatch => self::GRAPH_MATCH,
            self::ObjectMatch => self::TREE_MATCH,
            default => null,
        };
    }

    public function isGraphRule(): bool
    {
        return $this === self::DeviceMatch || $this === self::GraphCreation;
    }

    /** Whether items have an operation, a field, an operator and a pattern (everything but Tree Creation). */
    public function isSelection(): bool
    {
        return $this !== self::TreeCreation;
    }

    /** @return list<string> the columns an item stores besides its ID, rule, type and sequence */
    public function valueColumns(): array
    {
        return $this->isSelection()
            ? ['operation', 'field', 'operator', 'pattern']
            : ['field', 'sort_type', 'propagate_changes', 'search_pattern', 'replace_pattern'];
    }
}
