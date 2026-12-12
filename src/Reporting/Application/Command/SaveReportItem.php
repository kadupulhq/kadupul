<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Reporting\Application\Command;

use Kadupul\Reporting\Application\Port\ReportStore;
use Kadupul\Reporting\Domain\ReportChoices;

/** The report item save of reports_form_save(). */
final readonly class SaveReportItem
{
    public function __construct(private ReportStore $store) {}

    /**
     * @param array{item_type: int, tree_id: int, branch_id: int, tree_cascade: bool, graph_name_regexp: string, site_id: int, host_template_id: int, host_id: int, graph_template_id: int, local_graph_id: int, timespan: int, item_text: string, align: int, font_size: int, revision?: string} $data
     */
    public function __invoke(int $reportId, ?int $itemId, array $data): int
    {
        $revision = $data['revision'] ?? '';
        $fields = $data;
        unset($fields['revision']);
        $fields['tree_cascade'] = $data['tree_cascade'] ? 'on' : '';
        // The form cleared the fixed text when a graph or device item was chosen.
        if (in_array($data['item_type'], [ReportChoices::ITEM_GRAPH, ReportChoices::ITEM_DEVICE], true)) {
            $fields['item_text'] = '';
        }
        return $this->store->saveItem($reportId, $itemId, $fields, $revision);
    }
}
