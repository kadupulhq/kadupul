<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Legacy;

use Kadupul\Graphing\Application\Port\GraphEditorGateway;
use Kadupul\Graphing\Application\Query\AggregateTemplateAccessDenied;
use Kadupul\Graphing\Domain\GraphConflict;
use Kadupul\Graphing\Domain\GraphEdit;
use Kadupul\Graphing\Domain\GraphNotFound;
use Kadupul\Graphing\Domain\GraphRejected;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\Platform\Contract\DatabaseConnection;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(GraphEditorGateway::class)]
final readonly class LegacyGraphEditorGateway implements GraphEditorGateway
{
    private const string SCRIPT = 'legacy-graph-editor.php';
    private const string MARKER = 'KADUPUL_GRAPH_EDITOR_RESULT';
    private const string TARGET_TYPE = 'graphing.graph';

    private LegacyAuditedWorker $worker;

    public function __construct(DatabaseConnection $database, string $projectDir, AuditTrail $audit)
    {
        $this->worker = new LegacyAuditedWorker(new LegacyTemplateWorker($database, $projectDir), $audit, self::SCRIPT, self::MARKER, self::TARGET_TYPE, self::refusals());
    }

    #[\Override]
    public function list(int $actorId, array $filters): array
    {
        $result = $this->worker->page($actorId, $filters, 20.0, 'Unable to load Graphs.');

        /** @var array{header: string, can_create: bool, records: list<array{id: int, title: string, source_type: string, source_name: string, size: string}>, has_next: bool, sites: list<array{id: int, name: string}>, devices: list<array{id: int, name: string}>, templates: list<array{id: string, name: string}>, trees: list<array{id: int, name: string}>} $result */
        return $result;
    }

    #[\Override]
    public function find(int $actorId, int $id, int $hostId = 0, bool $untemplated = false, ?bool $locked = null, bool $debug = false): array
    {
        /** @var array<string, mixed> $result */
        $result = $this->worker->read($actorId, 'find', $id, ['host_id' => $hostId, 'untemplated' => $untemplated, 'locked' => $locked, 'debug' => $debug], 30.0);

        return $result;
    }

    #[\Override]
    public function save(int $actorId, int $id, GraphEdit $edit, string $revision): array
    {
        return $this->worker->change($id === 0 ? 'graph.create' : 'graph.save', [(string) $id], $actorId, 'save', $id, ['settings' => $edit->toArray(), 'revision' => $revision], 60.0, LegacyTemplateWorker::saved(...), $id === 0 ? LegacyTemplateWorker::created(...) : null);
    }

    #[\Override]
    public function findItem(int $actorId, int $graphId, int $itemId = 0, int $hostFilter = -1, int $dataTemplateFilter = -1): array
    {
        /** @var array<string, mixed> $result */
        $result = $this->worker->read($actorId, 'find_item', $graphId, ['item_id' => $itemId, 'host_filter' => $hostFilter, 'data_template_filter' => $dataTemplateFilter], 30.0);

        return $result;
    }

    #[\Override]
    public function saveItem(int $actorId, int $graphId, int $itemId, array $itemPayload, string $revision): int
    {
        $saved = $this->worker->change($itemId === 0 ? 'graph.item_create' : 'graph.item_save', [$graphId . ':' . $itemId], $actorId, 'save_item', $graphId, ['item_id' => $itemId, 'item' => $itemPayload, 'revision' => $revision], 30.0, static function (array $result) use ($graphId): array {
            $ids = $result['item_ids'] ?? null;
            if (!is_array($ids) || $ids === [] || !array_is_list($ids)) {
                throw new \RuntimeException('Graph item save outcome could not be verified.');
            }
            foreach ($ids as $id) {
                if (!is_int($id) || $id < 1) {
                    throw new \RuntimeException('Graph item save outcome could not be verified.');
                }
            }

            return ['graph_id' => $graphId, 'item_ids' => $ids];
        }, $itemId === 0 ? self::createdItems(...) : null);

        return $saved['item_ids'][count($saved['item_ids']) - 1];
    }

    /**
     * The items a create made, of which a legend has several, as audit targets.
     *
     * @param array{graph_id: int, item_ids: list<int>} $saved
     * @return list<string>
     */
    private static function createdItems(array $saved): array
    {
        $targets = [];
        foreach ($saved['item_ids'] as $id) {
            $targets[] = $saved['graph_id'] . ':' . $id;
        }

        return $targets;
    }

    #[\Override]
    public function moveItem(int $actorId, int $graphId, int $itemId, string $direction, string $revision): void
    {
        $this->worker->change('graph.item_move', [$graphId . ':' . $itemId], $actorId, 'move_item', $graphId, ['item_id' => $itemId, 'direction' => $direction, 'revision' => $revision], 30.0, static fn(array $result): array => $result);
    }

    #[\Override]
    public function removeItem(int $actorId, int $graphId, int $itemId, string $revision): void
    {
        $this->worker->change('graph.item_remove', [$graphId . ':' . $itemId], $actorId, 'remove_item', $graphId, ['item_id' => $itemId, 'revision' => $revision], 30.0, static fn(array $result): array => $result);
    }

    #[\Override]
    public function itemDataSources(int $actorId, int $hostFilter, int $dataTemplateFilter, int $currentTaskItemId = 0): array
    {
        $result = $this->worker->read($actorId, 'item_data_sources', 0, ['host_filter' => $hostFilter, 'data_template_filter' => $dataTemplateFilter, 'current_task_item_id' => $currentTaskItemId], 15.0);
        $options = [];
        if (is_array($result['options'] ?? null)) {
            foreach ($result['options'] as $opt) {
                if (is_array($opt) && is_int($opt['id'] ?? null) && is_string($opt['label'] ?? null)) {
                    $options[] = ['id' => $opt['id'], 'label' => $opt['label']];
                }
            }
        }

        return $options;
    }

    #[\Override]
    public function select(int $actorId, string $operation, array $ids, int $treeId = 0): array
    {
        /** @var array<string, mixed> $result */
        $result = $this->worker->read($actorId, 'select', 0, ['operation' => $operation, 'ids' => $ids, 'tree_id' => $treeId], 30.0);

        return $result;
    }

    #[\Override]
    public function apply(int $actorId, string $operation, array $revisions, array $options = []): array
    {
        return $this->worker->change('graph.' . $operation, array_map(strval(...), array_keys($revisions)), $actorId, 'apply', 0, ['operation' => $operation, 'revisions' => $revisions, 'options' => $options], 120.0, static fn(array $result): array
            => is_int($result['aggregate_graph_id'] ?? null) && $result['aggregate_graph_id'] > 0 ? ['aggregate_graph_id' => $result['aggregate_graph_id']] : []);
    }

    /** @return array<string, callable(array<mixed>): \Throwable> */
    private static function refusals(): array
    {
        return [
            'denied' => static fn(): AggregateTemplateAccessDenied => new AggregateTemplateAccessDenied(false),
            'not_found' => static fn(array $r): GraphNotFound => new GraphNotFound(LegacyTemplateWorker::stated($r, 'Graph not found.')),
            'conflict' => static fn(array $r): GraphConflict => new GraphConflict(LegacyTemplateWorker::stated($r, 'Graph changed.')),
            'rejected' => static fn(array $r): GraphRejected => new GraphRejected(LegacyTemplateWorker::stated($r, 'Invalid Graph input.'), LegacyTemplateWorker::field($r), LegacyTemplateWorker::scalarParameters($r)),
        ];
    }
}
