<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Application\Port;

use Kadupul\Graphing\Domain\GraphEdit;

interface GraphEditorGateway
{
    /**
     * @param array{site_id: int, host_id: int, template_id: string, source: int, orphans: bool, rfilter: string, local_graph_ids: string, rows: int, page: int, sort_column: string, sort_direction: string} $filters
     * @return array{header: string, can_create: bool, records: list<array{id: int, title: string, source_type: string, source_name: string, size: string}>, has_next: bool, sites: list<array{id: int, name: string}>, devices: list<array{id: int, name: string}>, templates: list<array{id: string, name: string}>, trees: list<array{id: int, name: string}>}
     */
    public function list(int $actorId, array $filters): array;

    /**
     * @param ?bool $locked whether the user locked or unlocked the graph; null leaves it to the installation's setting
     * @return array<string, mixed>
     */
    public function find(int $actorId, int $id, int $hostId = 0, bool $untemplated = false, ?bool $locked = null, bool $debug = false): array;

    /** @return array{id: int, changed: bool, untemplated_step: bool, host_id: int} */
    public function save(int $actorId, int $id, GraphEdit $edit, string $revision): array;

    /** @return array<string, mixed> */
    public function findItem(int $actorId, int $graphId, int $itemId = 0, int $hostFilter = -1, int $dataTemplateFilter = -1): array;

    /** @param array<string, mixed> $itemPayload */
    public function saveItem(int $actorId, int $graphId, int $itemId, array $itemPayload, string $revision): int;

    public function moveItem(int $actorId, int $graphId, int $itemId, string $direction, string $revision): void;

    public function removeItem(int $actorId, int $graphId, int $itemId, string $revision): void;

    /** @return list<array{id: int, label: string}> */
    public function itemDataSources(int $actorId, int $hostFilter, int $dataTemplateFilter, int $currentTaskItemId = 0): array;

    /**
     * @param list<int> $ids
     * @return array<string, mixed>
     */
    public function select(int $actorId, string $operation, array $ids, int $treeId = 0): array;

    /**
     * @param array<int, string> $revisions
     * @param array<string, mixed> $options
     * @return array{aggregate_graph_id?: int}
     */
    public function apply(int $actorId, string $operation, array $revisions, array $options = []): array;
}
