<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Application\Port;

use Kadupul\IdentityAccess\Domain\UserDomainEdit;
use Kadupul\IdentityAccess\Domain\UserDomainEditorState;

interface UserDomainStore
{
    public function find(int $id): UserDomainEditorState;

    public function save(int $actorId, int $id, UserDomainEdit $edit, ?string $expectedRevision): int;

    /**
     * @param list<int> $ids
     * @return list<array{id: int, name: string, revision: string}>
     */
    public function select(string $operation, array $ids): array;

    /**
     * @param array<int, string> $revisions
     */
    public function apply(int $actorId, string $operation, array $revisions, string $titleFormat = ''): void;
}
