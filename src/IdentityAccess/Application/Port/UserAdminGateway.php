<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Application\Port;

interface UserAdminGateway
{
    /**
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function find(int $actorId, int $id, string $tab = 'general', array $filters = []): array;

    /** @param array<string, mixed> $data */
    public function saveGeneral(int $actorId, int $id, array $data, ?string $expectedRevision): int;

    /** @param list<int> $realmIds */
    public function saveRealms(int $actorId, int $id, array $realmIds, string $expectedRevision): void;

    /** @param array<string, string> $settings */
    public function saveSettings(int $actorId, int $id, array $settings, string $expectedRevision): void;

    public function updatePolicy(int $actorId, int $id, string $policyColumn, int $policyValue, string $expectedRevision): void;

    /** @param list<int> $itemIds */
    public function changePermissions(int $actorId, int $id, string $permKind, string $operation, array $itemIds, string $expectedRevision): void;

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
     */
    public function apply(int $actorId, string $operation, array $revisions, array $options = []): void;
}
