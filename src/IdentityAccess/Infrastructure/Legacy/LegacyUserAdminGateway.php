<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Legacy;

use Kadupul\IdentityAccess\Application\Port\UserAdminGateway;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Domain\UserAdminConflict;
use Kadupul\IdentityAccess\Domain\UserAdminEdit;
use Kadupul\IdentityAccess\Domain\UserAdminNotFound;
use Kadupul\IdentityAccess\Domain\UserAdminRejected;
use Kadupul\Platform\Contract\LegacyWorkerRunner;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;

#[AsAlias(UserAdminGateway::class)]
final readonly class LegacyUserAdminGateway implements UserAdminGateway
{
    private const string SCRIPT = 'legacy-user-admin.php';
    private const string MARKER = 'KADUPUL_USER_ADMIN_RESULT';
    private const string TARGET_TYPE = 'identity_access.user_admin';

    public function __construct(
        #[Autowire(service: 'kadupul.web_legacy_worker')]
        private LegacyWorkerRunner $worker,
        private AuditTrail $audit,
        private SharedSession $session,
        private RequestStack $requests,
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
        $username = is_string($data['username'] ?? null) ? trim($data['username']) : '';
        $fullName = is_string($data['full_name'] ?? null) ? trim($data['full_name']) : '';
        $email = is_string($data['email_address'] ?? null) ? trim($data['email_address']) : '';

        if ($username === '' || mb_strlen($username, 'UTF-8') > UserAdminEdit::USERNAME_MAX_LENGTH || preg_match(UserAdminEdit::USERNAME_PATTERN, $username) !== 1) {
            throw new UserAdminRejected(
                'Enter a valid User Name (1-%max% allowed characters).',
                'username',
                ['%max%' => UserAdminEdit::USERNAME_MAX_LENGTH],
            );
        }
        if (mb_strlen($fullName, 'UTF-8') > UserAdminEdit::FULL_NAME_MAX_LENGTH) {
            throw new UserAdminRejected(
                'Full Name must not exceed %max% characters.',
                'full_name',
                ['%max%' => UserAdminEdit::FULL_NAME_MAX_LENGTH],
            );
        }
        if (mb_strlen($email, 'UTF-8') > UserAdminEdit::EMAIL_MAX_LENGTH) {
            throw new UserAdminRejected(
                'Email Address must not exceed %max% characters.',
                'email_address',
                ['%max%' => UserAdminEdit::EMAIL_MAX_LENGTH],
            );
        }
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new UserAdminRejected('Enter a valid Email Address.', 'email_address');
        }

        $result = $this->audited($actorId, $id === 0 ? 'user_admin.create' : 'user_admin.save_general', (string) ($id === 0 ? 'new' : $id), 'save_general', [
            'id' => $id,
            'data' => $data + ['username' => $username, 'full_name' => $fullName, 'email_address' => $email],
            'expected_revision' => $expectedRevision,
        ]);

        $savedId = is_int($result['saved_id'] ?? null) ? $result['saved_id'] : 0;
        if ($savedId < 1) {
            throw new \RuntimeException('User save did not return a valid identifier.');
        }

        return $savedId;
    }

    #[\Override]
    public function saveRealms(int $actorId, int $id, array $realmIds, string $expectedRevision): void
    {
        $this->audited($actorId, 'user_admin.save_realms', (string) $id, 'save_realms', [
            'id' => $id,
            'realm_ids' => $realmIds,
            'expected_revision' => $expectedRevision,
        ]);
    }

    #[\Override]
    public function saveSettings(int $actorId, int $id, array $settings, string $expectedRevision): void
    {
        $this->audited($actorId, 'user_admin.save_settings', (string) $id, 'save_settings', [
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
            throw new UserAdminRejected('Select a valid default policy.');
        }

        $this->audited($actorId, 'user_admin.update_policy', (string) $id, 'update_policy', [
            'id' => $id,
            'policy_column' => $policyColumn,
            'policy_value' => $policyValue,
            'expected_revision' => $expectedRevision,
        ]);
    }

    #[\Override]
    public function changePermissions(int $actorId, int $id, string $permKind, string $operation, array $itemIds, string $expectedRevision): void
    {
        if (!in_array($permKind, ['groups', 'graphs', 'devices', 'templates', 'trees'], true)
            || !in_array($operation, ['add', 'remove'], true)
            || $itemIds === []
            || count($itemIds) > UserAdminEdit::MAX_SELECTION) {
            throw new UserAdminRejected('Select between 1 and %max% items.', null, ['%max%' => UserAdminEdit::MAX_SELECTION]);
        }

        $this->audited($actorId, 'user_admin.change_permissions', (string) $id, 'change_permissions', [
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
        if (!in_array($operation, UserAdminEdit::OPERATIONS, true) || $ids === [] || count($ids) > UserAdminEdit::MAX_SELECTION) {
            throw new UserAdminRejected('Invalid User selection.');
        }
        if ($operation === 'copy' && count($ids) > 1) {
            throw new UserAdminRejected('Select a single User to copy.');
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

        $realms = [];
        if (is_array($payload['realms'] ?? null)) {
            foreach ($payload['realms'] as $rk => $rv) {
                if (is_numeric($rk) && is_scalar($rv)) {
                    $realms[(int) $rk] = (string) $rv;
                }
            }
        }

        $templateUsers = [];
        if (is_array($payload['template_users'] ?? null)) {
            foreach ($payload['template_users'] as $uk => $uv) {
                if (is_numeric($uk) && is_scalar($uv)) {
                    $templateUsers[(int) $uk] = (string) $uv;
                }
            }
        }

        return [
            'items' => $items,
            'realms' => $realms,
            'template_users' => $templateUsers,
        ];
    }

    #[\Override]
    public function apply(int $actorId, string $operation, array $revisions, array $options = []): void
    {
        if (!in_array($operation, UserAdminEdit::OPERATIONS, true) || $revisions === [] || count($revisions) > UserAdminEdit::MAX_SELECTION) {
            throw new UserAdminRejected('Invalid User selection.');
        }
        if ($operation === 'copy' && count($revisions) !== 1) {
            throw new UserAdminRejected('Select a single User to copy.');
        }

        $targetId = implode(',', array_map('strval', array_keys($revisions)));
        $auditAction = 'user_admin.' . str_replace('-', '_', $operation);
        $this->audited($actorId, $auditAction, $targetId, 'apply', [
            'operation' => $operation,
            'revisions' => $revisions,
            'options' => $options,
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
        } catch (UserAdminNotFound|UserAdminConflict|UserAdminRejected $error) {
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
        $request = $this->requests->getCurrentRequest();
        $server = [];
        if ($request !== null) {
            foreach (['REMOTE_ADDR', 'HTTP_USER_AGENT'] as $key) {
                $value = $request->server->get($key);
                if (is_string($value) && !str_contains($value, "\0")) {
                    $server[$key] = $value;
                }
            }
            $server['HTTPS'] = $request->isSecure() ? 'on' : 'off';
        }

        $sessionId = '';
        $sessionPath = '';
        if ($write && in_array($action, ['save_general', 'save_settings'], true)) {
            $snapshot = $this->session->read();
            $sessionActor = $snapshot['sess_user_id'] ?? null;
            $currentSessionId = session_id();
            if (($sessionActor === $actorId || $sessionActor === (string) $actorId) && $currentSessionId !== '') {
                $sessionId = $currentSessionId;
                $sessionPath = session_save_path();
            } elseif ($request !== null) {
                throw new \RuntimeException('Administrator session is unavailable.');
            }
        }

        $run = $this->worker->run(self::SCRIPT, self::MARKER, [
            'actor' => $actorId,
            'action' => $action,
            'database' => $write ? 'main' : 'web',
            'session_id' => $sessionId,
            'session_path' => $sessionPath,
            'server' => $server,
            'payload' => $payload,
        ], 30.0);

        /** @var array<string, mixed> $result */
        $result = $run['result'];
        $status = is_string($result['status'] ?? null) ? $result['status'] : '';
        if ($status === 'not_found') {
            throw new UserAdminNotFound(is_string($result['message'] ?? null) && $result['message'] !== '' ? $result['message'] : 'User not found.');
        }
        if ($status === 'conflict') {
            throw new UserAdminConflict(is_string($result['message'] ?? null) && $result['message'] !== '' ? $result['message'] : 'The User changed since you opened this page. Reload before retrying.');
        }
        if ($status === 'rejected') {
            $message = is_string($result['message'] ?? null) && $result['message'] !== '' ? $result['message'] : 'Invalid User request.';
            $field = is_string($result['field'] ?? null) && $result['field'] !== '' ? $result['field'] : null;
            $parameters = [];
            if (is_array($result['parameters'] ?? null)) {
                foreach ($result['parameters'] as $k => $v) {
                    if (is_string($k) && (is_string($v) || is_int($v))) {
                        $parameters[$k] = $v;
                    }
                }
            }
            throw new UserAdminRejected($message, $field, $parameters);
        }
        if (!$run['ok'] || $status !== 'ok') {
            throw new \RuntimeException('User administration worker failed.');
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
