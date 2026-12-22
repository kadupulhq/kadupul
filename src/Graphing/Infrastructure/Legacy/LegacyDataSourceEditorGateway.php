<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Legacy;

use Kadupul\Graphing\Application\Port\DataSourceEditorGateway;
use Kadupul\Graphing\Application\Query\DataSourceAccessDenied;
use Kadupul\Graphing\Domain\DataSourceConflict;
use Kadupul\Graphing\Domain\DataSourceEdit;
use Kadupul\Graphing\Domain\DataSourceNotFound;
use Kadupul\Graphing\Domain\DataSourceRejected;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\Platform\Contract\DatabaseConnection;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(DataSourceEditorGateway::class)]
final readonly class LegacyDataSourceEditorGateway implements DataSourceEditorGateway
{
    private const string SCRIPT = 'legacy-data-source-editor.php';
    private const string MARKER = 'KADUPUL_DATA_SOURCE_RESULT';
    private const string TARGET_TYPE = 'graphing.data_source';

    private LegacyAuditedWorker $worker;

    public function __construct(DatabaseConnection $database, string $projectDir, AuditTrail $audit)
    {
        $this->worker = new LegacyAuditedWorker(new LegacyTemplateWorker($database, $projectDir), $audit, self::SCRIPT, self::MARKER, self::TARGET_TYPE, self::refusals());
    }

    #[\Override]
    public function list(int $actorId, array $filters): array
    {
        $result = $this->worker->read($actorId, 'list', 0, $filters, 20.0);
        if (!is_array($result['records'] ?? null) || !is_bool($result['has_next'] ?? null)) {
            throw new \RuntimeException('Unable to load Data Sources.');
        }

        /** @var array{header: string, can_create: bool, records: list<array{id: int, name: string, graphs: int, aggregates: int, graph_ids: string, aggregate_ids: string, poller_interval: string, deletable: bool, active: bool, template_name: string}>, has_next: bool, sites: list<array{id: int, name: string}>, devices: list<array{id: int, name: string}>, templates: list<array{id: int, name: string}>, profiles: list<array{id: int, name: string}>} $result */
        return $result;
    }

    #[\Override]
    public function find(int $actorId, int $id, int $hostId = 0, int $viewRrd = 0, bool $untemplated = false, bool $debug = false, bool $info = false): array
    {
        /** @var array<string, mixed> $result */
        $result = $this->worker->read($actorId, 'find', $id, ['host_id' => $hostId, 'view_rrd' => $viewRrd, 'untemplated' => $untemplated, 'debug' => $debug, 'info' => $info], 30.0);

        return $result;
    }

    #[\Override]
    public function save(int $actorId, int $id, DataSourceEdit $edit, string $revision): array
    {
        return $this->worker->change($id === 0 ? 'data_source.create' : 'data_source.save', [(string) $id], $actorId, 'save', $id, ['settings' => $edit->toArray(), 'revision' => $revision], 60.0, LegacyTemplateWorker::saved(...));
    }

    #[\Override]
    public function addRrdItem(int $actorId, int $id, string $revision): int
    {
        return $this->worker->change('data_source.rrd_add', [(string) $id], $actorId, 'rrd_add', $id, ['revision' => $revision], 30.0, static function (array $result): int {
            if (!is_int($result['rrd_id'] ?? null) || $result['rrd_id'] < 1) {
                throw new \RuntimeException('RRD item creation outcome could not be verified.');
            }

            return $result['rrd_id'];
        });
    }

    #[\Override]
    public function removeRrdItem(int $actorId, int $id, int $rrdId, string $revision): void
    {
        $this->worker->change('data_source.rrd_remove', [$id . ':' . $rrdId], $actorId, 'rrd_remove', $id, ['rrd_id' => $rrdId, 'revision' => $revision], 30.0, static fn(array $result): array => $result);
    }

    #[\Override]
    public function toggleActive(int $actorId, int $id, bool $enable, string $revision): void
    {
        $this->worker->change($enable ? 'data_source.enable' : 'data_source.disable', [(string) $id], $actorId, 'toggle', $id, ['enable' => $enable, 'revision' => $revision], 30.0, static fn(array $result): array => $result);
    }

    #[\Override]
    public function select(int $actorId, string $operation, array $ids): array
    {
        /** @var array<string, mixed> $result */
        $result = $this->worker->read($actorId, 'select', 0, ['operation' => $operation, 'ids' => $ids], 30.0);

        return $result;
    }

    #[\Override]
    public function apply(int $actorId, string $operation, array $revisions, array $options = []): void
    {
        $this->worker->change('data_source.' . $operation, array_map(strval(...), array_keys($revisions)), $actorId, 'apply', 0, ['operation' => $operation, 'revisions' => $revisions, 'options' => $options], 120.0, static fn(array $result): array => $result);
    }

    /** @return array<string, callable(array<mixed>): \Throwable> */
    private static function refusals(): array
    {
        return [
            'denied' => static fn(): DataSourceAccessDenied => new DataSourceAccessDenied(false),
            'not_found' => static fn(array $r): DataSourceNotFound => new DataSourceNotFound(LegacyTemplateWorker::stated($r, 'Data Source not found.')),
            'conflict' => static fn(array $r): DataSourceConflict => new DataSourceConflict(LegacyTemplateWorker::stated($r, 'Data Source changed.')),
            'rejected' => static fn(array $r): DataSourceRejected => new DataSourceRejected(LegacyTemplateWorker::stated($r, 'Invalid Data Source input.'), LegacyTemplateWorker::field($r), LegacyTemplateWorker::scalarParameters($r)),
        ];
    }
}
