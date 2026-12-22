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
use Kadupul\Graphing\Domain\GraphValuesRejected;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\Platform\Contract\DatabaseConnection;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(GraphCreationGateway::class)]
final readonly class LegacyGraphCreationGateway implements GraphCreationGateway
{
    private const string SCRIPT = 'legacy-graph-create.php';
    private const string MARKER = 'KADUPUL_GRAPH_CREATE_RESULT';
    private const string TARGET_TYPE = 'graphing.graph_creation';

    private LegacyAuditedWorker $worker;

    public function __construct(DatabaseConnection $database, string $projectDir, AuditTrail $audit)
    {
        $this->worker = new LegacyAuditedWorker(new LegacyTemplateWorker($database, $projectDir), $audit, self::SCRIPT, self::MARKER, self::TARGET_TYPE, self::refusals());
    }

    #[\Override]
    public function catalog(int $actorId, ?int $hostId, ?int $graphType, string $filter, int $rows, array $queryPages = []): array
    {
        /** @var array<string, mixed> $result */
        $result = $this->worker->read(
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
            20.0,
        );

        return $result;
    }

    #[\Override]
    public function create(int $actorId, int $hostId, array $templateIds, array $queries, array $overrides = [], bool $overridesSubmitted = false): array
    {
        $payload = [
            'template_ids' => $templateIds,
            'queries' => $queries,
            'overrides' => $overrides,
            'overrides_submitted' => $overridesSubmitted,
        ];

        // An answer that asks for values wrote nothing, so it records nothing.
        return $this->worker->change('graph_creation.create', [(string) $hostId], $actorId, 'create', $hostId, $payload, 120.0, static function (array $result): array {
            if (!is_int($result['created'] ?? null) || !is_array($result['prompts'] ?? null)) {
                throw new \RuntimeException('Graph creation outcome could not be verified.');
            }

            return ['created' => $result['created'], 'prompts' => self::prompts($result['prompts'])];
        }, static fn(array $answer): array => $answer['prompts'] === [] ? [(string) $hostId] : []);
    }

    #[\Override]
    public function reloadQuery(int $actorId, int $hostId, int $queryId): bool
    {
        $target = $hostId . ':' . $queryId;

        return $this->worker->change('graph_creation.reload_query', [$target], $actorId, 'reload_query', $hostId, ['query_id' => $queryId], 120.0, static fn(array $result): bool
            => is_bool($result['reloaded'] ?? null) ? $result['reloaded'] : throw new \RuntimeException('Data Query run could not be verified.'), static fn(bool $ran): array => $ran ? [$target] : []);
    }

    #[\Override]
    public function savePreference(int $actorId, GraphCreationPreference $preference): void
    {
        $this->worker->change('graph_creation.preference', [(string) $actorId], $actorId, 'preference', 0, [
            'settings' => $preference->settings,
            'query' => $preference->query,
            'item' => $preference->item,
        ], 15.0, static fn(array $result): array => $result);
    }

    /**
     * @param array<mixed> $answers
     * @return list<array{key: string, label: string, kind: string, value: string, choices: array<int|string, string>, max_length: ?int, stored: bool}>
     */
    private static function prompts(array $answers): array
    {
        $prompts = [];
        foreach ($answers as $p) {
            if (is_array($p) && is_string($p['key'] ?? null) && is_string($p['label'] ?? null)) {
                $prompts[] = [
                    'key' => $p['key'],
                    'label' => $p['label'],
                    'kind' => in_array($p['kind'] ?? null, ['choice', 'checkbox', 'credential'], true) ? $p['kind'] : 'text',
                    'value' => is_scalar($p['value'] ?? null) && ($p['kind'] ?? null) !== 'credential' ? (string) $p['value'] : '',
                    'choices' => is_array($p['choices'] ?? null) ? array_map(strval(...), array_filter($p['choices'], is_scalar(...))) : [],
                    'max_length' => is_int($p['max_length'] ?? null) ? $p['max_length'] : null,
                    'stored' => ($p['stored'] ?? false) === true,
                ];
            }
        }

        return $prompts;
    }

    /** @return list<string> */
    private static function keys(mixed $keys): array
    {
        return is_array($keys) ? array_values(array_filter($keys, is_string(...))) : [];
    }

    /** @return array<string, callable(array<mixed>): \Throwable> */
    private static function refusals(): array
    {
        return [
            'denied' => static fn(): AggregateTemplateAccessDenied => new AggregateTemplateAccessDenied(false),
            'not_found' => static fn(array $r): GraphNotFound => new GraphNotFound(LegacyTemplateWorker::stated($r, 'Device or Data Query not found.')),
            'rejected' => static fn(array $r): GraphRejected|GraphValuesRejected => is_array($r['prompts'] ?? null)
                ? new GraphValuesRejected(LegacyTemplateWorker::stated($r, 'Invalid New Graphs request.'), self::prompts($r['prompts']), self::keys($r['refused'] ?? null), self::keys($r['retype'] ?? null))
                : new GraphRejected(LegacyTemplateWorker::stated($r, 'Invalid New Graphs request.'), LegacyTemplateWorker::field($r), LegacyTemplateWorker::scalarParameters($r)),
        ];
    }
}
