<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Legacy;

use Doctrine\DBAL\Connection;
use Kadupul\Graphing\Application\Command\TreeNodeOperation;
use Kadupul\Graphing\Application\Port\TreeAccess;
use Kadupul\Graphing\Application\Port\TreeNodeEditor;
use Kadupul\Graphing\Application\Port\TreeStore;
use Kadupul\Graphing\Application\Query\TreeAccessDenied;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsAlias(TreeNodeEditor::class)]
final readonly class LegacyTreeNodeEditor implements TreeNodeEditor
{
    private const string SCRIPT = 'legacy-tree-nodes.php';
    private const string MARKER = 'KADUPUL_TREE_NODE_RESULT';
    private const string TARGET_TYPE = 'graphing.tree_item';

    private LegacyTemplateWorker $worker;

    public function __construct(
        #[Autowire(service: 'doctrine.dbal.web_connection')]
        private Connection $database,
        private TreeAccess $access,
        private TreeStore $store,
        private LegacyConfiguration $configuration,
        private AuditTrail $audit,
        DatabaseConnection $legacyDatabase,
        string $projectDir,
    ) {
        $this->worker = new LegacyTemplateWorker($legacyDatabase, $projectDir);
    }

    #[\Override]
    public function treeOf(int $actorId, string $branch): int
    {
        $tree = $this->database->fetchOne('SELECT graph_tree_id FROM graph_tree_items WHERE id = ?', [$branch]);

        return is_int($tree) || is_string($tree) ? (int) $tree : 0;
    }

    #[\Override]
    public function canView(int $actorId, int $tree): bool
    {
        return $actorId > 0 && $tree > 0 && $this->access->allowsTree($actorId, $tree);
    }

    #[\Override]
    public function holdsEditingLock(int $actorId, int $tree): bool
    {
        $collector = $this->configuration->values()['collector_id'] ?? 1;
        if ((is_int($collector) || is_string($collector) ? (int) $collector : 1) !== 1) {
            throw new \RuntimeException('Trees must be changed on the primary collector.');
        }
        $graphTree = $this->store->find($tree);

        return $graphTree !== null && $this->store->canManage($actorId, $graphTree) && $graphTree->lockedBy($actorId);
    }

    #[\Override]
    public function nodeIdInTree(int $actorId, int $tree, string $branch): ?string
    {
        $row = $this->database->fetchAssociative(
            'SELECT host_id, site_id, local_graph_id FROM graph_tree_items WHERE id = ? AND graph_tree_id = ?',
            [$branch, $tree],
        );
        if ($row === false) {
            return null;
        }
        $hostId = is_int($row['host_id'] ?? null) || is_string($row['host_id'] ?? null) ? (int) $row['host_id'] : 0;
        $siteId = is_int($row['site_id'] ?? null) || is_string($row['site_id'] ?? null) ? (int) $row['site_id'] : 0;
        $graphId = is_int($row['local_graph_id'] ?? null) || is_string($row['local_graph_id'] ?? null) ? (int) $row['local_graph_id'] : 0;

        return 'tbranch:' . $branch . match (true) {
            $hostId > 0 => '_thost:' . $hostId,
            $siteId > 0 => '_tsite:' . $siteId,
            $graphId > 0 => '_tgraph:' . $graphId,
            default => '',
        };
    }

    #[\Override]
    public function isDescendantInTree(int $actorId, int $tree, string $branch, string $candidate): bool
    {
        if ($branch === '0' || $candidate === '0') {
            return false;
        }
        if ($branch === $candidate) {
            return true;
        }
        $visited = [$candidate => true];
        $current = $candidate;
        while ($current !== '0') {
            $parent = $this->database->fetchOne(
                'SELECT parent FROM graph_tree_items WHERE id = ? AND graph_tree_id = ?',
                [$current, $tree],
            );
            if ($parent === false) {
                return true;
            }
            $next = is_int($parent) || is_string($parent) ? (string) $parent : '0';
            if ($next === '' || $next === '0') {
                return false;
            }
            if ($next === $branch || isset($visited[$next])) {
                return true;
            }
            $visited[$next] = true;
            $current = $next;
        }

        return false;
    }

    #[\Override]
    public function perform(int $actorId, TreeNodeOperation $operation): string
    {
        $nonce = bin2hex(random_bytes(16));
        $writes = $operation->action->writes();
        $actionName = 'tree.' . $operation->action->value;
        try {
            $result = $this->worker->run(
                self::SCRIPT,
                self::MARKER,
                $actorId,
                'perform',
                $operation->tree,
                [
                    'node_action' => $operation->action->value,
                    'node_id' => $operation->id,
                    'parent' => $operation->parent,
                    'position' => $operation->position,
                    'text' => $operation->text,
                    'type' => $operation->type,
                ],
                $nonce,
                30.0,
                $this->refusals(),
            );
        } catch (TreeAccessDenied $error) {
            if ($writes) {
                LegacyTemplateWorker::audit($this->audit, $nonce, $actorId, $actionName, self::TARGET_TYPE, (string) $operation->tree, 'denied', 'refused');
            }
            throw $error;
        } catch (\InvalidArgumentException $error) {
            if ($writes) {
                LegacyTemplateWorker::audit($this->audit, $nonce, $actorId, $actionName, self::TARGET_TYPE, (string) $operation->tree, 'rejected', 'refused');
            }
            throw $error;
        } catch (\Throwable $error) {
            if ($writes) {
                LegacyTemplateWorker::audit($this->audit, $nonce, $actorId, $actionName, self::TARGET_TYPE, (string) $operation->tree, 'allowed', 'failed');
            }
            throw $error;
        }
        $body = $result['body'] ?? null;
        if (!is_string($body)) {
            throw new \RuntimeException('Tree node operation outcome could not be verified.');
        }
        if ($writes) {
            LegacyTemplateWorker::audit($this->audit, $nonce, $actorId, $actionName, self::TARGET_TYPE, (string) $operation->tree, 'allowed', 'applied');
        }

        return $body;
    }

    #[\Override]
    public function items(int $actorId, int $tree): array
    {
        $result = $this->worker->run(self::SCRIPT, self::MARKER, $actorId, 'items', $tree, [], bin2hex(random_bytes(16)), 15.0, $this->refusals());
        $rows = $result['items'] ?? null;
        if (!is_array($rows)) {
            throw new \RuntimeException('Unable to load tree items.');
        }
        $items = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !is_string($row['id'] ?? null) || !is_string($row['node_id'] ?? null)
                || !is_string($row['parent'] ?? null) || !is_int($row['position'] ?? null)
                || !is_string($row['kind'] ?? null) || !is_string($row['label'] ?? null)
                || !is_string($row['sort_type'] ?? null) || !is_string($row['host_grouping'] ?? null)
                || !is_int($row['depth'] ?? null)) {
                throw new \RuntimeException('Unable to load tree items.');
            }
            $items[] = [
                'id' => $row['id'],
                'node_id' => $row['node_id'],
                'parent' => $row['parent'],
                'position' => $row['position'],
                'kind' => $row['kind'],
                'label' => $row['label'],
                'sort_type' => $row['sort_type'],
                'host_grouping' => $row['host_grouping'],
                'depth' => $row['depth'],
            ];
        }

        return $items;
    }

    #[\Override]
    public function available(int $actorId, string $kind, string $filter, string $siteIds = '', string $hostIds = ''): array
    {
        $result = $this->worker->run(
            self::SCRIPT,
            self::MARKER,
            $actorId,
            'available',
            0,
            ['kind' => $kind, 'filter' => $filter, 'site_id' => $siteIds, 'host_id' => $hostIds],
            bin2hex(random_bytes(16)),
            15.0,
            $this->refusals(),
        );
        $html = $result['html'] ?? null;
        $rows = $result['items'] ?? null;
        if (!is_string($html) || !is_array($rows)) {
            throw new \RuntimeException('Unable to load available tree resources.');
        }
        $items = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !is_string($row['node_id'] ?? null) || !is_int($row['id'] ?? null) || !is_string($row['label'] ?? null)) {
                throw new \RuntimeException('Unable to load available tree resources.');
            }
            $items[] = ['node_id' => $row['node_id'], 'id' => $row['id'], 'label' => $row['label']];
        }

        return ['html' => $html, 'items' => $items];
    }

    /** @return array<string, callable(array<mixed>): \Throwable> */
    private function refusals(): array
    {
        return [
            'denied' => static fn(array $result): TreeAccessDenied => new TreeAccessDenied(($result['unauthenticated'] ?? false) === true),
            'invalid' => static fn(array $result): \InvalidArgumentException => new \InvalidArgumentException(LegacyTemplateWorker::message($result, 'Invalid tree item request.')),
        ];
    }
}
