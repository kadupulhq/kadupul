<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Legacy;

use Kadupul\IdentityAccess\Application\Port\UserGroupGateway;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Domain\UserGroupConflict;
use Kadupul\IdentityAccess\Domain\UserGroupEdit;
use Kadupul\IdentityAccess\Domain\UserGroupNotFound;
use Kadupul\IdentityAccess\Domain\UserGroupRejected;
use Kadupul\Platform\Contract\LegacyWorkerRunner;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsAlias(UserGroupGateway::class)]
final readonly class LegacyUserGroupGateway implements UserGroupGateway
{
    private const string SCRIPT = 'legacy-user-group-admin.php';
    private const string MARKER = 'KADUPUL_USER_GROUP_RESULT';
    private const string TARGET_TYPE = 'identity_access.user_group';

    public function __construct(
        #[Autowire(service: 'kadupul.web_legacy_worker')]
        private LegacyWorkerRunner $worker,
        private AuditTrail $audit,
    ) {}

    #[\Override]
    public function find(int $actorId, int $id, string $tab = 'general', array $filters = []): array
    {
        return $this->runWorker($actorId, 'find', [
            'id' => $id,
            'tab' => $tab,
            'filters' => $filters,
        ], false);
    }

    #[\Override]
    public function saveGeneral(int $actorId, int $id, array $data, ?string $expectedRevision): int
    {
        $name = is_string($data['name'] ?? null) ? trim($data['name']) : '';
        $description = is_string($data['description'] ?? null) ? trim($data['description']) : '';

        if ($name === '' || mb_strlen($name, 'UTF-8') > UserGroupEdit::NAME_MAX_LENGTH || preg_match(UserGroupEdit::NAME_PATTERN, $name) !== 1) {
            throw new UserGroupRejected(
                'Enter a valid Group Name (1-%max% allowed characters).',
                'name',
                ['%max%' => UserGroupEdit::NAME_MAX_LENGTH],
            );
        }
        if (mb_strlen($description, 'UTF-8') > UserGroupEdit::DESCRIPTION_MAX_LENGTH) {
            throw new UserGroupRejected(
                'Group Description must not exceed %max% characters.',
                'description',
                ['%max%' => UserGroupEdit::DESCRIPTION_MAX_LENGTH],
            );
        }

        $result = $this->audited($actorId, $id === 0 ? 'user_group.create' : 'user_group.save_general', (string) ($id === 0 ? 'new' : $id), 'save_general', [
            'id' => $id,
            'data' => $data + ['name' => $name, 'description' => $description],
            'expected_revision' => $expectedRevision,
        ]);

        $savedId = is_int($result['saved_id'] ?? null) ? $result['saved_id'] : 0;
        if ($savedId < 1) {
            throw new \RuntimeException('User Group save did not return a valid identifier.');
        }

        return $savedId;
    }

    #[\Override]
    public function saveRealms(int $actorId, int $id, array $realmIds, string $expectedRevision): void
    {
        $this->audited($actorId, 'user_group.save_realms', (string) $id, 'save_realms', [
            'id' => $id,
            'realm_ids' => $realmIds,
            'expected_revision' => $expectedRevision,
        ]);
    }

    #[\Override]
    public function saveSettings(int $actorId, int $id, array $settings, string $expectedRevision): void
    {
        $this->audited($actorId, 'user_group.save_settings', (string) $id, 'save_settings', [
            'id' => $id,
            'settings' => $settings,
            'expected_revision' => $expectedRevision,
        ]);
    }

    #[\Override]
    public function updatePolicy(int $actorId, int $id, string $policyColumn, int $policyValue, string $expectedRevision): void
    {
        if (!in_array($policyColumn, ['policy_graphs', 'policy_trees', 'policy_hosts', 'policy_graph_templates'], true)
            || !in_array($policyValue, [1, 2], true)) {
            throw new UserGroupRejected('Select a valid default policy.');
        }

        $this->audited($actorId, 'user_group.update_policy', (string) $id, 'update_policy', [
            'id' => $id,
            'policy_column' => $policyColumn,
            'policy_value' => $policyValue,
            'expected_revision' => $expectedRevision,
        ]);
    }

    #[\Override]
    public function changePermissions(int $actorId, int $id, string $permKind, string $operation, array $itemIds, string $expectedRevision): void
    {
        if (!in_array($permKind, ['members', 'graphs', 'devices', 'templates', 'trees'], true)
            || !in_array($operation, ['add', 'remove'], true)
            || $itemIds === []
            || count($itemIds) > UserGroupEdit::MAX_SELECTION) {
            throw new UserGroupRejected('Select between 1 and %max% items.', null, ['%max%' => UserGroupEdit::MAX_SELECTION]);
        }

        $this->audited($actorId, 'user_group.change_permissions', (string) $id, 'change_permissions', [
            'id' => $id,
            'perm_kind' => $permKind,
            'operation' => $operation,
            'item_ids' => $itemIds,
            'expected_revision' => $expectedRevision,
        ]);
    }

    #[\Override]
    public function select(int $actorId, string $operation, array $ids): array
    {
        if (!in_array($operation, UserGroupEdit::OPERATIONS, true) || $ids === [] || count($ids) > UserGroupEdit::MAX_SELECTION) {
            throw new UserGroupRejected('Invalid User Group selection.');
        }

        $payload = $this->runWorker($actorId, 'select', [
            'operation' => $operation,
            'ids' => $ids,
        ], false);

        $items = [];
        if (is_array($payload['items'] ?? null)) {
            foreach ($payload['items'] as $item) {
                if (is_array($item) && is_int($item['id'] ?? null) && is_string($item['revision'] ?? null)) {
                    $items[] = [
                        'id' => $item['id'],
                        'name' => is_scalar($item['name'] ?? null) ? (string) $item['name'] : '',
                        'revision' => $item['revision'],
                    ];
                }
            }
        }

        return $items;
    }

    #[\Override]
    public function apply(int $actorId, string $operation, array $revisions, string $groupPrefix = 'New Group'): void
    {
        if (!in_array($operation, UserGroupEdit::OPERATIONS, true) || $revisions === [] || count($revisions) > UserGroupEdit::MAX_SELECTION) {
            throw new UserGroupRejected('Invalid User Group selection.');
        }
        $trimmedPrefix = trim($groupPrefix);
        if ($operation === 'copy') {
            $maxSuffixLen = strlen(' ' . count($revisions));
            if ($trimmedPrefix === '' || mb_strlen($trimmedPrefix, 'UTF-8') + $maxSuffixLen > UserGroupEdit::NAME_MAX_LENGTH || preg_match(UserGroupEdit::NAME_PATTERN, $trimmedPrefix . ' 1') !== 1) {
                throw new UserGroupRejected(
                    'The copied Group Name must not exceed 20 characters, including the numeric suffix.',
                    'group_prefix',
                );
            }
        }

        $targetId = implode(',', array_map('strval', array_keys($revisions)));
        $this->audited($actorId, 'user_group.' . $operation, $targetId, 'apply', [
            'operation' => $operation,
            'revisions' => $revisions,
            'group_prefix' => $trimmedPrefix,
        ]);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function audited(int $actorId, string $auditAction, string $targetId, string $workerAction, array $payload): array
    {
        $correlationId = bin2hex(random_bytes(16));
        try {
            $result = $this->runWorker($actorId, $workerAction, $payload, true);
            $actualTarget = is_int($result['saved_id'] ?? null) && $result['saved_id'] > 0
                ? (string) $result['saved_id']
                : $targetId;
            $this->recordAudit($correlationId, $actorId, $auditAction, $actualTarget, AuditEvent::ALLOWED, AuditEvent::SUCCEEDED);

            return $result;
        } catch (UserGroupNotFound|UserGroupConflict|UserGroupRejected $error) {
            $this->recordAudit($correlationId, $actorId, $auditAction, $targetId, AuditEvent::DENIED, AuditEvent::DENIED);
            throw $error;
        } catch (\Throwable $error) {
            $this->recordAudit($correlationId, $actorId, $auditAction, $targetId, AuditEvent::ALLOWED, AuditEvent::FAILED);
            throw $error;
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function runWorker(int $actorId, string $action, array $payload, bool $write): array
    {
        $run = $this->worker->run(self::SCRIPT, self::MARKER, [
            'actor' => $actorId,
            'action' => $action,
            'database' => $write ? 'main' : 'web',
            'payload' => $payload,
        ], 30.0);

        /** @var array<string, mixed> $result */
        $result = $run['result'];
        $status = is_string($result['status'] ?? null) ? $result['status'] : '';
        if ($status === 'not_found') {
            throw new UserGroupNotFound(is_string($result['message'] ?? null) && $result['message'] !== '' ? $result['message'] : 'User Group not found.');
        }
        if ($status === 'conflict') {
            throw new UserGroupConflict(is_string($result['message'] ?? null) && $result['message'] !== '' ? $result['message'] : 'The User Group changed since you opened this page. Reload before retrying.');
        }
        if ($status === 'rejected') {
            $message = is_string($result['message'] ?? null) && $result['message'] !== '' ? $result['message'] : 'Invalid User Group request.';
            $field = is_string($result['field'] ?? null) && $result['field'] !== '' ? $result['field'] : null;
            $parameters = [];
            if (is_array($result['parameters'] ?? null)) {
                foreach ($result['parameters'] as $k => $v) {
                    if (is_string($k) && (is_string($v) || is_int($v))) {
                        $parameters[$k] = $v;
                    }
                }
            }
            throw new UserGroupRejected($message, $field, $parameters);
        }
        if (!$run['ok'] || $status !== 'ok') {
            throw new \RuntimeException('User Group administration worker failed.');
        }

        return $result;
    }

    private function recordAudit(string $correlationId, int $actorId, string $action, string $targetId, string $decision, string $outcome): void
    {
        try {
            $this->audit->record(new AuditEvent($correlationId, $actorId, $action, self::TARGET_TYPE, $targetId, $decision, $outcome));
        } catch (\Throwable) {
        }
    }
}
