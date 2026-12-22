<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Legacy;

use Kadupul\IdentityAccess\Application\Port\PrincipalEditorGateway;
use Kadupul\IdentityAccess\Domain\EditRejected;

/** The part of the user and user group gateways that differs only in the worker it runs and the names it audits. */
abstract readonly class LegacyPrincipalGateway implements PrincipalEditorGateway
{
    /**
     * @param string $auditPrefix also the last part of the audited target type
     * @param string $membership the permission kind that joins users and groups
     */
    public function __construct(
        protected LegacyIdentityWorker $worker,
        private string $auditPrefix,
        private string $membership,
        private int $maxSelection,
    ) {}

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    abstract protected function runWorker(int $actorId, string $action, array $payload, bool $write): array;

    /** @param array<string, int|string> $parameters */
    abstract protected function rejected(string $message, ?string $field = null, array $parameters = []): EditRejected;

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
    public function saveRealms(int $actorId, int $id, array $realmIds, string $expectedRevision): void
    {
        $this->audited($actorId, 'save_realms', (string) $id, 'save_realms', [
            'id' => $id,
            'realm_ids' => $realmIds,
            'expected_revision' => $expectedRevision,
        ]);
    }

    #[\Override]
    public function saveSettings(int $actorId, int $id, array $settings, string $expectedRevision): void
    {
        $this->audited($actorId, 'save_settings', (string) $id, 'save_settings', [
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
            throw $this->rejected('Select a valid default policy.');
        }

        $this->audited($actorId, 'update_policy', (string) $id, 'update_policy', [
            'id' => $id,
            'policy_column' => $policyColumn,
            'policy_value' => $policyValue,
            'expected_revision' => $expectedRevision,
        ]);
    }

    #[\Override]
    public function changePermissions(int $actorId, int $id, string $permKind, string $operation, array $itemIds, string $expectedRevision): void
    {
        if (!in_array($permKind, [$this->membership, 'graphs', 'devices', 'templates', 'trees'], true)
            || !in_array($operation, ['add', 'remove'], true)
            || $itemIds === []
            || count($itemIds) > $this->maxSelection) {
            throw $this->rejected('Select between 1 and %max% items.', null, ['%max%' => $this->maxSelection]);
        }

        $this->audited($actorId, 'change_permissions', (string) $id, 'change_permissions', [
            'id' => $id,
            'perm_kind' => $permKind,
            'operation' => $operation,
            'item_ids' => $itemIds,
            'expected_revision' => $expectedRevision,
        ]);
    }

    #[\Override]
    public function submitPluginForm(int $actorId, int $id, array $query, array $post): void
    {
        $this->audited($actorId, 'plugin_save', $id === 0 ? 'new' : (string) $id, 'plugin_save', ['id' => $id, 'query' => $query, 'post' => $post]);
    }

    /**
     * Saves the General tab, after the caller has checked its fields.
     *
     * @param array<string, mixed> $data
     * @param string $unidentified the error for a save that returns no id
     */
    protected function saveRecord(int $actorId, int $id, array $data, ?string $expectedRevision, string $unidentified): int
    {
        $result = $this->audited($actorId, $id === 0 ? 'create' : 'save_general', $id === 0 ? 'new' : (string) $id, 'save_general', [
            'id' => $id,
            'data' => $data,
            'expected_revision' => $expectedRevision,
        ]);

        $savedId = is_int($result['saved_id'] ?? null) ? $result['saved_id'] : 0;
        if ($savedId < 1) {
            throw new \RuntimeException($unidentified);
        }

        return $savedId;
    }

    /**
     * @param array<string, mixed> $payload the worker's answer to a select
     * @return list<array{id: int, name: string, revision: string}>
     */
    protected static function selectedItems(array $payload): array
    {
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

    /**
     * @param array<int, string> $revisions
     * @param array<string, mixed> $options what the operation needs besides the selection
     * @return list<array{id: int, name: string, message: string}> the records that the worker left as they were
     */
    protected function applyToSelection(int $actorId, string $operation, array $revisions, array $options): array
    {
        return LegacyIdentityWorker::skipped($this->audited($actorId, str_replace('-', '_', $operation), array_map(strval(...), array_keys($revisions)), 'apply', [
            'operation' => $operation,
            'revisions' => $revisions,
        ] + $options));
    }

    /**
     * @param string|list<string> $targetIds
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function audited(int $actorId, string $auditAction, string|array $targetIds, string $workerAction, array $payload): array
    {
        return $this->worker->audited(
            $actorId,
            $this->auditPrefix . '.' . $auditAction,
            'identity_access.' . $this->auditPrefix,
            $targetIds,
            fn(): array => $this->runWorker($actorId, $workerAction, $payload, true),
        );
    }
}
