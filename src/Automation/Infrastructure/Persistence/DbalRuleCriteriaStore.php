<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Automation\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Kadupul\Automation\Application\Port\AutomationTemplateAccess;
use Kadupul\Automation\Application\Port\RuleCriteriaStore;
use Kadupul\Automation\Domain\RuleCriteria;
use Kadupul\Automation\Domain\RuleCriteriaKind;
use Kadupul\Automation\Domain\RuleCriterion;
use Kadupul\Automation\Domain\RuleCriterionChange;
use Kadupul\Automation\Domain\RuleSummary;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Infrastructure\Persistence\AuditedPrimaryWrite;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * automation_match_rule_items, automation_graph_rule_items and
 * automation_tree_rule_items. lib/api_automation.php evaluates these lists in
 * sequence order when it previews a rule and when the poller creates graphs and
 * trees. Every write locks its rule's row first, so concurrent edits, appends,
 * moves and removals of one rule's criteria are serialized, and every query is
 * scoped to the rule and, for the shared match table, its rule type.
 */
#[AsAlias(RuleCriteriaStore::class)]
final readonly class DbalRuleCriteriaStore implements RuleCriteriaStore
{
    // Every table a write changes or locks, with the permission tables the actor recheck reads.
    private const array WRITE_TABLES = ['automation_graph_rules', 'automation_tree_rules', 'automation_graph_rule_items', 'automation_match_rule_items', 'automation_tree_rule_items',
        'user_auth', 'user_auth_realm', 'user_auth_group', 'user_auth_group_realm', 'user_auth_group_members', 'settings'];
    private const string STALE = 'The criterion changed since you opened this form. Reload before saving.';
    private const string ORDER_STALE = 'The order of the criteria changed since you opened this page. Reload before moving.';

    private AuditedPrimaryWrite $writes;

    public function __construct(
        #[Autowire(service: 'doctrine.dbal.web_connection')]
        private Connection $database,
        AutomationTemplateAccess $access,
        AuditTrail $audit,
        LegacyConfiguration $configuration,
    ) {
        // Graph and Tree Rules share the automation realm, so the Device Rules recheck applies unchanged.
        $this->writes = new AuditedPrimaryWrite($database, $audit, $configuration, $access->assertCurrent(...), self::WRITE_TABLES, 'Rule criteria', 'Rule criteria', 'automation.rule_criteria', 'automation_rule_criterion');
    }

    public function rule(RuleCriteriaKind $kind, int $ruleId): ?RuleSummary
    {
        $row = $this->database->fetchAssociative('SELECT id, name' . ($kind->isGraphRule() ? ', snmp_query_id' : ', leaf_type') . ' FROM ' . $kind->ruleTable() . ' WHERE id = ?', [$ruleId]);
        if ($row === false) {
            return null;
        }
        return new RuleSummary(self::int($row['id']), self::text($row['name']), $kind->isGraphRule() ? null : self::int($row['leaf_type']), $kind->isGraphRule() ? self::int($row['snmp_query_id']) : 0);
    }

    public function criteria(RuleCriteriaKind $kind, int $ruleId): RuleCriteria
    {
        $rows = $this->database->fetchAllAssociative($this->select($kind) . ' WHERE rule_id = ?' . $this->scope($kind) . ' ORDER BY sequence, id', [$ruleId]);
        return new RuleCriteria(array_map(fn(array $row): RuleCriterion => $this->criterion($kind, $row), $rows), RuleCriterion::orderOf($rows));
    }

    public function find(RuleCriteriaKind $kind, int $ruleId, int $itemId): ?RuleCriterion
    {
        $row = $this->database->fetchAssociative($this->select($kind) . ' WHERE id = ? AND rule_id = ?' . $this->scope($kind), [$itemId, $ruleId]);
        return $row === false ? null : $this->criterion($kind, $row);
    }

    public function save(int $actorId, RuleCriteriaKind $kind, RuleSummary $rule, ?int $itemId, RuleCriterionChange $change, ?string $revision): int
    {
        $ruleId = $rule->id;
        if ($change->kind !== $kind) {
            throw new \LogicException('The criterion was validated for another kind of criteria.');
        }
        return $this->writes->run($actorId, $itemId === null ? 'create' : 'edit', $this->target($kind, $ruleId, $itemId), function () use ($kind, $ruleId, $rule, $itemId, $change, $revision): int {
            $change->requireField();
            $this->lockRule($kind, $ruleId, $rule);
            if ($itemId === null) {
                $sequence = self::int($this->database->fetchOne('SELECT COALESCE(MAX(sequence), 0) FROM ' . $kind->itemTable() . ' WHERE rule_id = ?' . $this->scope($kind), [$ruleId])) + 1;
                if ($sequence > RuleCriterionChange::SEQUENCE_MAX) {
                    throw new \InvalidArgumentException('The list has no room for another criterion.');
                }
                $this->database->insert($kind->itemTable(), ['rule_id' => $ruleId] + $this->typeColumn($kind) + ['sequence' => $sequence] + $change->columns());
                $created = (int) $this->database->lastInsertId();
                if ($created < 1) {
                    throw new \RuntimeException('Criterion creation was not confirmed.');
                }
                return $created;
            }
            $this->lockItem($kind, $ruleId, $itemId, $revision ?? '');
            $this->database->update($kind->itemTable(), $change->columns(), ['id' => $itemId, 'rule_id' => $ruleId] + $this->typeColumn($kind));
            return $itemId;
        });
    }

    public function move(int $actorId, RuleCriteriaKind $kind, int $ruleId, int $itemId, int $offset, string $order): void
    {
        if (!in_array($offset, [-1, 1], true)) {
            throw new \InvalidArgumentException('Invalid criteria order.');
        }
        $this->writes->run($actorId, 'move', $this->target($kind, $ruleId, $itemId), function () use ($kind, $ruleId, $itemId, $offset, $order): void {
            $this->lockRule($kind, $ruleId);
            $rows = $this->database->fetchAllAssociative('SELECT id, sequence FROM ' . $kind->itemTable() . ' WHERE rule_id = ?' . $this->scope($kind) . ' ORDER BY sequence, id' . $this->forUpdate(), [$ruleId]);
            if (!hash_equals(RuleCriterion::orderOf($rows), $order)) {
                throw new \InvalidArgumentException(self::ORDER_STALE);
            }
            $ids = array_map(static fn(array $row): int => self::int($row['id']), $rows);
            $current = array_combine($ids, array_map(static fn(array $row): int => self::int($row['sequence']), $rows));
            $position = array_search($itemId, $ids, true);
            if (!is_int($position)) {
                throw new \InvalidArgumentException('Criterion not found.');
            }
            if (!isset($ids[$position + $offset])) {
                throw new \InvalidArgumentException('Invalid criteria order.');
            }
            [$ids[$position], $ids[$position + $offset]] = [$ids[$position + $offset], $ids[$position]];
            // Number the list densely in its new order. Legacy swapped two sequence numbers, which
            // moved nothing when the two shared a number; here ties are settled by ID, as listed.
            foreach ($ids as $index => $id) {
                if ($current[$id] !== $index + 1) {
                    $this->database->update($kind->itemTable(), ['sequence' => $index + 1], ['id' => $id, 'rule_id' => $ruleId] + $this->typeColumn($kind));
                }
            }
        });
    }

    public function delete(int $actorId, RuleCriteriaKind $kind, int $ruleId, int $itemId, string $revision): void
    {
        $this->writes->run($actorId, 'delete', $this->target($kind, $ruleId, $itemId), function () use ($kind, $ruleId, $itemId, $revision): void {
            $this->lockRule($kind, $ruleId);
            $this->lockItem($kind, $ruleId, $itemId, $revision);
            if ($this->database->delete($kind->itemTable(), ['id' => $itemId, 'rule_id' => $ruleId] + $this->typeColumn($kind)) !== 1) {
                throw new \RuntimeException('Criterion deletion was not confirmed.');
            }
        });
    }

    private function lockRule(RuleCriteriaKind $kind, int $ruleId, ?RuleSummary $rule = null): void
    {
        // The available fields depend on the query or the tree's leaf type.
        // Recheck the value that produced the form under the parent lock.
        $column = $kind->isGraphRule() ? 'snmp_query_id' : 'leaf_type';
        $value = $this->database->fetchOne('SELECT ' . $column . ' FROM ' . $kind->ruleTable() . ' WHERE id = ?' . $this->forUpdate(), [$ruleId]);
        if ($value === false) {
            throw new \InvalidArgumentException('Rule not found.');
        }
        if ($rule !== null && self::int($value) !== ($kind->isGraphRule() ? $rule->queryId : $rule->leafType)) {
            throw new \InvalidArgumentException(self::STALE);
        }
    }

    private function lockItem(RuleCriteriaKind $kind, int $ruleId, int $itemId, string $revision): void
    {
        $row = $this->database->fetchAssociative($this->select($kind) . ' WHERE id = ? AND rule_id = ?' . $this->scope($kind) . $this->forUpdate(), [$itemId, $ruleId]);
        if ($row === false) {
            throw new \InvalidArgumentException('Criterion not found.');
        }
        if (!hash_equals(RuleCriterion::revisionOf($kind, $row), $revision)) {
            throw new \InvalidArgumentException(self::STALE);
        }
    }

    private function select(RuleCriteriaKind $kind): string
    {
        return 'SELECT id, rule_id, sequence, ' . implode(', ', $kind->valueColumns()) . ' FROM ' . $kind->itemTable();
    }

    /** The condition that keeps a graph rule's match items apart from a tree rule's. */
    private function scope(RuleCriteriaKind $kind): string
    {
        return $kind->matchType() === null ? '' : ' AND rule_type = ' . $kind->matchType();
    }

    /** @return array<string, int> */
    private function typeColumn(RuleCriteriaKind $kind): array
    {
        return $kind->matchType() === null ? [] : ['rule_type' => $kind->matchType()];
    }

    /** The audit target: the kind, the rule and, for a write to one criterion, the criterion. */
    private function target(RuleCriteriaKind $kind, int $ruleId, ?int $itemId): string
    {
        return $kind->value . ':' . $ruleId . ($itemId === null ? '' : ':' . $itemId);
    }

    /** @param array<string, mixed> $row */
    private function criterion(RuleCriteriaKind $kind, array $row): RuleCriterion
    {
        $values = [];
        foreach ($kind->valueColumns() as $column) {
            $values[$column] = self::text($row[$column] ?? '');
        }
        return new RuleCriterion(self::int($row['id']), self::int($row['rule_id']), self::int($row['sequence']), $values, RuleCriterion::revisionOf($kind, $row));
    }

    private static function int(mixed $value): int
    {
        if (!is_numeric($value)) {
            throw new \UnexpectedValueException('The automation rule tables returned an unexpected row.');
        }
        return (int) $value;
    }

    /** NULL columns read as empty text, as the legacy lists showed them. */
    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : (is_int($value) || is_float($value) ? (string) $value : '');
    }

    private function forUpdate(): string
    {
        return $this->database->getDatabasePlatform() instanceof AbstractMySQLPlatform ? ' FOR UPDATE' : '';
    }
}
