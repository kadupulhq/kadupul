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
use Kadupul\Automation\Application\Port\TreeRuleStore;
use Kadupul\Automation\Domain\TreeRule;
use Kadupul\Automation\Domain\TreeRuleChange;
use Kadupul\Automation\Domain\TreeRuleRejected;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * automation_tree_rules. lib/api_automation.php reads enabled rules when it
 * adds devices or graphs to trees, placing them under tree_item_id of tree_id.
 * A rule's Tree Creation Criteria are its automation_tree_rule_items, and its
 * Object Selection Criteria are the automation_match_rule_items of rule_type 3;
 * graph rules keep theirs in the same table under rule_type 1. A bulk action
 * locks its rules in ID order.
 */
#[AsAlias(TreeRuleStore::class)]
final readonly class DbalTreeRuleStore implements TreeRuleStore
{
    /** AUTOMATION_RULE_TYPE_TREE_MATCH; graph rules keep their match items in the same table. */
    private const int TREE_MATCH = 3;
    /** Criteria on graph and graph template columns, which Device leaves cannot evaluate. */
    private const string GRAPH_FIELD = "(field LIKE 'gtg.%' OR field LIKE 'gt.%')";

    private DbalAutomationRuleRows $rows;

    public function __construct(
        #[Autowire(service: 'doctrine.dbal.web_connection')]
        private Connection $database,
        AutomationTemplateAccess $access,
        AuditTrail $audit,
        LegacyConfiguration $configuration,
    ) {
        $this->rows = DbalAutomationRuleRows::create(AutomationRuleKind::Tree, $database, $access, $audit, $configuration, ['graph_tree', 'graph_tree_items']);
    }

    public function choices(): array
    {
        $trees = [];
        foreach ($this->database->fetchAllAssociative('SELECT id, name FROM graph_tree ORDER BY name, id') as $row) {
            $trees[self::int($row['id'])] = self::text($row['name']);
        }
        // The headers grow_dropdown_tree() offered: items without a device, graph or site, in tree order.
        $children = [];
        foreach ($this->database->fetchAllAssociative(
            "SELECT id, graph_tree_id, parent, title FROM graph_tree_items WHERE host_id = 0 AND local_graph_id = 0 AND site_id = 0 AND COALESCE(title, '') != '' ORDER BY graph_tree_id, parent, position, id"
        ) as $row) {
            $children[self::int($row['graph_tree_id'])][self::int($row['parent'])][] = ['id' => self::int($row['id']), 'title' => self::text($row['title'])];
        }
        $headers = [];
        foreach (array_keys($trees) as $tree) {
            $pending = array_map(static fn(array $item): array => $item + ['depth' => 1], array_reverse($children[$tree][0] ?? []));
            while ($pending !== []) {
                $item = array_pop($pending);
                if (isset($headers[$item['id']])) {
                    continue; // A parent cycle in damaged data must not loop.
                }
                $headers[$item['id']] = ['tree' => $tree, 'title' => $item['title'], 'depth' => $item['depth']];
                foreach (array_reverse($children[$tree][$item['id']] ?? []) as $child) {
                    $pending[] = $child + ['depth' => $item['depth'] + 1];
                }
            }
        }
        return ['trees' => $trees, 'headers' => $headers];
    }

    public function find(int $id): ?TreeRule
    {
        $row = $this->rows->find($id);
        if ($row === false) {
            return null;
        }
        return self::rule($row);
    }

    public function findRules(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $rules = [];
        foreach ($this->rows->findAll($ids) as $row) {
            $rules[self::int($row['id'])] = self::rule($row);
        }
        return $rules;
    }

    public function save(int $actorId, ?int $id, TreeRuleChange $change, ?string $revision): int
    {
        return $this->rows->write($actorId, $id === null ? 'create' : 'edit', function () use ($id, $change, $revision): int {
            $this->assertPlacement($change);
            if ($id === null) {
                $this->database->insert('automation_tree_rules', $change->columns());
                return $this->rows->insertedId('Tree rule creation was not confirmed.');
            }
            $row = $this->rows->lockForEdit($id, $revision);
            if ($change->leafType === TreeRuleChange::LEAF_DEVICE && self::int($row['leaf_type']) !== TreeRuleChange::LEAF_DEVICE) {
                $this->removeGraphCriteria($id, $change->removeGraphCriteria);
            }
            $this->database->update('automation_tree_rules', $change->columns(), ['id' => $id]);
            return $id;
        });
    }

    public function deleteRules(int $actorId, array $ids, array $revisions): void
    {
        $this->rows->deleteRules($actorId, $ids, $revisions);
    }

    public function duplicateRules(int $actorId, array $ids, array $revisions, string $nameFormat): void
    {
        $this->rows->assertSelection($ids, $revisions);
        // Refuse a malformed format before the transaction; the names it produces are checked under the lock.
        TreeRule::copyName($nameFormat, 'x');
        $this->rows->duplicateRules($actorId, $ids, $revisions, function (array $row) use ($nameFormat): void {
            $this->database->insert('automation_tree_rules', [
                'name' => TreeRule::copyName($nameFormat, self::text($row['name'])),
                'tree_id' => self::int($row['tree_id']),
                'tree_item_id' => self::int($row['tree_item_id']),
                'leaf_type' => self::int($row['leaf_type']),
                'host_grouping_type' => self::int($row['host_grouping_type']),
                // As on the legacy page, no copy takes action before it is reviewed.
                'enabled' => '',
            ]);
        });
    }

    public function setEnabled(int $actorId, array $ids, array $revisions, bool $enabled): void
    {
        $this->rows->setEnabled($actorId, $ids, $revisions, $enabled);
    }

    /** @param array<string, mixed> $row */
    private static function rule(array $row): TreeRule
    {
        return new TreeRule(
            self::int($row['id']),
            self::text($row['name']),
            self::int($row['tree_id']),
            self::int($row['tree_item_id']),
            self::int($row['leaf_type']),
            self::int($row['host_grouping_type']),
            self::text($row['enabled']) === 'on',
            TreeRule::revisionOf($row)
        );
    }

    /**
     * Device leaves cannot evaluate graph columns, so legacy removed those
     * criteria on the change. Match items are limited to this tree rule's
     * own type: a graph rule with the same ID keeps its criteria.
     */
    private function removeGraphCriteria(int $id, bool $confirmed): void
    {
        $lock = $this->lock(' FOR UPDATE');
        $actions = $this->database->fetchFirstColumn('SELECT id FROM automation_tree_rule_items WHERE rule_id = ? AND ' . self::GRAPH_FIELD . $lock, [$id]);
        $matches = $this->database->fetchFirstColumn(
            'SELECT id FROM automation_match_rule_items WHERE rule_id = ? AND rule_type = ? AND ' . self::GRAPH_FIELD . $lock,
            [$id, self::TREE_MATCH]
        );
        $count = count($actions) + count($matches);
        if ($count === 0) {
            return;
        }
        if (!$confirmed) {
            throw new TreeRuleRejected(
                'Device leaves cannot use graph-based criteria. Confirm the removal of %count% criteria to save.',
                ['%count%' => (string) $count],
                'remove_graph_criteria'
            );
        }
        $this->database->executeStatement('DELETE FROM automation_tree_rule_items WHERE rule_id = ? AND ' . self::GRAPH_FIELD, [$id]);
        $this->database->executeStatement('DELETE FROM automation_match_rule_items WHERE rule_id = ? AND rule_type = ? AND ' . self::GRAPH_FIELD, [$id, self::TREE_MATCH]);
    }

    /** Shared locks keep the tree and its header from being deleted before commit. */
    private function assertPlacement(TreeRuleChange $change): void
    {
        $lock = $this->lock(' LOCK IN SHARE MODE');
        if ($this->database->fetchOne('SELECT id FROM graph_tree WHERE id = ?' . $lock, [$change->treeId]) === false) {
            throw new TreeRuleRejected('Choose an existing Tree.', [], 'tree_id');
        }
        if ($change->treeItemId !== 0 && $this->database->fetchOne(
            "SELECT id FROM graph_tree_items WHERE id = ? AND graph_tree_id = ? AND host_id = 0 AND local_graph_id = 0 AND site_id = 0 AND COALESCE(title, '') != ''" . $lock,
            [$change->treeItemId, $change->treeId]
        ) === false) {
            throw new TreeRuleRejected('Choose a header of the selected Tree.', [], 'tree_item_id');
        }
    }

    private function lock(string $clause): string
    {
        return $this->database->getDatabasePlatform() instanceof AbstractMySQLPlatform ? $clause : '';
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    /** NULL columns read as empty text, as the legacy form showed them. */
    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : (is_int($value) || is_float($value) ? (string) $value : '');
    }
}
