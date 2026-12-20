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
            throw new \RuntimeException('Unable to load Data Sources.');
        }

        /** @var array{header: string, can_create: bool, records: list<array{id: int, name: string, graphs: int, aggregates: int, graph_ids: string, aggregate_ids: string, poller_interval: string, deletable: bool, active: bool, template_name: string}>, has_next: bool, sites: list<array{id: int, name: string}>, devices: list<array{id: int, name: string}>, templates: list<array{id: int, name: string}>, profiles: list<array{id: int, name: string}>} $result */
        return $result;
    }

    #[\Override]
    public function find(int $actorId, int $id, int $hostId = 0, int $viewRrd = 0, bool $untemplated = false, bool $debug = false, bool $info = false): array
    {
        /** @var array<string, mixed> $result */
        $result = $this->worker->run(
            self::SCRIPT,
            self::MARKER,
            $actorId,
            'find',
            $id,
            ['host_id' => $hostId, 'view_rrd' => $viewRrd, 'untemplated' => $untemplated, 'debug' => $debug, 'info' => $info],
            bin2hex(random_bytes(16)),
            30.0,
            $this->refusals(),
        );

        return $result;
    }

    #[\Override]
    public function save(int $actorId, int $id, DataSourceEdit $edit, string $revision): array
    {
        $nonce = bin2hex(random_bytes(16));
        $result = $this->audited(
            $actorId,
            $id === 0 ? 'data_source.create' : 'data_source.save',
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
    public function addRrdItem(int $actorId, int $id, string $revision): int
    {
        $nonce = bin2hex(random_bytes(16));
        $result = $this->audited(
            $actorId,
            'data_source.rrd_add',
            (string) $id,
            $nonce,
            fn(): array => $this->worker->run(self::SCRIPT, self::MARKER, $actorId, 'rrd_add', $id, ['revision' => $revision], $nonce, 30.0, $this->refusals()),
        );
        if (!is_int($result['rrd_id'] ?? null) || $result['rrd_id'] < 1) {
            throw new \RuntimeException('RRD item creation outcome could not be verified.');
        }

        return $result['rrd_id'];
    }

    #[\Override]
    public function removeRrdItem(int $actorId, int $id, int $rrdId, string $revision): void
    {
        $nonce = bin2hex(random_bytes(16));
        $this->audited(
            $actorId,
            'data_source.rrd_remove',
            $id . ':' . $rrdId,
            $nonce,
            fn(): array => $this->worker->run(self::SCRIPT, self::MARKER, $actorId, 'rrd_remove', $id, ['rrd_id' => $rrdId, 'revision' => $revision], $nonce, 30.0, $this->refusals()),
        );
    }

    #[\Override]
    public function toggleActive(int $actorId, int $id, bool $enable, string $revision): void
    {
        $nonce = bin2hex(random_bytes(16));
        $this->audited(
            $actorId,
            $enable ? 'data_source.enable' : 'data_source.disable',
            (string) $id,
            $nonce,
            fn(): array => $this->worker->run(self::SCRIPT, self::MARKER, $actorId, 'toggle', $id, ['enable' => $enable, 'revision' => $revision], $nonce, 30.0, $this->refusals()),
        );
    }

    #[\Override]
    public function select(int $actorId, string $operation, array $ids): array
    {
        /** @var array<string, mixed> $result */
        $result = $this->worker->run(
            self::SCRIPT,
            self::MARKER,
            $actorId,
            'select',
            0,
            ['operation' => $operation, 'ids' => $ids],
            bin2hex(random_bytes(16)),
            30.0,
            $this->refusals(),
        );

        return $result;
    }

    #[\Override]
    public function apply(int $actorId, string $operation, array $revisions, array $options = []): void
    {
        $nonce = bin2hex(random_bytes(16));
        $target = implode(',', array_keys($revisions));
        $this->audited(
            $actorId,
            'data_source.' . $operation,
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
        } catch (DataSourceAccessDenied $error) {
            LegacyTemplateWorker::audit($this->audit, $nonce, $actorId, $action, self::TARGET_TYPE, $target, 'denied', 'refused');
            throw $error;
        } catch (DataSourceRejected|DataSourceConflict|DataSourceNotFound $error) {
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
            'denied' => static fn(): DataSourceAccessDenied => new DataSourceAccessDenied(false),
            'not_found' => static fn(array $r): DataSourceNotFound => new DataSourceNotFound(is_string($r['message'] ?? null) ? $r['message'] : 'Data Source not found.'),
            'conflict' => static fn(array $r): DataSourceConflict => new DataSourceConflict(is_string($r['message'] ?? null) ? $r['message'] : 'Data Source changed.'),
            'rejected' => static function (array $r): DataSourceRejected {
                $params = [];
                if (is_array($r['parameters'] ?? null)) {
                    foreach ($r['parameters'] as $k => $v) {
                        if (is_string($k) && (is_string($v) || is_int($v))) {
                            $params[$k] = $v;
                        }
                    }
                }

                return new DataSourceRejected(
                    is_string($r['message'] ?? null) ? $r['message'] : 'Invalid Data Source input.',
                    is_string($r['field'] ?? null) ? $r['field'] : null,
                    $params,
                );
            },
        ];
    }
}
