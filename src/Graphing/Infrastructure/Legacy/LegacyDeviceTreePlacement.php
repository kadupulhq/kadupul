<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Legacy;

use Closure;
use Kadupul\Graphing\Contract\DeviceTreePlacement;
use Kadupul\IdentityAccess\Contract\ResourceAccess;
use Kadupul\Platform\Contract\DatabaseConnection;
use PDO;

final readonly class LegacyDeviceTreePlacement implements DeviceTreePlacement
{
    public function __construct(private DatabaseConnection $database, private ResourceAccess $access, private ?Closure $treeItemWriter = null) {}
    public function destinations(int $actorId): array
    {
        $db = $this->database->get();
        $result = [];
        $trees = [];
        $own = $this->access->canManageTree($actorId, $actorId);
        $others = $this->access->canManageTree($actorId, 0);
        $treesQuery = $db->query('SELECT id, name, user_id, locked, modified_by FROM graph_tree ORDER BY name, id');
        if ($treesQuery === false) {
            throw new \RuntimeException('Tree destinations unavailable');
        }
        foreach (self::rows($treesQuery) as $tree) {
            if (!((int) self::scalar($tree['user_id'] ?? null) === $actorId ? $own : $others)
                || ((bool) ($tree['locked'] ?? false) && (int) self::scalar($tree['modified_by'] ?? null) !== $actorId)) {
                continue;
            }
            $trees[(int) self::scalar($tree['id'] ?? null)] = self::scalar($tree['name'] ?? null);
        }
        if ($trees === []) {
            return [];
        }
        $branches = [];
        $query = $db->query("SELECT id, title, graph_tree_id FROM graph_tree_items WHERE host_id = 0 AND local_graph_id = 0 AND site_id = 0 AND COALESCE(title, '') != '' ORDER BY graph_tree_id, title, id");
        if ($query === false) {
            throw new \RuntimeException('Tree destinations unavailable');
        }
        foreach (self::rows($query) as $branch) {
            $treeId = (int) self::scalar($branch['graph_tree_id'] ?? null);
            if (isset($trees[$treeId])) {
                $branches[$treeId][] = $branch;
            }
        }
        foreach ($trees as $id => $name) {
            $result[$id . ':0'] = $name . ' (#' . $id . ')';
            foreach ($branches[$id] ?? [] as $branch) {
                $branchId = self::scalar($branch['id'] ?? null);
                $result[$id . ':' . $branchId] = $name . ' / ' . self::scalar($branch['title'] ?? null) . ' (#' . $branchId . ')';
            }
        }
        return $result;
    }
    public function place(int $actorId, array $deviceIds, int $treeId, int $parentId): array
    {
        $db = $this->database->get();
        if (!$db->inTransaction()) {
            throw new \RuntimeException('Tree placement requires a transaction');
        }
        $this->assertDestination($db, $actorId, $treeId, $parentId, true);
        $query = $db->prepare('SELECT id FROM graph_tree_items WHERE graph_tree_id = ? AND parent = ? AND host_id = ? FOR UPDATE');
        foreach ($deviceIds as $deviceId) {
            $query->execute([$treeId, $parentId, $deviceId]);
            if ($query->fetchColumn() === false && !$this->saveTreeItem($treeId, $parentId, $deviceId)) {
                throw new \RuntimeException('Tree placement failed');
            }
            $query->execute([$treeId, $parentId, $deviceId]);
            if ($query->fetchColumn() === false) {
                throw new \RuntimeException('Tree placement could not be confirmed');
            }
        }
        return $this->records($deviceIds, $treeId, $parentId);
    }
    private function saveTreeItem(int $treeId, int $parentId, int $deviceId): bool
    {
        if ($this->treeItemWriter !== null) {
            return (bool) ($this->treeItemWriter)($treeId, $parentId, $deviceId);
        }
        $saved = api_tree_item_save(0, $treeId, TREE_ITEM_TYPE_HOST, $parentId, '', 0, $deviceId, 0, 1, 1, false);
        return is_numeric($saved) && (int) $saved > 0;
    }
    public function verify(int $actorId, array $deviceIds, int $treeId, int $parentId, array $expected): void
    {
        if ($this->records($deviceIds, $treeId, $parentId) !== $expected) {
            throw new \RuntimeException('Placement changed during callbacks');
        }
        $db = $this->database->get();
        $this->assertDestination($db, $actorId, $treeId, $parentId, false);
        $query = $db->prepare('SELECT COUNT(*) FROM graph_tree_items WHERE graph_tree_id = ? AND parent = ? AND host_id = ?');
        foreach ($deviceIds as $deviceId) {
            $query->execute([$treeId, $parentId, $deviceId]);
            if ((int) self::scalar($query->fetchColumn()) < 1) {
                throw new \RuntimeException('Tree placement could not be confirmed');
            }
        }
    }
    /**
     * The tree must exist and be open to the actor, and a branch must be a
     * header of that tree. A write locks both rows; the check after the
     * callbacks reads them again without a lock.
     */
    private function assertDestination(PDO $db, int $actorId, int $treeId, int $parentId, bool $forWrite): void
    {
        $state = $forWrite ? 'unavailable' : 'changed';
        $query = $db->prepare($forWrite
            ? 'SELECT id, user_id, locked, modified_by FROM graph_tree WHERE id = ? FOR UPDATE'
            : 'SELECT id, user_id, locked, modified_by FROM graph_tree WHERE id = ?');
        $query->execute([$treeId]);
        $tree = $query->fetch(PDO::FETCH_ASSOC);
        if (!is_array($tree) || !$this->available($actorId, $tree)) {
            throw new \RuntimeException('Tree destination ' . $state);
        }
        if ($parentId > 0) {
            $query = $db->prepare($forWrite
                ? "SELECT id FROM graph_tree_items WHERE id = ? AND graph_tree_id = ? AND host_id = 0 AND local_graph_id = 0 AND site_id = 0 AND COALESCE(title, '') != '' FOR UPDATE"
                : "SELECT id FROM graph_tree_items WHERE id = ? AND graph_tree_id = ? AND host_id = 0 AND local_graph_id = 0 AND site_id = 0 AND COALESCE(title, '') != ''");
            $query->execute([$parentId, $treeId]);
            if ($query->fetchColumn() === false) {
                throw new \RuntimeException('Tree branch ' . $state);
            }
        }
    }
    /** @param array<int|string, mixed> $tree */
    private function available(int $actorId, array $tree): bool
    {
        return $this->access->canManageTree($actorId, (int) self::scalar($tree['user_id'] ?? null))
            && (!(bool) ($tree['locked'] ?? false) || (int) self::scalar($tree['modified_by'] ?? null) === $actorId);
    }
    /**
     * @param non-empty-list<int> $deviceIds
     * @return list<array<string, mixed>>
     */
    private function records(array $deviceIds, int $treeId, int $parentId): array
    {
        $placeholders = implode(',', array_fill(0, count($deviceIds), '?'));
        $query = $this->database->get()->prepare("SELECT id, graph_tree_id, parent, host_id, local_graph_id, site_id, title, host_grouping_type, sort_children_type FROM graph_tree_items WHERE graph_tree_id = ? AND parent = ? AND host_id IN ($placeholders) ORDER BY id");
        $query->execute([$treeId, $parentId, ...$deviceIds]);
        return self::rows($query);
    }

    /** @return list<array<string, mixed>> */
    private static function rows(\PDOStatement $statement): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        return $rows;
    }

    private static function scalar(mixed $value): string
    {
        return is_string($value) || is_int($value) || is_float($value) || is_bool($value) ? (string) $value : '';
    }
}
