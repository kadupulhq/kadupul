<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Application\Port;

interface UserAdminGateway extends PrincipalEditorGateway
{
    /**
     * @param list<int> $ids
     * @return array{
     *     items: list<array{id: int, name: string, revision: string}>,
     *     realms: array<int, string>,
     *     template_users: array<int, string>
     * }
     */
    public function select(int $actorId, string $operation, array $ids): array;

    /**
     * @param array<int, string> $revisions
     * @param array<string, mixed> $options
     * @return list<array{id: int, name: string, message: string}> the protected accounts that were skipped, each with the reason
     */
    public function apply(int $actorId, string $operation, array $revisions, array $options = []): array;
}
