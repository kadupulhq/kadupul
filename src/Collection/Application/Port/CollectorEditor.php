<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Collection\Application\Port;

use Kadupul\Collection\Domain\CollectorAddresses;
use Kadupul\Collection\Domain\CollectorChange;
use Kadupul\Collection\Domain\CollectorRecord;

/**
 * The poller table writes pollers.php made. Every write runs on the primary
 * collector in one audited transaction that rechecks the actor.
 */
interface CollectorEditor
{
    /** Bulk actions take at most this many collectors, every one shown on the confirmation page. */
    public const int MAX_SELECTION = 100;

    public function find(int $id): ?CollectorRecord;

    /**
     * @param non-empty-list<int> $ids
     * @return array<int, CollectorRecord> the selected collectors that exist, by ID
     */
    public function findSelection(array $ids): array;

    /**
     * Saves the collector unless its hostname or database host is used by another one.
     *
     * @throws \InvalidArgumentException with a message naming the refusal
     * @throws \Kadupul\Collection\Application\Query\CollectorAccessDenied
     */
    public function save(int $actorId, int $id, CollectorChange $change, string $revision, CollectorAddresses $hostname, ?CollectorAddresses $databaseHost): void;

    /**
     * Applies delete, disable, enable or clear-statistics to the selection.
     * Deleting maps the collectors' devices and work back to the primary collector.
     *
     * @param list<int> $ids ascending and distinct
     * @param array<int, string> $revisions
     * @return bool false when the change committed but a follow-up step (discovery reassignment or the log line) failed
     * @throws \InvalidArgumentException when the selection changed or contains the primary collector where that is refused
     */
    public function apply(int $actorId, string $operation, array $ids, array $revisions): bool;

    /**
     * MySQL time zone names containing the term, as the old autocomplete returned them.
     *
     * @param ?int $limit null for the autocomplete_rows setting
     * @return list<string>
     */
    public function timezones(string $term, ?int $limit = null): array;

    /** The stored password, for a connection test whose password field was left blank. */
    public function storedPassword(int $id): ?string;
}
