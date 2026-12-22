<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Application\Port;

interface UserGroupGateway extends PrincipalEditorGateway
{
    /**
     * @param list<int> $ids
     * @return list<array{id: int, name: string, revision: string}>
     */
    public function select(int $actorId, string $operation, array $ids): array;

    /**
     * @param array<int, string> $revisions
     */
    public function apply(int $actorId, string $operation, array $revisions, string $groupPrefix = 'New Group'): void;
}
