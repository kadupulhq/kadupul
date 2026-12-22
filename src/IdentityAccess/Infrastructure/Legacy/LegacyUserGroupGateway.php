<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Legacy;

use Kadupul\IdentityAccess\Application\Port\UserGroupGateway;
use Kadupul\IdentityAccess\Domain\UserGroupConflict;
use Kadupul\IdentityAccess\Domain\UserGroupEdit;
use Kadupul\IdentityAccess\Domain\UserGroupNotFound;
use Kadupul\IdentityAccess\Domain\UserGroupRejected;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(UserGroupGateway::class)]
final readonly class LegacyUserGroupGateway extends LegacyPrincipalGateway implements UserGroupGateway
{
    private const string SCRIPT = 'legacy-user-group-admin.php';
    private const string MARKER = 'KADUPUL_USER_GROUP_RESULT';

    public function __construct(LegacyIdentityWorker $worker)
    {
        parent::__construct($worker, 'user_group', 'members', UserGroupEdit::MAX_SELECTION);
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

        return $this->saveRecord(
            $actorId,
            $id,
            $data + ['name' => $name, 'description' => $description],
            $expectedRevision,
            'User Group save did not return a valid identifier.',
        );
    }

    #[\Override]
    public function select(int $actorId, string $operation, array $ids): array
    {
        if (!in_array($operation, UserGroupEdit::OPERATIONS, true) || $ids === [] || count($ids) > UserGroupEdit::MAX_SELECTION) {
            throw new UserGroupRejected('Invalid User Group selection.');
        }

        return self::selectedItems($this->runWorker($actorId, 'select', [
            'operation' => $operation,
            'ids' => $ids,
        ], false));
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

        $this->applyToSelection($actorId, $operation, $revisions, ['group_prefix' => $trimmedPrefix]);
    }

    /** No group action touches the administrator's session, so the worker is given neither it nor the browser's request. */
    #[\Override]
    protected function runWorker(int $actorId, string $action, array $payload, bool $write): array
    {
        return $this->worker->run(self::SCRIPT, self::MARKER, [
            'actor' => $actorId,
            'action' => $action,
            'database' => $write ? 'main' : 'web',
            'payload' => $payload,
        ], static fn(string $status, array $result): UserGroupNotFound|UserGroupConflict|UserGroupRejected|null => match ($status) {
            'not_found' => new UserGroupNotFound(LegacyIdentityWorker::message($result, 'User Group not found.')),
            'conflict' => new UserGroupConflict(LegacyIdentityWorker::message($result, 'The User Group changed since you opened this page. Reload before retrying.')),
            'rejected' => new UserGroupRejected(LegacyIdentityWorker::message($result, 'Invalid User Group request.'), LegacyIdentityWorker::field($result), LegacyIdentityWorker::parameters($result)),
            default => null,
        }, 'User Group administration worker failed.');
    }

    #[\Override]
    protected function rejected(string $message, ?string $field = null, array $parameters = []): UserGroupRejected
    {
        return new UserGroupRejected($message, $field, $parameters);
    }
}
