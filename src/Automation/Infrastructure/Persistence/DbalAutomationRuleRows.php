<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Automation\Infrastructure\Persistence;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Kadupul\Automation\Application\Port\AutomationTemplateAccess;
use Kadupul\Automation\Domain\GraphRule;
use Kadupul\Automation\Domain\TreeRule;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Infrastructure\Persistence\AuditedPrimaryWrite;

/**
 * What Graph Rules and Tree Rules do alike on their own tables: the audited
 * write, the lookups, and the bulk delete, duplicate, enable and disable. A
 * bulk action locks its rules in ID order.
 */
final readonly class DbalAutomationRuleRows
{
    // Every criteria column except the item's own ID and its rule.
    private const array GRAPH_ITEM_COLUMNS = ['sequence', 'operation', 'field', 'operator', 'pattern'];
    private const array TREE_ITEM_COLUMNS = ['sequence', 'field', 'sort_type', 'propagate_changes', 'search_pattern', 'replace_pattern'];
    private const array MATCH_ITEM_COLUMNS = ['rule_type', 'sequence', 'operation', 'field', 'operator', 'pattern'];

    /** Both rule ID columns are unsigned mediumint. */
    private const int MAX_ID = 16777215;
    /** GraphRuleStore::MAX_SELECTION and TreeRuleStore::MAX_SELECTION. */
    private const int MAX_SELECTION = 100;

    private function __construct(private Connection $database, private AutomationRuleKind $kind, private AuditedPrimaryWrite $writes) {}

    /**
     * Both kinds share the automation realm, so the Device Rules recheck applies unchanged.
     *
     * @param list<string> $references the tables a save of this kind also locks
     */
    public static function create(AutomationRuleKind $kind, Connection $database, AutomationTemplateAccess $access, AuditTrail $audit, LegacyConfiguration $configuration, array $references): self
    {
        // Every table a write changes or locks, with the permission tables the actor recheck reads.
        $tables = [$kind->value . 's', $kind->value . '_items', 'automation_match_rule_items', ...$references,
            'user_auth', 'user_auth_realm', 'user_auth_group', 'user_auth_group_realm', 'user_auth_group_members', 'settings'];

        return new self($database, $kind, new AuditedPrimaryWrite($database, $audit, $configuration, $access->assertCurrent(...), $tables, $kind->label(), $kind->plural(), $kind->auditAction(), $kind->value));
    }

    /**
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public function write(int $actorId, string $action, callable $operation): mixed
    {
        return $this->writes->run($actorId, $action, $this->kind->value, $operation);
    }

    /**
     * The stored row of a rule being edited, locked and compared with the revision the form showed.
     *
     * @return array<string, mixed>
     */
    public function lockForEdit(int $id, ?string $revision): array
    {
        $row = $this->find($id, true);
        if ($row === false) {
            throw new \InvalidArgumentException($this->kind->notFound());
        }
        if ($revision === null || !hash_equals($this->kind->revisionOf($row), $revision)) {
            throw new \InvalidArgumentException($this->kind->stale());
        }
        return $row;
    }

    /**
     * @param array<mixed> $ids
     * @param array<mixed> $revisions
     */
    public function deleteRules(int $actorId, array $ids, array $revisions): void
    {
        $this->assertSelection($ids, $revisions);
        $this->write($actorId, 'delete', function () use ($ids, $revisions): void {
            $this->lockAll($ids, $revisions);
            $this->delete($ids);
        });
    }

    /**
     * @param array<mixed> $ids
     * @param array<mixed> $revisions
     * @param \Closure(array<string, mixed>): void $insertCopy inserts the copy of one locked rule
     */
    public function duplicateRules(int $actorId, array $ids, array $revisions, \Closure $insertCopy): void
    {
        $this->assertSelection($ids, $revisions);
        $this->write($actorId, 'duplicate', function () use ($ids, $revisions, $insertCopy): void {
            $pairs = [];
            foreach ($this->lockAll($ids, $revisions) as $id => $row) {
                // One insert per copy: the new ID is only reliable for a single-row insert.
                $insertCopy($row);
                array_push($pairs, $id, $this->insertedId($this->kind->label() . ' duplication was not confirmed.'));
            }
            $this->copyCriteria($pairs);
        });
    }

    /**
     * @param array<mixed> $ids
     * @param array<mixed> $revisions
     */
    public function setEnabled(int $actorId, array $ids, array $revisions, bool $enabled): void
    {
        $this->assertSelection($ids, $revisions);
        $this->write($actorId, $enabled ? 'enable' : 'disable', function () use ($ids, $revisions, $enabled): void {
            $this->lockAll($ids, $revisions);
            $this->enable($ids, $enabled);
        });
    }

    /** @return array<string, mixed>|false */
    public function find(int $id, bool $forUpdate = false): array|false
    {
        return $this->database->fetchAssociative(
            'SELECT ' . implode(', ', match ($this->kind) {
                AutomationRuleKind::Graph => GraphRule::COLUMNS,
                AutomationRuleKind::Tree => TreeRule::COLUMNS,
            }) . ' FROM ' . $this->kind->value . 's WHERE id = ?' . ($forUpdate && $this->locks() ? ' FOR UPDATE' : ''),
            [$id]
        );
    }

    /**
     * @param list<int> $ids
     * @return list<array<string, mixed>> in ID order
     */
    public function findAll(array $ids, bool $forUpdate = false): array
    {
        return $this->database->fetchAllAssociative(
            'SELECT ' . implode(', ', match ($this->kind) {
                AutomationRuleKind::Graph => GraphRule::COLUMNS,
                AutomationRuleKind::Tree => TreeRule::COLUMNS,
            }) . ' FROM ' . $this->kind->value . 's WHERE id IN (?) ORDER BY id' . ($forUpdate && $this->locks() ? ' FOR UPDATE' : ''),
            [$ids],
            [ArrayParameterType::INTEGER]
        );
    }

    /**
     * Lock the selected rules in ID order and compare each with the revision the form showed.
     *
     * @param non-empty-list<int> $ids
     * @param array<int, string> $revisions
     * @return array<int, array<string, mixed>> ID => stored row
     */
    private function lockAll(array $ids, array $revisions): array
    {
        $rows = [];
        foreach ($this->findAll($ids, true) as $row) {
            $id = is_numeric($row['id']) ? (int) $row['id'] : 0;
            if (!hash_equals($this->kind->revisionOf($row), $revisions[$id] ?? '')) {
                throw new \InvalidArgumentException($this->kind->stale());
            }
            $rows[$id] = $row;
        }
        if (count($rows) !== count($ids)) {
            throw new \InvalidArgumentException($this->kind->selectionMissing());
        }
        return $rows;
    }

    /** The ID of the row the calling store has just inserted. */
    public function insertedId(string $unconfirmed): int
    {
        $id = (int) $this->database->lastInsertId();
        if ($id < 1) {
            throw new \RuntimeException($unconfirmed);
        }
        return $id;
    }

    /**
     * The legacy bulk delete removed every match item with these rule IDs, the
     * other kind's too (#1533); only this kind's items belong to its rules.
     *
     * @param non-empty-list<int> $ids locked rules
     */
    private function delete(array $ids): void
    {
        $this->database->executeStatement(
            'DELETE FROM automation_match_rule_items WHERE rule_id IN (?) AND rule_type = ?',
            [$ids, $this->kind->matchType()],
            [ArrayParameterType::INTEGER, ParameterType::INTEGER],
        );
        $this->database->executeStatement('DELETE FROM ' . $this->kind->value . '_items WHERE rule_id IN (?)', [$ids], [ArrayParameterType::INTEGER]);
        if ($this->database->executeStatement('DELETE FROM ' . $this->kind->value . 's WHERE id IN (?)', [$ids], [ArrayParameterType::INTEGER]) !== count($ids)) {
            throw new \RuntimeException($this->kind->label() . ' deletion was not confirmed.');
        }
    }

    /**
     * Give each copy the criteria of its source; each kind of criteria is
     * copied for every selected rule by one statement.
     *
     * @param list<int> $pairs source ID, copy ID, source ID, copy ID, ...; never empty, as every selected rule is locked first
     */
    private function copyCriteria(array $pairs): void
    {
        $copies = intdiv(count($pairs), 2);
        $types = array_fill(0, count($pairs), ParameterType::INTEGER);
        $this->database->executeStatement(
            'INSERT INTO automation_match_rule_items (rule_id, ' . implode(', ', self::MATCH_ITEM_COLUMNS) . ')
            SELECT copies.copy, items.' . implode(', items.', self::MATCH_ITEM_COLUMNS) . '
            FROM automation_match_rule_items items
            INNER JOIN (' . implode(' UNION ALL ', array_fill(0, $copies, 'SELECT ? AS source, ? AS copy')) . ') copies ON copies.source = items.rule_id
            WHERE items.rule_type = ?
            ORDER BY items.rule_id, items.sequence, items.id',
            [...$pairs, $this->kind->matchType()],
            [...$types, ParameterType::INTEGER],
        );
        $this->database->executeStatement(
            'INSERT INTO ' . $this->kind->value . '_items (rule_id, ' . implode(', ', match ($this->kind) {
                AutomationRuleKind::Graph => self::GRAPH_ITEM_COLUMNS,
                AutomationRuleKind::Tree => self::TREE_ITEM_COLUMNS,
            }) . ')
            SELECT copies.copy, items.' . implode(', items.', match ($this->kind) {
                AutomationRuleKind::Graph => self::GRAPH_ITEM_COLUMNS,
                AutomationRuleKind::Tree => self::TREE_ITEM_COLUMNS,
            }) . '
            FROM ' . $this->kind->value . '_items items
            INNER JOIN (' . implode(' UNION ALL ', array_fill(0, $copies, 'SELECT ? AS source, ? AS copy')) . ') copies ON copies.source = items.rule_id
            ORDER BY items.rule_id, items.sequence, items.id',
            $pairs,
            $types,
        );
    }

    /**
     * The legacy values: 'on' and the empty string. Every row is locked and
     * present, so a rule that already had the value is not an error.
     *
     * @param non-empty-list<int> $ids locked rules
     */
    private function enable(array $ids, bool $enabled): void
    {
        $this->database->executeStatement(
            'UPDATE ' . $this->kind->value . 's SET enabled = ? WHERE id IN (?)',
            [$enabled ? 'on' : '', $ids],
            [ParameterType::STRING, ArrayParameterType::INTEGER],
        );
    }

    /**
     * @param array<mixed> $ids
     * @param array<mixed> $revisions
     * @phpstan-assert non-empty-list<int> $ids
     * @phpstan-assert array<int, string> $revisions
     */
    public function assertSelection(array $ids, array $revisions): void
    {
        AuditedPrimaryWrite::assertSelection($ids, $revisions, self::MAX_SELECTION, self::MAX_ID, $this->kind->selectionInvalid(), $this->kind->stale());
    }

    /** Row locks exist on MySQL and MariaDB; the SQLite test schema has none. */
    private function locks(): bool
    {
        return $this->database->getDatabasePlatform() instanceof AbstractMySQLPlatform;
    }
}
