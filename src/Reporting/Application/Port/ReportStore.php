<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Reporting\Application\Port;

use Kadupul\Reporting\Domain\ReportChanged;
use Kadupul\Reporting\Domain\ReportOperation;

/**
 * Reports and their items in the legacy reports and reports_items tables.
 * Callers authorize the actor for every report they pass.
 */
interface ReportStore
{
    /** @return array<string, mixed>|null the reports row, with its 'revision' */
    public function find(int $id): ?array;

    /**
     * Owner of each report that exists, keyed by report id.
     *
     * @param list<int> $ids
     * @return array<int, int>
     */
    public function owners(array $ids): array;

    /**
     * @param list<int> $ids
     * @return array<int, string> name of each report that exists, keyed by id, in id order
     */
    public function names(array $ids): array;

    /**
     * Inserts a report owned by $ownerId, or updates $id keeping its owner
     * when it still has the revision the form was opened with.
     *
     * @param array<string, int|string> $fields reports columns
     * @throws \InvalidArgumentException when $id names no report
     * @throws ReportChanged when $revision is no longer current
     */
    public function save(?int $id, int $ownerId, array $fields, string $revision = ''): int;

    /** @return list<array<string, mixed>> the report's items in sequence order */
    public function items(int $reportId): array;

    /** @return array<string, mixed>|null the item, with its 'revision', only when it belongs to $reportId */
    public function item(int $reportId, int $itemId): ?array;

    /**
     * Inserts an item at the end of the report, or updates one that belongs
     * to it, then renumbers the report's items from 1.
     *
     * @param array<string, int|string> $fields reports_items columns
     * @throws \InvalidArgumentException when $itemId is not an item of $reportId
     * @throws ReportChanged when the item's $revision is no longer current
     */
    public function saveItem(int $reportId, ?int $itemId, array $fields, string $revision = ''): int;

    /** Swaps the item with its neighbour; false when it is not an item of the report. */
    public function moveItem(int $reportId, int $itemId, bool $up): bool;

    /** False when it is not an item of the report. */
    public function removeItem(int $reportId, int $itemId): bool;

    /**
     * Applies a bulk action, except Send, to reports the caller has authorized.
     *
     * @param list<int> $ids
     * @throws \Kadupul\Reporting\Domain\ReportNameTooLong when a duplicate's name would not fit; nothing is written
     */
    public function apply(ReportOperation $operation, array $ids, int $actorId, string $nameFormat): void;
}
