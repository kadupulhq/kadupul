<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Application\Port;

use Kadupul\Graphing\Domain\DataSourceEdit;

interface DataSourceEditorGateway
{
    /**
     * @param array{site_id: int, host_id: int, template_id: int, profile: int, status: int, orphans: bool, rfilter: string, rows: int, page: int, sort_column: string, sort_direction: string} $filters
     * @return array{header: string, can_create: bool, records: list<array{id: int, name: string, graphs: int, aggregates: int, graph_ids: string, aggregate_ids: string, poller_interval: string, deletable: bool, active: bool, template_name: string}>, has_next: bool, sites: list<array{id: int, name: string}>, devices: list<array{id: int, name: string}>, templates: list<array{id: int, name: string}>, profiles: list<array{id: int, name: string}>}
     */
    public function list(int $actorId, array $filters): array;

    /** @return array<string, mixed> */
    public function find(int $actorId, int $id, int $hostId = 0, int $viewRrd = 0, bool $untemplated = false, bool $debug = false, bool $info = false): array;

    /** @return array{id: int, changed: bool, untemplated_step: bool, host_id: int} */
    public function save(int $actorId, int $id, DataSourceEdit $edit, string $revision): array;

    public function addRrdItem(int $actorId, int $id, string $revision): int;

    public function removeRrdItem(int $actorId, int $id, int $rrdId, string $revision): void;

    public function toggleActive(int $actorId, int $id, bool $enable, string $revision): void;

    /**
     * @param list<int> $ids
     * @return array<string, mixed>
     */
    public function select(int $actorId, string $operation, array $ids): array;

    /**
     * @param array<int, string> $revisions
     * @param array<string, mixed> $options
     */
    public function apply(int $actorId, string $operation, array $revisions, array $options = []): void;
}
