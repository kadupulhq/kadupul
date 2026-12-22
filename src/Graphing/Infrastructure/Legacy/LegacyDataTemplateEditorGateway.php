<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Legacy;

use Kadupul\Graphing\Application\Port\DataTemplateEditorGateway;
use Kadupul\Graphing\Application\Query\DataTemplateAccessDenied;
use Kadupul\Graphing\Domain\DataTemplateConflict;
use Kadupul\Graphing\Domain\DataTemplateEdit;
use Kadupul\Graphing\Domain\DataTemplateNotFound;
use Kadupul\Graphing\Domain\DataTemplateRejected;
use Kadupul\Graphing\Domain\DataTemplateSelection;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\Platform\Contract\DatabaseConnection;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsAlias(DataTemplateEditorGateway::class)]
final readonly class LegacyDataTemplateEditorGateway implements DataTemplateEditorGateway
{
    public const string MARKER = 'KADUPUL_DATA_TEMPLATE_RESULT';
    private const float TIMEOUT = 60.0;
    private const float LONG_TIMEOUT = 3600.0;

    private LegacyTemplateWorker $worker;

    public function __construct(
        DatabaseConnection $database,
        private AuditTrail $audit,
        #[Autowire('%kernel.project_dir%')]
        string $projectDir,
        private float $timeout = self::TIMEOUT,
    ) {
        $this->worker = new LegacyTemplateWorker($database, $projectDir);
    }

    #[\Override]
    public function find(int $actorId, int $id, int $viewRrd = 0): array
    {
        $result = $this->run($actorId, 'find', $id, ['view_rrd' => $viewRrd], bin2hex(random_bytes(16)));
        $template = $result['template'] ?? null;
        $revision = $result['revision'] ?? null;
        $matches = $id === 0
            ? $template === null
            : (is_array($template) && ($template['id'] ?? null) === $id && is_string($template['name'] ?? null));
        if (!$matches || !is_string($revision) || preg_match($id > 0 ? '/\A[a-f0-9]{64}\z/D' : '/\A\z/D', $revision) !== 1) {
            throw new \RuntimeException('Data Template could not be verified.');
        }

        return $result;
    }

    #[\Override]
    public function save(int $actorId, int $id, DataTemplateEdit $edit, ?string $revision): array
    {
        $nonce = bin2hex(random_bytes(16));
        $target = $id > 0 ? (string) $id : 'new';
        $outcome = [AuditEvent::ALLOWED, AuditEvent::FAILED];
        try {
            $result = $this->run($actorId, 'save', $id, [
                'settings' => $edit->toArray(),
                'revision' => $revision,
            ], $nonce, self::LONG_TIMEOUT);
            $saved = $result['id'] ?? null;
            $rrdId = $result['rrd_id'] ?? null;
            if (!is_int($saved) || $saved < 1 || ($id > 0 && $saved !== $id) || !is_int($rrdId) || $rrdId < 1) {
                throw new \RuntimeException('Save outcome is unknown. Reload before retrying.');
            }
            $target = (string) $saved;
            $outcome[1] = AuditEvent::SUCCEEDED;

            return ['id' => $saved, 'rrd_id' => $rrdId];
        } catch (DataTemplateAccessDenied $error) {
            $outcome = [AuditEvent::DENIED, AuditEvent::DENIED];
            throw $error;
        } finally {
            $this->record($nonce, $actorId, 'data-template.save', $target, ...$outcome);
        }
    }

    #[\Override]
    public function addRrdItem(int $actorId, int $id, string $revision): int
    {
        $nonce = bin2hex(random_bytes(16));
        $outcome = [AuditEvent::ALLOWED, AuditEvent::FAILED];
        try {
            $result = $this->run($actorId, 'rrd_add', $id, ['revision' => $revision], $nonce, self::LONG_TIMEOUT);
            $rrdId = $result['rrd_id'] ?? null;
            if (!is_int($rrdId) || $rrdId < 1) {
                throw new \RuntimeException('Item add outcome is unknown. Reload before retrying.');
            }
            $outcome[1] = AuditEvent::SUCCEEDED;

            return $rrdId;
        } catch (DataTemplateAccessDenied $error) {
            $outcome = [AuditEvent::DENIED, AuditEvent::DENIED];
            throw $error;
        } finally {
            $this->record($nonce, $actorId, 'data-template.rrd-add', (string) $id, ...$outcome);
        }
    }

    #[\Override]
    public function removeRrdItem(int $actorId, int $id, int $itemId, string $revision): void
    {
        $nonce = bin2hex(random_bytes(16));
        $outcome = [AuditEvent::ALLOWED, AuditEvent::FAILED];
        try {
            $result = $this->run($actorId, 'rrd_remove', $id, ['item' => $itemId, 'revision' => $revision], $nonce, self::LONG_TIMEOUT);
            if (($result['item'] ?? null) !== $itemId) {
                throw new \RuntimeException('Item remove outcome is unknown. Reload before retrying.');
            }
            $outcome[1] = AuditEvent::SUCCEEDED;
        } catch (DataTemplateAccessDenied $error) {
            $outcome = [AuditEvent::DENIED, AuditEvent::DENIED];
            throw $error;
        } finally {
            $this->record($nonce, $actorId, 'data-template.rrd-remove', $id . ':' . $itemId, ...$outcome);
        }
    }

    #[\Override]
    public function select(int $actorId, array $ids): array
    {
        $result = $this->run($actorId, 'select', 0, ['ids' => $ids], bin2hex(random_bytes(16)));
        $rows = $result['templates'] ?? null;
        $rawProfiles = $result['profiles'] ?? null;
        if (!is_array($rows) || !array_is_list($rows) || count($rows) !== count($ids) || !is_array($rawProfiles)) {
            throw new \RuntimeException('Data Templates could not be verified.');
        }
        $templates = [];
        foreach ($rows as $index => $row) {
            if (!is_array($row) || ($row['id'] ?? null) !== $ids[$index] || !is_string($row['name'] ?? null)
                || !is_int($row['usage'] ?? null) || $row['usage'] < 0
                || !is_string($row['revision'] ?? null) || preg_match('/\A[a-f0-9]{64}\z/D', $row['revision']) !== 1) {
                throw new \RuntimeException('Data Templates could not be verified.');
            }
            $templates[] = [
                'id' => $row['id'],
                'name' => $row['name'],
                'usage' => $row['usage'],
                'revision' => $row['revision'],
            ];
        }
        $profiles = [];
        foreach ($rawProfiles as $profileId => $name) {
            if (!is_string($name)) {
                throw new \RuntimeException('Data Source Profiles could not be verified.');
            }
            $profiles[(string) $profileId] = $name;
        }

        return ['templates' => $templates, 'profiles' => $profiles];
    }

    #[\Override]
    public function delete(int $actorId, DataTemplateSelection $selection): void
    {
        $this->change($actorId, 'delete', $selection, ['revisions' => $selection->revisions], static fn(array $result): array => $result);
    }

    #[\Override]
    public function duplicate(int $actorId, DataTemplateSelection $selection, string $titleFormat): array
    {
        return $this->change($actorId, 'duplicate', $selection, [
            'revisions' => $selection->revisions,
            'title_format' => $titleFormat,
        ], static function (array $result) use ($selection): array {
            $created = $result['ids'] ?? null;
            if (!is_array($created) || !array_is_list($created) || count($created) !== count($selection->ids())) {
                throw new \RuntimeException('Duplicate outcome is unknown. Reload before retrying.');
            }
            foreach ($created as $newId) {
                if (!is_int($newId) || $newId < 1) {
                    throw new \RuntimeException('Duplicate outcome is unknown. Reload before retrying.');
                }
            }

            return $created;
        });
    }

    #[\Override]
    public function changeProfile(int $actorId, DataTemplateSelection $selection, int $profileId): void
    {
        $this->change($actorId, 'change_profile', $selection, [
            'revisions' => $selection->revisions,
            'profile_id' => $profileId,
        ], static fn(array $result): array => $result);
    }

    /**
     * @template T of array<mixed>
     * @param array<string, mixed> $payload
     * @param \Closure(array<mixed>): T $verify reads the answer, and throws when it does not prove the change
     * @return T
     */
    private function change(int $actorId, string $action, DataTemplateSelection $selection, array $payload, \Closure $verify): array
    {
        $nonce = bin2hex(random_bytes(16));
        $outcome = [AuditEvent::ALLOWED, AuditEvent::FAILED];
        try {
            $result = $verify($this->run($actorId, $action, 0, $payload, $nonce, self::LONG_TIMEOUT));
            $outcome[1] = AuditEvent::SUCCEEDED;

            return $result;
        } catch (DataTemplateAccessDenied $error) {
            $outcome = [AuditEvent::DENIED, AuditEvent::DENIED];
            throw $error;
        } finally {
            foreach ($selection->ids() as $id) {
                $this->record($nonce, $actorId, 'data-template.' . str_replace('_', '-', $action), (string) $id, ...$outcome);
            }
        }
    }

    private function record(string $nonce, int $actorId, string $action, string $target, string $decision, string $outcome): void
    {
        LegacyTemplateWorker::audit($this->audit, $nonce, $actorId, $action, 'data-template', $target, $decision, $outcome);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<mixed>
     */
    private function run(int $actorId, string $action, int $id, array $payload, string $nonce, ?float $timeout = null): array
    {
        return $this->worker->run('legacy-data-template-editor.php', self::MARKER, $actorId, $action, $id, $payload, $nonce, $timeout ?? $this->timeout, [
            'denied' => static fn(): \Throwable => new DataTemplateAccessDenied(false),
            'conflict' => static fn(): \Throwable => new DataTemplateConflict('The Data Templates changed since you opened this page. Reload before retrying.'),
            'not_found' => static fn(array $result): \Throwable => new DataTemplateNotFound(LegacyTemplateWorker::message($result, 'Data Template not found.')),
            'invalid' => static fn(array $result): \Throwable => new DataTemplateRejected(LegacyTemplateWorker::message($result, 'Invalid command.'), LegacyTemplateWorker::parameters($result), LegacyTemplateWorker::field($result)),
        ]);
    }
}
