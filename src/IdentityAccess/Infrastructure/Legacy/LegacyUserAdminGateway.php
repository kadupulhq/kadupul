<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Legacy;

use Kadupul\IdentityAccess\Application\Port\UserAdminGateway;
use Kadupul\IdentityAccess\Domain\UserAdminConflict;
use Kadupul\IdentityAccess\Domain\UserAdminEdit;
use Kadupul\IdentityAccess\Domain\UserAdminNotFound;
use Kadupul\IdentityAccess\Domain\UserAdminRejected;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(UserAdminGateway::class)]
final readonly class LegacyUserAdminGateway extends LegacyPrincipalGateway implements UserAdminGateway
{
    private const string SCRIPT = 'legacy-user-admin.php';
    private const string MARKER = 'KADUPUL_USER_ADMIN_RESULT';

    public function __construct(LegacyIdentityWorker $worker)
    {
        parent::__construct($worker, 'user_admin', 'groups', UserAdminEdit::MAX_SELECTION);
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

        return $this->saveRecord(
            $actorId,
            $id,
            $data + ['username' => $username, 'full_name' => $fullName, 'email_address' => $email],
            $expectedRevision,
            'User save did not return a valid identifier.',
        );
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
            'items' => self::selectedItems($payload),
            'realms' => $realms,
            'template_users' => $templateUsers,
        ];
    }

    #[\Override]
    public function apply(int $actorId, string $operation, array $revisions, array $options = []): array
    {
        if (!in_array($operation, UserAdminEdit::OPERATIONS, true) || $revisions === [] || count($revisions) > UserAdminEdit::MAX_SELECTION) {
            throw new UserAdminRejected('Invalid User selection.');
        }
        if ($operation === 'copy' && count($revisions) !== 1) {
            throw new UserAdminRejected('Select a single User to copy.');
        }

        return $this->applyToSelection($actorId, $operation, $revisions, ['options' => $options]);
    }

    /**
     * Only the General and Settings tabs change the administrator's own session,
     * so only they hand it to the worker.
     */
    #[\Override]
    protected function runWorker(int $actorId, string $action, array $payload, bool $write): array
    {
        $server = $this->worker->browserServer();
        $session = $write && in_array($action, ['save_general', 'save_settings'], true)
            ? $this->worker->actorSession($actorId, 'Administrator session is unavailable.')
            : ['session_id' => '', 'session_path' => ''];

        return $this->worker->run(self::SCRIPT, self::MARKER, [
            'actor' => $actorId,
            'action' => $action,
            'database' => $write ? 'main' : 'web',
            ...$session,
            'server' => $server,
            'payload' => $payload,
        ], static fn(string $status, array $result): UserAdminNotFound|UserAdminConflict|UserAdminRejected|null => match ($status) {
            'not_found' => new UserAdminNotFound(LegacyIdentityWorker::message($result, 'User not found.')),
            'conflict' => new UserAdminConflict(LegacyIdentityWorker::message($result, 'The User changed since you opened this page. Reload before retrying.')),
            'rejected' => new UserAdminRejected(LegacyIdentityWorker::message($result, 'Invalid User request.'), LegacyIdentityWorker::field($result), LegacyIdentityWorker::parameters($result)),
            default => null,
        }, 'User administration worker failed.');
    }

    #[\Override]
    protected function rejected(string $message, ?string $field = null, array $parameters = []): UserAdminRejected
    {
        return new UserAdminRejected($message, $field, $parameters);
    }
}
