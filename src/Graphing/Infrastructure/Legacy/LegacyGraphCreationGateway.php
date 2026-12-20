<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Legacy;

use Kadupul\Graphing\Application\Port\GraphCreationGateway;
use Kadupul\Graphing\Application\Query\AggregateTemplateAccessDenied;
use Kadupul\Graphing\Domain\GraphCreationPreference;
use Kadupul\Graphing\Domain\GraphNotFound;
use Kadupul\Graphing\Domain\GraphRejected;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\Platform\Contract\DatabaseConnection;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(GraphCreationGateway::class)]
final readonly class LegacyGraphCreationGateway implements GraphCreationGateway
{
    private const string SCRIPT = 'legacy-graph-create.php';
    private const string MARKER = 'KADUPUL_GRAPH_CREATE_RESULT';
    private const string TARGET_TYPE = 'graphing.graph_creation';

    private LegacyTemplateWorker $worker;

    public function __construct(DatabaseConnection $database, string $projectDir, private AuditTrail $audit)
    {
        $this->worker = new LegacyTemplateWorker($database, $projectDir);
    }

    #[\Override]
    public function catalog(int $actorId, ?int $hostId, ?int $graphType, string $filter, int $rows, array $queryPages = []): array
    {
        /** @var array<string, mixed> $result */
        $result = $this->worker->run(
            self::SCRIPT,
            self::MARKER,
            $actorId,
            'catalog',
            $hostId ?? 0,
            [
                'host_explicit' => $hostId !== null,
                'graph_type' => $graphType,
                'filter' => $filter,
                'rows' => $rows,
                'query_pages' => $queryPages,
            ],
            bin2hex(random_bytes(16)),
            20.0,
            $this->refusals(),
        );

        return $result;
    }

    #[\Override]
    public function create(int $actorId, int $hostId, array $templateIds, array $queries, array $overrides = [], bool $overridesSubmitted = false): array
    {
        $nonce = bin2hex(random_bytes(16));
        $result = $this->audited(
            $actorId,
            'graph_creation.create',
            (string) $hostId,
            $nonce,
            fn(): array => $this->worker->run(
                self::SCRIPT,
                self::MARKER,
                $actorId,
                'create',
                $hostId,
                [
                    'template_ids' => $templateIds,
                    'queries' => $queries,
                    'overrides' => $overrides,
                    'overrides_submitted' => $overridesSubmitted,
                ],
                $nonce,
                120.0,
                $this->refusals(),
            ),
        );
        if (!is_int($result['created'] ?? null) || !is_array($result['prompts'] ?? null)) {
            throw new \RuntimeException('Graph creation outcome could not be verified.');
        }
        $prompts = [];
        foreach ($result['prompts'] as $p) {
            if (is_array($p) && is_string($p['key'] ?? null) && is_string($p['label'] ?? null)) {
                $prompts[] = [
                    'key' => $p['key'],
                    'label' => $p['label'],
                    'value' => is_scalar($p['value'] ?? null) ? (string) $p['value'] : '',
                ];
            }
        }

        return ['created' => $result['created'], 'prompts' => $prompts];
    }

    #[\Override]
    public function reloadQuery(int $actorId, int $hostId, int $queryId): void
    {
        $nonce = bin2hex(random_bytes(16));
        $this->audited(
            $actorId,
            'graph_creation.reload_query',
            $hostId . ':' . $queryId,
            $nonce,
            fn(): array => $this->worker->run(
                self::SCRIPT,
                self::MARKER,
                $actorId,
                'reload_query',
                $hostId,
                ['query_id' => $queryId],
                $nonce,
                120.0,
                $this->refusals(),
            ),
        );
    }

    #[\Override]
    public function savePreference(int $actorId, GraphCreationPreference $preference): void
    {
        $nonce = bin2hex(random_bytes(16));
        $this->audited(
            $actorId,
            'graph_creation.preference',
            (string) $actorId,
            $nonce,
            fn(): array => $this->worker->run(
                self::SCRIPT,
                self::MARKER,
                $actorId,
                'preference',
                0,
                [
                    'settings' => $preference->settings,
                    'query' => $preference->query,
                    'item' => $preference->item,
                ],
                $nonce,
                15.0,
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
        } catch (GraphRejected|GraphNotFound $error) {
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
            'not_found' => static fn(array $r): GraphNotFound => new GraphNotFound(is_string($r['message'] ?? null) ? $r['message'] : 'Device or Data Query not found.'),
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
                    is_string($r['message'] ?? null) ? $r['message'] : 'Invalid New Graphs request.',
                    is_string($r['field'] ?? null) ? $r['field'] : null,
                    $params,
                );
            },
        ];
    }
}
