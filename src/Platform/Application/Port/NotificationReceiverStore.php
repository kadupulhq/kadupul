<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Application\Port;

use Kadupul\Platform\Domain\NotificationReceiver;
use Kadupul\Platform\Domain\NotificationReceiverChange;

interface NotificationReceiverStore
{
    /** Bulk actions take at most this many receivers, every one shown on the confirmation page. */
    public const int MAX_SELECTION = 100;

    /** @return array<string, bool|int|string> a new receiver's settings, as legacy prefilled them */
    public function defaults(): array;

    public function find(int $id): ?NotificationReceiver;

    /**
     * Creates the receiver when $id is null; otherwise $revision must match the stored row.
     *
     * @throws \InvalidArgumentException when the change is refused, stale or the receiver is gone
     * @throws \Kadupul\Platform\Application\Query\NotificationReceiverAccessDenied
     */
    public function save(int $actorId, ?int $id, NotificationReceiverChange $change, ?string $revision): int;

    /**
     * @param non-empty-list<int> $ids
     * @return array<int, NotificationReceiver> the selected receivers that exist, by ID
     */
    public function findSelection(array $ids): array;

    /**
     * Deletes (with their notification choices and log), enables or disables
     * receivers whose revisions still match.
     *
     * @param list<int> $ids ascending and distinct
     * @param array<int, string> $revisions
     * @throws \InvalidArgumentException when the selection is invalid, changed or gone
     * @throws \Kadupul\Platform\Application\Query\NotificationReceiverAccessDenied
     */
    public function apply(int $actorId, string $operation, array $ids, array $revisions): void;
}
