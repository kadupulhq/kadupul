<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Application\Port;

use Kadupul\Graphing\Domain\AggregateGraphEdit;

interface AggregateGraphEditorGateway
{
    /**
     * @param array{filter: string, template_id: int, rows: int, page: int, sort_column: string, sort_direction: string} $filters
     * @return array{records: list<array{id: int, title: string, template: string, size: string, members: int}>, has_next: bool, templates: list<array{id: int, name: string}>}
     */
    public function list(int $actorId, array $filters): array;

    /**
     * @param array{rfilter: string, matching: bool, rows: int, page: int, sort_column: string, sort_direction: string} $itemFilters
     * @return array<mixed>
     */
    public function find(int $actorId, int $localGraphId, string $tab, array $itemFilters, bool $debug = false): array;

    /**
     * @return array{id: int, changed: bool}
     */
    public function save(int $actorId, int $localGraphId, AggregateGraphEdit $edit, string $revision): array;

    /**
     * @param list<int> $ids
     * @return array<mixed>
     */
    public function select(int $actorId, string $operation, array $ids, int $aggregateId = 0): array;

    /**
     * @param array<int, string> $revisions
     * @param array<string, mixed> $options
     */
    public function apply(int $actorId, string $operation, array $revisions, array $options = []): void;
}
