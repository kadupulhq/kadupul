<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Reporting\Application\Port;

use Kadupul\Reporting\Domain\ReportScope;

/**
 * The legacy report generator and the permission-filtered choice lists,
 * which run in the isolated browser worker as the signed-in user.
 */
interface ReportEngine
{
    /** The report as legacy rendered it for the Preview tab. */
    public function preview(ReportScope $scope, int $actorId, int $reportId): string;

    /** @return list<string> the next 14 scheduled sends, formatted as the Events tab showed them */
    public function events(ReportScope $scope, int $actorId, int $reportId): array;

    /**
     * Sends each report now. Legacy sent only reports the actor owns.
     *
     * @param list<int> $reportIds
     * @return list<array{report: int, sent: bool, message: string}>
     */
    public function send(ReportScope $scope, int $actorId, array $reportIds): array;

    /**
     * The item fields whose ids the actor may not choose, checked with the
     * same permission rules as the pickers; -1 and 0 are always accepted.
     *
     * @param array<'tree_id'|'branch_id'|'site_id'|'host_template_id'|'host_id'|'graph_template_id'|'local_graph_id', int> $ids
     * @return list<string>
     */
    public function rejectedItemFields(ReportScope $scope, int $actorId, array $ids): array;

    /**
     * For each item of the report, the stored tree, branch, device, graph
     * template and graph ids the actor may no longer see.
     * @return array<int, list<'tree_id'|'branch_id'|'host_id'|'graph_template_id'|'local_graph_id'>>
     */
    public function hiddenItemFields(ReportScope $scope, int $actorId, int $reportId): array;

    /**
     * The trees, sites and device templates the item form offers, the
     * branches of $treeId, and the names of the item's device, graph template
     * and graph.
     *
     * @param array{host_id: int, graph_template_id: int, local_graph_id: int} $selected
     * @return array{tree_id: int, trees: array<int, string>, branches: array<int, string>, sites: array<int, string>, device_templates: array<int, string>, labels: array{host_id: string, graph_template_id: string, local_graph_id: string}}
     */
    public function itemChoices(ReportScope $scope, int $actorId, int $treeId, array $selected): array;

    /**
     * Devices, graph templates, graphs or tree branches the actor may see.
     *
     * @param 'hosts'|'graph-templates'|'graphs'|'branches' $kind
     * @param array<string, int> $filters site_id, host_id, host_template_id, graph_template_id or tree_id
     * @return list<array{id: int, label: string}>
     */
    public function options(ReportScope $scope, int $actorId, string $kind, string $term, array $filters): array;
}
