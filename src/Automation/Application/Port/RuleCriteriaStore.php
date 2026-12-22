<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Automation\Application\Port;

use Kadupul\Automation\Domain\RuleCriteria;
use Kadupul\Automation\Domain\RuleCriteriaKind;
use Kadupul\Automation\Domain\RuleCriterion;
use Kadupul\Automation\Domain\RuleCriterionChange;
use Kadupul\Automation\Domain\RuleSummary;

/**
 * The criteria of graph and tree rules: the items of automation_match_rule_items,
 * automation_graph_rule_items and automation_tree_rule_items. Every method is
 * scoped to one kind of one rule, so an item of another rule or kind is
 * never read, moved or removed through it. The rules' own settings stay with
 * GraphRuleStore and TreeRuleStore.
 */
interface RuleCriteriaStore
{
    public function rule(RuleCriteriaKind $kind, int $ruleId): ?RuleSummary;

    /** In list order: sequence, then ID. */
    public function criteria(RuleCriteriaKind $kind, int $ruleId): RuleCriteria;

    public function find(RuleCriteriaKind $kind, int $ruleId, int $itemId): ?RuleCriterion;

    /**
     * Appends the criterion (sequence one past the list's last) when $itemId is
     * null; otherwise replaces the stored criterion's values when it still matches
     * $revision. The sequence of an existing criterion is not changed.
     *
     * @throws \InvalidArgumentException when the rule or criterion is missing, the criterion changed since $revision, or the list is full
     */
    public function save(int $actorId, RuleCriteriaKind $kind, RuleSummary $rule, ?int $itemId, RuleCriterionChange $change, ?string $revision): int;

    /**
     * Swaps the criterion with its neighbour ($offset -1 is up, 1 is down) when the list
     * still matches $order, then numbers the list from 1 in its new order.
     *
     * @throws \InvalidArgumentException when the list changed since $order, the criterion is missing or has no neighbour that way
     */
    public function move(int $actorId, RuleCriteriaKind $kind, int $ruleId, int $itemId, int $offset, string $order): void;

    /** @throws \InvalidArgumentException when the criterion is missing or changed since $revision */
    public function delete(int $actorId, RuleCriteriaKind $kind, int $ruleId, int $itemId, string $revision): void;
}
