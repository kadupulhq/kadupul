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

    private LegacyTemplateWorker $worker;

    public function __construct(DatabaseConnection $database, string $projectDir, private AuditTrail $audit)
    {
        $this->worker = new LegacyTemplateWorker($database, $projectDir);
    }

    #[\Override]
    public function list(int $actorId, array $filters): array
    {
        $result = $this->worker->run(self::SCRIPT, self::MARKER, $actorId, 'list', 0, $filters, bin2hex(random_bytes(16)), 15.0, $this->refusals());
        if (!is_array($result['records'] ?? null) || !is_bool($result['has_next'] ?? null) || !is_array($result['templates'] ?? null)) {
            throw new \RuntimeException('Unable to load Aggregate Graphs.');
        }

        /** @var array{records: list<array{id: int, title: string, template: string, size: string, members: int}>, has_next: bool, templates: list<array{id: int, name: string}>} $result */
        return $result;
    }

    #[\Override]
    public function find(int $actorId, int $localGraphId, string $tab, array $itemFilters, bool $debug = false): array
    {
        return $this->worker->run(
            self::SCRIPT,
            self::MARKER,
            $actorId,
            'find',
            $localGraphId,
            ['tab' => $tab, 'item_filters' => $itemFilters, 'debug' => $debug],
            bin2hex(random_bytes(16)),
            30.0,
            $this->refusals(),
        );
    }

    #[\Override]
    public function save(int $actorId, int $localGraphId, AggregateGraphEdit $edit, string $revision): array
    {
        $nonce = bin2hex(random_bytes(16));
        $result = $this->audited(
            $actorId,
            'aggregate_graph.save',
            (string) $localGraphId,
            $nonce,
            fn(): array => $this->worker->run(
                self::SCRIPT,
                self::MARKER,
                $actorId,
                'save',
                $localGraphId,
                ['settings' => $edit->toArray(), 'revision' => $revision],
                $nonce,
                120.0,
                $this->refusals(),
            ),
        );
        if (!is_int($result['id'] ?? null) || $result['id'] !== $localGraphId || !is_bool($result['changed'] ?? null)) {
            throw new \RuntimeException('Save outcome could not be verified.');
        }

        return ['id' => $result['id'], 'changed' => $result['changed']];
    }

    #[\Override]
    public function select(int $actorId, string $operation, array $ids, int $aggregateId = 0): array
    {
        return $this->worker->run(
            self::SCRIPT,
            self::MARKER,
            $actorId,
            'select',
            $aggregateId,
            ['operation' => $operation, 'ids' => $ids],
            bin2hex(random_bytes(16)),
            30.0,
            $this->refusals(),
        );
    }

    #[\Override]
    public function apply(int $actorId, string $operation, array $revisions, array $options = []): void
    {
        $nonce = bin2hex(random_bytes(16));
        $target = implode(',', array_keys($revisions));
        $aggregateId = is_int($options['aggregate_id'] ?? null) ? $options['aggregate_id'] : 0;
        $this->audited(
            $actorId,
            'aggregate_graph.' . $operation,
            $target,
            $nonce,
            fn(): array => $this->worker->run(
                self::SCRIPT,
                self::MARKER,
                $actorId,
                'apply',
                $aggregateId,
                ['operation' => $operation, 'revisions' => $revisions, 'options' => $options],
                $nonce,
                120.0,
                $this->refusals(),
            ),
        );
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
        } catch (AggregateTemplateRejected|AggregateTemplateConflict|AggregateTemplateNotFound $error) {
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
