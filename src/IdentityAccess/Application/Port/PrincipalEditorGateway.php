<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Application\Port;

/**
 * What editing a user and editing a user group have in common. Every write names
 * the revision the administrator saw, except the one that creates the record.
 */
interface PrincipalEditorGateway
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
     * Gives a plugin the form that it posted to the old page.
     *
     * @param int $id the user or user group the form names, or 0
     * @param array<mixed> $query
     * @param array<mixed> $post
     */
    public function submitPluginForm(int $actorId, int $id, array $query, array $post): void;
}
