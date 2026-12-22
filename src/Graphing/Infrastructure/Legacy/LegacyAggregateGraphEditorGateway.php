<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Legacy;

use Kadupul\Graphing\Application\Port\AggregateGraphEditorGateway;
use Kadupul\Graphing\Application\Query\AggregateTemplateAccessDenied;
use Kadupul\Graphing\Domain\AggregateGraphEdit;
use Kadupul\Graphing\Domain\AggregateTemplateConflict;
use Kadupul\Graphing\Domain\AggregateTemplateNotFound;
use Kadupul\Graphing\Domain\AggregateTemplateRegenerationFailed;
use Kadupul\Graphing\Domain\AggregateTemplateRejected;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\Platform\Contract\DatabaseConnection;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(AggregateGraphEditorGateway::class)]
final readonly class LegacyAggregateGraphEditorGateway implements AggregateGraphEditorGateway
{
    private const string SCRIPT = 'legacy-aggregate-graph-editor.php';
    private const string MARKER = 'KADUPUL_AGGREGATE_GRAPH_RESULT';
    private const string TARGET_TYPE = 'graphing.aggregate_graph';

    private LegacyAuditedWorker $worker;

    public function __construct(DatabaseConnection $database, string $projectDir, AuditTrail $audit)
    {
        $this->worker = new LegacyAuditedWorker(new LegacyTemplateWorker($database, $projectDir), $audit, self::SCRIPT, self::MARKER, self::TARGET_TYPE, self::refusals());
    }

    #[\Override]
    public function list(int $actorId, array $filters): array
    {
        $result = $this->worker->read($actorId, 'list', 0, $filters, 15.0);
        if (!is_array($result['records'] ?? null) || !is_bool($result['has_next'] ?? null) || !is_array($result['templates'] ?? null)) {
            throw new \RuntimeException('Unable to load Aggregate Graphs.');
        }

        /** @var array{records: list<array{id: int, title: string, template: string, size: string, members: int}>, has_next: bool, templates: list<array{id: int, name: string}>} $result */
        return $result;
    }

    #[\Override]
    public function find(int $actorId, int $localGraphId, string $tab, array $itemFilters, bool $debug = false): array
    {
        return $this->worker->read($actorId, 'find', $localGraphId, ['tab' => $tab, 'item_filters' => $itemFilters, 'debug' => $debug], 30.0);
    }

    #[\Override]
    public function save(int $actorId, int $localGraphId, AggregateGraphEdit $edit, string $revision): array
    {
        return $this->worker->change('aggregate_graph.save', [(string) $localGraphId], $actorId, 'save', $localGraphId, ['settings' => $edit->toArray(), 'revision' => $revision], 120.0, static function (array $result) use ($localGraphId): array {
            if (!is_int($result['id'] ?? null) || $result['id'] !== $localGraphId || !is_bool($result['changed'] ?? null)) {
                throw new \RuntimeException('Save outcome could not be verified.');
            }

            return ['id' => $result['id'], 'changed' => $result['changed']];
        });
    }

    #[\Override]
    public function select(int $actorId, string $operation, array $ids, int $aggregateId = 0): array
    {
        return $this->worker->read($actorId, 'select', $aggregateId, ['operation' => $operation, 'ids' => $ids], 30.0);
    }

    #[\Override]
    public function apply(int $actorId, string $operation, array $revisions, array $options = []): void
    {
        $aggregateId = is_int($options['aggregate_id'] ?? null) ? $options['aggregate_id'] : 0;
        $this->worker->change('aggregate_graph.' . $operation, array_map(strval(...), array_keys($revisions)), $actorId, 'apply', $aggregateId, ['operation' => $operation, 'revisions' => $revisions, 'options' => $options], 120.0, static fn(array $result): array => $result);
    }

    /** @return array<string, callable(array<mixed>): \Throwable> */
    private static function refusals(): array
    {
        return [
            'denied' => static fn(array $result): AggregateTemplateAccessDenied => new AggregateTemplateAccessDenied(($result['unauthenticated'] ?? false) === true),
            'conflict' => static fn(): AggregateTemplateConflict => new AggregateTemplateConflict(),
            'not_found' => static fn(array $result): AggregateTemplateNotFound => new AggregateTemplateNotFound(LegacyTemplateWorker::message($result, 'Aggregate Graph not found.')),
            'invalid' => static fn(array $result): AggregateTemplateRejected => new AggregateTemplateRejected(
                LegacyTemplateWorker::message($result, 'Enter a valid value.'),
                LegacyTemplateWorker::parameters($result),
                LegacyTemplateWorker::field($result),
            ),
            'regeneration_failed' => static fn(): AggregateTemplateRegenerationFailed => new AggregateTemplateRegenerationFailed(),
        ];
    }
}
