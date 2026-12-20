<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Application\Port;

use Kadupul\Graphing\Domain\DataTemplateEdit;
use Kadupul\Graphing\Domain\DataTemplateSelection;

/**
 * Reads and changes Data Templates on the primary database in one audited transaction.
 */
interface DataTemplateEditorGateway
{
    /**
     * @return array<mixed>
     * @throws \Kadupul\Graphing\Application\Query\DataTemplateAccessDenied
     * @throws \Kadupul\Graphing\Domain\DataTemplateNotFound
     */
    public function find(int $actorId, int $id, int $viewRrd = 0): array;

    /**
     * @return array{id: int, rrd_id: int}
     * @throws \Kadupul\Graphing\Application\Query\DataTemplateAccessDenied
     * @throws \Kadupul\Graphing\Domain\DataTemplateNotFound
     * @throws \Kadupul\Graphing\Domain\DataTemplateConflict
     * @throws \Kadupul\Graphing\Domain\DataTemplateRejected
     */
    public function save(int $actorId, int $id, DataTemplateEdit $edit, ?string $revision): array;

    /**
     * @return int the newly added RRD item ID
     * @throws \Kadupul\Graphing\Application\Query\DataTemplateAccessDenied
     * @throws \Kadupul\Graphing\Domain\DataTemplateNotFound
     * @throws \Kadupul\Graphing\Domain\DataTemplateConflict
     * @throws \Kadupul\Graphing\Domain\DataTemplateRejected
     */
    public function addRrdItem(int $actorId, int $id, string $revision): int;

    /**
     * @throws \Kadupul\Graphing\Application\Query\DataTemplateAccessDenied
     * @throws \Kadupul\Graphing\Domain\DataTemplateNotFound
     * @throws \Kadupul\Graphing\Domain\DataTemplateConflict
     * @throws \Kadupul\Graphing\Domain\DataTemplateRejected
     */
    public function removeRrdItem(int $actorId, int $id, int $itemId, string $revision): void;

    /**
     * @param list<int> $ids
     * @return array{templates: list<array{id: int, name: string, usage: int, revision: string}>, profiles: array<int|string, string>}
     * @throws \Kadupul\Graphing\Application\Query\DataTemplateAccessDenied
     * @throws \Kadupul\Graphing\Domain\DataTemplateNotFound
     */
    public function select(int $actorId, array $ids): array;

    /**
     * @throws \Kadupul\Graphing\Application\Query\DataTemplateAccessDenied
     * @throws \Kadupul\Graphing\Domain\DataTemplateNotFound
     * @throws \Kadupul\Graphing\Domain\DataTemplateConflict
     * @throws \Kadupul\Graphing\Domain\DataTemplateRejected
     */
    public function delete(int $actorId, DataTemplateSelection $selection): void;

    /**
     * @return list<int>
     * @throws \Kadupul\Graphing\Application\Query\DataTemplateAccessDenied
     * @throws \Kadupul\Graphing\Domain\DataTemplateNotFound
     * @throws \Kadupul\Graphing\Domain\DataTemplateConflict
     * @throws \Kadupul\Graphing\Domain\DataTemplateRejected
     */
    public function duplicate(int $actorId, DataTemplateSelection $selection, string $titleFormat): array;

    /**
     * @throws \Kadupul\Graphing\Application\Query\DataTemplateAccessDenied
     * @throws \Kadupul\Graphing\Domain\DataTemplateNotFound
     * @throws \Kadupul\Graphing\Domain\DataTemplateConflict
     * @throws \Kadupul\Graphing\Domain\DataTemplateRejected
     */
    public function changeProfile(int $actorId, DataTemplateSelection $selection, int $profileId): void;
}
