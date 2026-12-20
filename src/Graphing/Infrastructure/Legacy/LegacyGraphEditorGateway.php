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

    private LegacyTemplateWorker $worker;

    public function __construct(DatabaseConnection $database, string $projectDir, private AuditTrail $audit)
    {
        $this->worker = new LegacyTemplateWorker($database, $projectDir);
    }

    #[\Override]
    public function list(int $actorId, array $filters): array
    {
        $result = $this->worker->run(self::SCRIPT, self::MARKER, $actorId, 'list', 0, $filters, bin2hex(random_bytes(16)), 20.0, $this->refusals());
        if (!is_array($result['records'] ?? null) || !is_bool($result['has_next'] ?? null)) {
            throw new \RuntimeException('Unable to load Graphs.');
        }

        /** @var array{header: string, can_create: bool, records: list<array{id: int, title: string, source_type: string, source_name: string, size: string}>, has_next: bool, sites: list<array{id: int, name: string}>, devices: list<array{id: int, name: string}>, templates: list<array{id: string, name: string}>, trees: list<array{id: int, name: string}>} $result */
        return $result;
    }

    #[\Override]
    public function find(int $actorId, int $id, int $hostId = 0, bool $untemplated = false, bool $locked = false, bool $debug = false): array
    {
        /** @var array<string, mixed> $result */
        $result = $this->worker->run(
            self::SCRIPT,
            self::MARKER,
            $actorId,
            'find',
            $id,
            ['host_id' => $hostId, 'untemplated' => $untemplated, 'locked' => $locked, 'debug' => $debug],
            bin2hex(random_bytes(16)),
            30.0,
            $this->refusals(),
        );

        return $result;
    }

    #[\Override]
    public function save(int $actorId, int $id, GraphEdit $edit, string $revision): array
    {
        $nonce = bin2hex(random_bytes(16));
        $result = $this->audited(
            $actorId,
            $id === 0 ? 'graph.create' : 'graph.save',
            (string) $id,
            $nonce,
            fn(): array => $this->worker->run(
                self::SCRIPT,
                self::MARKER,
                $actorId,
                'save',
                $id,
                ['settings' => $edit->toArray(), 'revision' => $revision],
                $nonce,
                60.0,
                $this->refusals(),
            ),
        );
        if (!is_int($result['id'] ?? null) || !is_bool($result['changed'] ?? null)) {
            throw new \RuntimeException('Save outcome could not be verified.');
        }

        return [
            'id' => $result['id'],
            'changed' => $result['changed'],
            'untemplated_step' => (bool) ($result['untemplated_step'] ?? false),
            'host_id' => is_int($result['host_id'] ?? null) ? $result['host_id'] : 0,
        ];
    }

    #[\Override]
    public function findItem(int $actorId, int $graphId, int $itemId = 0, int $hostFilter = -1, int $dataTemplateFilter = -1): array
    {
        /** @var array<string, mixed> $result */
        $result = $this->worker->run(
            self::SCRIPT,
            self::MARKER,
            $actorId,
            'find_item',
            $graphId,
            ['item_id' => $itemId, 'host_filter' => $hostFilter, 'data_template_filter' => $dataTemplateFilter],
            bin2hex(random_bytes(16)),
            30.0,
            $this->refusals(),
        );

        return $result;
    }

    #[\Override]
    public function saveItem(int $actorId, int $graphId, int $itemId, array $itemPayload, string $revision): int
    {
        $nonce = bin2hex(random_bytes(16));
        $result = $this->audited(
            $actorId,
            $itemId === 0 ? 'graph.item_create' : 'graph.item_save',
            $graphId . ':' . $itemId,
            $nonce,
            fn(): array => $this->worker->run(
                self::SCRIPT,
                self::MARKER,
                $actorId,
                'save_item',
                $graphId,
                ['item_id' => $itemId, 'item' => $itemPayload, 'revision' => $revision],
                $nonce,
                30.0,
                $this->refusals(),
            ),
        );
        if (!is_int($result['item_id'] ?? null) || $result['item_id'] < 1) {
            throw new \RuntimeException('Graph item save outcome could not be verified.');
        }

        return $result['item_id'];
    }

    #[\Override]
    public function moveItem(int $actorId, int $graphId, int $itemId, string $direction, string $revision): void
    {
        $nonce = bin2hex(random_bytes(16));
        $this->audited(
            $actorId,
            'graph.item_move',
            $graphId . ':' . $itemId,
            $nonce,
            fn(): array => $this->worker->run(
                self::SCRIPT,
                self::MARKER,
                $actorId,
                'move_item',
                $graphId,
                ['item_id' => $itemId, 'direction' => $direction, 'revision' => $revision],
                $nonce,
                30.0,
                $this->refusals(),
            ),
        );
    }

    #[\Override]
    public function removeItem(int $actorId, int $graphId, int $itemId, string $revision): void
    {
        $nonce = bin2hex(random_bytes(16));
        $this->audited(
            $actorId,
            'graph.item_remove',
            $graphId . ':' . $itemId,
            $nonce,
            fn(): array => $this->worker->run(
                self::SCRIPT,
                self::MARKER,
                $actorId,
                'remove_item',
                $graphId,
                ['item_id' => $itemId, 'revision' => $revision],
                $nonce,
                30.0,
                $this->refusals(),
            ),
        );
    }

    #[\Override]
    public function itemDataSources(int $actorId, int $hostFilter, int $dataTemplateFilter, int $currentTaskItemId = 0): array
    {
        $result = $this->worker->run(
            self::SCRIPT,
            self::MARKER,
            $actorId,
            'item_data_sources',
            0,
            ['host_filter' => $hostFilter, 'data_template_filter' => $dataTemplateFilter, 'current_task_item_id' => $currentTaskItemId],
            bin2hex(random_bytes(16)),
            15.0,
            $this->refusals(),
        );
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
        $result = $this->worker->run(
            self::SCRIPT,
            self::MARKER,
            $actorId,
            'select',
            0,
            ['operation' => $operation, 'ids' => $ids, 'tree_id' => $treeId],
            bin2hex(random_bytes(16)),
            30.0,
            $this->refusals(),
        );

        return $result;
    }

    #[\Override]
    public function apply(int $actorId, string $operation, array $revisions, array $options = []): array
    {
        $nonce = bin2hex(random_bytes(16));
        $target = implode(',', array_keys($revisions));
        $result = $this->audited(
            $actorId,
            'graph.' . $operation,
            $target,
            $nonce,
            fn(): array => $this->worker->run(
                self::SCRIPT,
                self::MARKER,
                $actorId,
                'apply',
                0,
                ['operation' => $operation, 'revisions' => $revisions, 'options' => $options],
                $nonce,
                120.0,
                $this->refusals(),
            ),
        );
        $out = [];
        if (is_int($result['aggregate_graph_id'] ?? null) && $result['aggregate_graph_id'] > 0) {
            $out['aggregate_graph_id'] = $result['aggregate_graph_id'];
        }

        return $out;
    }

    /**
     * @template T
     * @param callable(): T $call
     * @return T
     */
    private function audited(int $actorId, string $action, string $target, string $nonce, callable $call): mixed
    {
        try {
            $answer = $call();
        } catch (AggregateTemplateAccessDenied $error) {
            LegacyTemplateWorker::audit($this->audit, $nonce, $actorId, $action, self::TARGET_TYPE, $target, 'denied', 'refused');
            throw $error;
        } catch (GraphRejected|GraphConflict|GraphNotFound $error) {
            LegacyTemplateWorker::audit($this->audit, $nonce, $actorId, $action, self::TARGET_TYPE, $target, 'rejected', 'refused');
            throw $error;
        } catch (\Throwable $error) {
            LegacyTemplateWorker::audit($this->audit, $nonce, $actorId, $action, self::TARGET_TYPE, $target, 'allowed', 'failed');
            throw $error;
        }
        LegacyTemplateWorker::audit($this->audit, $nonce, $actorId, $action, self::TARGET_TYPE, $target, 'allowed', 'applied');

        return $answer;
    }

    /** @return array<string, callable(array<mixed>): \Throwable> */
    private function refusals(): array
    {
        return [
            'denied' => static fn(): AggregateTemplateAccessDenied => new AggregateTemplateAccessDenied(false),
            'not_found' => static fn(array $r): GraphNotFound => new GraphNotFound(is_string($r['message'] ?? null) ? $r['message'] : 'Graph not found.'),
            'conflict' => static fn(array $r): GraphConflict => new GraphConflict(is_string($r['message'] ?? null) ? $r['message'] : 'Graph changed.'),
            'rejected' => static function (array $r): GraphRejected {
                $params = [];
                if (is_array($r['parameters'] ?? null)) {
                    foreach ($r['parameters'] as $k => $v) {
                        if (is_string($k) && (is_string($v) || is_int($v))) {
                            $params[$k] = $v;
                        }
                    }
                }

                return new GraphRejected(
                    is_string($r['message'] ?? null) ? $r['message'] : 'Invalid Graph input.',
                    is_string($r['field'] ?? null) ? $r['field'] : null,
                    $params,
                );
            },
        ];
    }
}
