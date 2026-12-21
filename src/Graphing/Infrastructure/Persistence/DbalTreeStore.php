<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Persistence;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Kadupul\Graphing\Application\Port\TreeAccess;
use Kadupul\Graphing\Application\Port\TreeSaved;
use Kadupul\Graphing\Application\Port\TreeStore;
use Kadupul\Graphing\Application\Query\TreeAccessDenied;
use Kadupul\Graphing\Domain\Tree\GraphTree;
use Kadupul\Graphing\Domain\Tree\TreeBulkOperation;
use Kadupul\Graphing\Domain\Tree\TreeRevision;
use Kadupul\Graphing\Domain\Tree\TreeSorting;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Infrastructure\Persistence\AuditedPrimaryWrite;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The tree.php writes on graph_tree: save, lock, the bulk actions and the
 * list order. Branch sorting stays with the legacy code; see TreeBranchSorter.
 */
#[AsAlias(TreeStore::class)]
final readonly class DbalTreeStore implements TreeStore
{
    // Every table a write changes or locks, with the permission tables the actor recheck reads.
    private const array WRITE_TABLES = [
        'graph_tree',
        'graph_tree_items',
        'settings',
        'settings_tree',
        'settings_user',
        'settings_user_group',
        'automation_tree_rules',
        'reports_items',
        'user_auth',
        'user_auth_perms',
        'user_auth_realm',
        'user_auth_group',
        'user_auth_group_perms',
        'user_auth_group_realm',
        'user_auth_group_members',
    ];
    private const string SELECT = 'SELECT t.id, t.name, t.enabled, t.locked, t.locked_date, t.sort_type, t.sequence, t.user_id, t.modified_by, u.username
        FROM graph_tree t LEFT JOIN user_auth u ON u.id = t.modified_by';
    private const string STALE = 'The tree changed since you opened this form. Reload before saving.';
    private const string ORDER_STALE = 'The tree order changed since you opened this page. Reload before moving.';
    private const string NOT_FOUND = 'Tree not found.';
    private const int USER_ADMIN_REALM = 1;

    private AuditedPrimaryWrite $writes;

    public function __construct(
        #[Autowire(service: 'doctrine.dbal.web_connection')]
        private Connection $database,
        private TreeAccess $access,
        AuditTrail $audit,
        LegacyConfiguration $configuration,
    ) {
        $this->writes = new AuditedPrimaryWrite($database, $audit, $configuration, $access->assertCurrent(...), self::WRITE_TABLES, 'Tree', 'Trees', 'graphing.tree', 'graph_tree');
    }

    #[\Override]
    public function find(int $id): ?GraphTree
    {
        $row = $this->database->fetchAssociative(self::SELECT . ' WHERE t.id = ?', [$id]);
        return $row === false ? null : self::tree($row);
    }

    #[\Override]
    public function findMany(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $trees = [];
        foreach ($this->database->fetchAllAssociative(self::SELECT . ' WHERE t.id IN (?) ORDER BY t.id', [$ids], [ArrayParameterType::INTEGER]) as $row) {
            $tree = self::tree($row);
            $trees[$tree->id] = $tree;
        }
        return $trees;
    }

    #[\Override]
    public function canManage(int $actorId, GraphTree $tree): bool
    {
        return $this->manages($actorId, $tree->ownerId, '');
    }

    #[\Override]
    public function save(int $actorId, ?int $id, string $name, int $sortType, bool $published, ?string $revision): TreeSaved
    {
        GraphTree::validateName($name);
        $sorting = TreeSorting::tryFrom($sortType);
        if ($sorting === null || !in_array($sorting, TreeSorting::forTree(), true)) {
            throw new \InvalidArgumentException('Choose a sorting type.');
        }
        return $this->writes->run($actorId, $id === null ? 'create' : 'edit', $id === null ? 'graph_tree' : (string) $id, function () use ($actorId, $id, $name, $sorting, $published, $revision): TreeSaved {
            $now = self::now();
            if ($id === null) {
                $last = $this->database->fetchOne('SELECT MAX(sequence) FROM graph_tree' . $this->forUpdate());
                // A new tree is not published until someone publishes it, as the legacy form saved it. The column is
                // char(2): legacy wrote 'off', which only a non-strict session truncated; readers test for 'on'.
                $inserted = $this->database->insert('graph_tree', [
                    'name' => $name,
                    'sort_type' => $sorting->value,
                    'enabled' => '',
                    'locked' => 0,
                    'sequence' => self::integer($last) + 1,
                    'user_id' => $actorId,
                    'modified_by' => $actorId,
                    'last_modified' => $now,
                ]);
                // A driver can report a stale ID for an insert that wrote nothing, so the row count must confirm it too.
                $created = (int) $this->database->lastInsertId();
                if ((int) $inserted !== 1 || $created < 1) {
                    throw new \RuntimeException('Tree creation was not confirmed.');
                }
                $this->touch(['time_last_change_tree']);
                return new TreeSaved($created, $sorting !== TreeSorting::Manual);
            }
            $tree = $this->lockManagedRow($id, $actorId);
            if ($revision === null || !hash_equals($tree->revision, $revision)) {
                throw new \InvalidArgumentException(self::STALE);
            }
            if (!$tree->lockedBy($actorId)) {
                throw new \InvalidArgumentException('Lock the tree with Edit Tree before changing it.');
            }
            $this->database->update('graph_tree', [
                'name' => $name,
                'sort_type' => $sorting->value,
                'enabled' => $published ? 'on' : '',
                'last_modified' => $now,
                'modified_by' => $actorId,
            ], ['id' => $id]);
            // Legacy sorted only when the type changed, in the same request. The sort now runs after the
            // commit, so every save of a sorted tree sorts again; saving retries a sort that failed.
            return new TreeSaved($id, $sorting !== TreeSorting::Manual);
        });
    }

    #[\Override]
    public function lock(int $actorId, int $id): void
    {
        $this->writes->run($actorId, 'lock', (string) $id, function () use ($actorId, $id): void {
            $tree = $this->lockManagedRow($id, $actorId);
            if ($tree->locked && $tree->modifiedBy !== $actorId) {
                throw new \InvalidArgumentException('Another user has locked this tree. Unlock it before editing.');
            }
            $now = self::now();
            $this->database->update('graph_tree', ['locked' => 1, 'locked_date' => $now, 'last_modified' => $now, 'modified_by' => $actorId], ['id' => $id]);
        });
    }

    #[\Override]
    public function unlock(int $actorId, int $id): void
    {
        $this->writes->run($actorId, 'unlock', (string) $id, function () use ($actorId, $id): void {
            $this->lockManagedRow($id, $actorId);
            $this->database->update('graph_tree', ['locked' => 0, 'last_modified' => self::now(), 'modified_by' => $actorId], ['id' => $id]);
        });
    }

    #[\Override]
    public function apply(int $actorId, TreeBulkOperation $operation, array $ids, array $revisions): void
    {
        AuditedPrimaryWrite::assertSelection($ids, $revisions, self::MAX_SELECTION, 65535, 'Invalid tree selection.', self::STALE);
        $this->writes->run($actorId, $operation->value, implode(',', $ids), function () use ($actorId, $operation, $ids, $revisions): void {
            foreach ($ids as $id) {
                $tree = $this->lockManagedRow($id, $actorId);
                if (!hash_equals($tree->revision, $revisions[$id])) {
                    throw new \InvalidArgumentException(self::STALE);
                }
            }
            $stamp = ['last_modified' => self::now(), 'modified_by' => $actorId];
            $changed = match ($operation) {
                TreeBulkOperation::Delete => $this->delete($ids),
                TreeBulkOperation::Publish => $this->updateAll($ids, ['enabled' => 'on'] + $stamp),
                TreeBulkOperation::Unpublish => $this->updateAll($ids, ['enabled' => ''] + $stamp),
                TreeBulkOperation::Unlock => $this->updateAll($ids, ['locked' => 0] + $stamp),
            };
            if ($changed !== count($ids)) {
                throw new \RuntimeException('Tree ' . $operation->value . ' was not confirmed.');
            }
            if ($operation->changesTrees()) {
                $this->touch(['time_last_change_tree', 'time_last_change_branch']);
            }
        });
    }

    #[\Override]
    public function move(int $actorId, int $id, int $offset, int $sequence): void
    {
        if (!in_array($offset, [-1, 1], true)) {
            throw new \InvalidArgumentException('Invalid tree order.');
        }
        $this->writes->run($actorId, 'move', (string) $id, function () use ($actorId, $id, $offset, $sequence): void {
            $this->lockRow($id, $actorId);
            $rows = $this->database->fetchAllAssociative('SELECT id, sequence FROM graph_tree ORDER BY sequence, id' . $this->forUpdate());
            $ids = array_map(static fn(array $row): int => self::integer($row['id']), $rows);
            $position = array_search($id, $ids, true);
            if (!is_int($position) || self::integer($rows[$position]['sequence']) !== $sequence) {
                throw new \InvalidArgumentException(self::ORDER_STALE);
            }
            if (!isset($ids[$position + $offset])) {
                throw new \InvalidArgumentException('Invalid tree order.');
            }
            [$ids[$position], $ids[$position + $offset]] = [$ids[$position + $offset], $ids[$position]];
            $ids = array_values($ids);
            // Legacy repaired zero and duplicate sequences before swapping; renumbering densely does both.
            $this->renumber($rows, $ids);
        });
    }

    #[\Override]
    public function sortByName(int $actorId, bool $descending): void
    {
        $this->writes->run($actorId, $descending ? 'sort-desc' : 'sort-asc', 'graph_tree', function () use ($descending): void {
            // The column's collation orders the names, as legacy's ORDER BY name did; the ID settles ties.
            $rows = $this->database->fetchAllAssociative('SELECT id, sequence FROM graph_tree ORDER BY name ' . ($descending ? 'DESC' : 'ASC') . ', id' . $this->forUpdate());
            $this->renumber($rows, array_map(static fn(array $row): int => self::integer($row['id']), $rows));
        });
    }

    /**
     * @param list<array<string, mixed>> $rows id and current sequence
     * @param list<int> $ids the new order
     */
    private function renumber(array $rows, array $ids): void
    {
        $current = [];
        foreach ($rows as $row) {
            $current[self::integer($row['id'])] = self::integer($row['sequence']);
        }
        foreach ($ids as $index => $treeId) {
            if ($current[$treeId] !== $index + 1) {
                $this->database->update('graph_tree', ['sequence' => $index + 1], ['id' => $treeId]);
            }
        }
    }

    /** @param non-empty-list<int> $ids */
    private function delete(array $ids): int
    {
        $this->database->executeStatement(
            'DELETE FROM settings_tree WHERE graph_tree_item_id IN (SELECT id FROM graph_tree_items WHERE graph_tree_id IN (?))',
            [$ids],
            [ArrayParameterType::INTEGER],
        );
        $this->database->executeStatement('DELETE FROM graph_tree_items WHERE graph_tree_id IN (?)', [$ids], [ArrayParameterType::INTEGER]);
        $this->database->executeStatement('DELETE FROM user_auth_perms WHERE type = 2 AND item_id IN (?)', [$ids], [ArrayParameterType::INTEGER]);
        $this->database->executeStatement('DELETE FROM user_auth_group_perms WHERE type = 2 AND item_id IN (?)', [$ids], [ArrayParameterType::INTEGER]);
        $stringIds = array_map('strval', $ids);
        $this->database->executeStatement("DELETE FROM settings_user WHERE name = 'default_tree_id' AND value IN (?)", [$stringIds], [ArrayParameterType::STRING]);
        $this->database->executeStatement("DELETE FROM settings_user_group WHERE name = 'default_tree_id' AND value IN (?)", [$stringIds], [ArrayParameterType::STRING]);
        $this->database->executeStatement("UPDATE automation_tree_rules SET tree_id = 0, tree_item_id = 0, enabled = '' WHERE tree_id IN (?)", [$ids], [ArrayParameterType::INTEGER]);
        $this->database->executeStatement('UPDATE reports_items SET tree_id = 0, branch_id = 0 WHERE tree_id IN (?)', [$ids], [ArrayParameterType::INTEGER]);
        return (int) $this->database->executeStatement('DELETE FROM graph_tree WHERE id IN (?)', [$ids], [ArrayParameterType::INTEGER]);
    }

    /**
     * @param non-empty-list<int> $ids
     * @param array<string, int|string> $values
     */
    private function updateAll(array $ids, array $values): int
    {
        // MySQL counts only rows whose values changed, so count the rows the statement reached instead.
        foreach ($ids as $id) {
            $this->database->update('graph_tree', $values, ['id' => $id]);
        }
        return self::integer($this->database->fetchOne('SELECT COUNT(*) FROM graph_tree WHERE id IN (?)', [$ids], [ArrayParameterType::INTEGER]));
    }

    /** Lock the row and require the actor's tree permission before anything changes, as is_tree_allowed() would. */
    private function lockRow(int $id, int $actorId): GraphTree
    {
        // Permission first, as is_tree_allowed() answers for any ID, so a refusal does not reveal whether the tree exists.
        if (!$this->access->allowsTree($actorId, $id)) {
            throw new TreeAccessDenied(false);
        }
        $row = $this->database->fetchAssociative(self::SELECT . ' WHERE t.id = ?' . $this->forUpdate(), [$id]);
        if ($row === false) {
            throw new \InvalidArgumentException(self::NOT_FOUND);
        }
        return self::tree($row);
    }

    /**
     * Every change to one tree's settings, lock or publication: the row lock, the account's tree
     * permissions, then the owner or direct User Management rule, before anything is written.
     */
    private function lockManagedRow(int $id, int $actorId): GraphTree
    {
        $tree = $this->lockRow($id, $actorId);
        $this->assertManages($actorId, $tree);
        return $tree;
    }

    private function assertManages(int $actorId, GraphTree $tree): void
    {
        $lock = $this->database->getDatabasePlatform() instanceof AbstractMySQLPlatform ? ' LOCK IN SHARE MODE' : '';
        if (!$this->manages($actorId, $tree->ownerId, $lock)) {
            throw new TreeAccessDenied(false);
        }
    }

    /** cacti_authorize_resource() for graph_tree: the owner, or a direct User Management grant; a group grant does not bypass ownership. */
    private function manages(int $actorId, int $ownerId, string $lock): bool
    {
        if ($actorId < 1) {
            return false;
        }
        return $actorId === $ownerId
            || $this->database->fetchOne('SELECT realm_id FROM user_auth_realm WHERE user_id = ? AND realm_id = ?' . $lock, [$actorId, self::USER_ADMIN_REALM]) !== false;
    }

    /**
     * The stamps graph view compares with its cached trees. set_config_option()
     * replaced the row; delete and insert do the same on every supported engine.
     *
     * @param list<string> $names
     */
    private function touch(array $names): void
    {
        $now = (string) time();
        foreach ($names as $name) {
            $this->database->executeStatement('DELETE FROM settings WHERE name = ?', [$name]);
            $this->database->insert('settings', ['name' => $name, 'value' => $now]);
        }
    }

    /** @param array<string, mixed> $row */
    private static function tree(array $row): GraphTree
    {
        return new GraphTree(
            self::integer($row['id']),
            self::text($row['name']),
            $row['enabled'] === 'on',
            self::integer($row['locked']) === 1,
            self::text($row['locked_date']),
            self::integer($row['sort_type']),
            self::integer($row['sequence']),
            self::integer($row['user_id']),
            self::integer($row['modified_by']),
            $row['username'] === null ? null : self::text($row['username']),
            TreeRevision::of($row),
        );
    }

    private static function integer(mixed $value): int
    {
        return is_int($value) || is_string($value) ? (int) $value : 0;
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    private static function now(): string
    {
        return date('Y-m-d H:i:s');
    }

    private function forUpdate(): string
    {
        return $this->database->getDatabasePlatform() instanceof AbstractMySQLPlatform ? ' FOR UPDATE' : '';
    }
}
