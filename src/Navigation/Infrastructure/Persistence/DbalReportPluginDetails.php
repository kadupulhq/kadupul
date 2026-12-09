<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Kadupul\Navigation\Contract\ReportPluginDetails;
use Kadupul\Navigation\Contract\ReportPluginView;
use Kadupul\Navigation\Contract\Administration\ListFilters;
use Kadupul\Navigation\Contract\Management\CatalogPage;
use Kadupul\Navigation\Contract\Management\CatalogParentNotFound;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsAlias(ReportPluginDetails::class)]
final readonly class DbalReportPluginDetails implements ReportPluginDetails
{
    public function __construct(#[Autowire(service: 'doctrine.dbal.web_connection')] private Connection $database) {}

    public function read(ReportPluginView $view, ListFilters $filters, int $parentId, int $viewerId): CatalogPage
    {
        if ($viewerId < 1 || !array_key_exists($filters->sortColumn, $view->columns())) {
            throw new \InvalidArgumentException('Invalid report/plugin context.');
        }
        $parameters = [$parentId];
        if ($view->plugin()) {
            $parent = $this->database->fetchAssociative('SELECT name, directory FROM plugin_config WHERE id = ?', $parameters);
        } else {
            $owner = $view->personal() ? ' AND user_id = ?' : '';
            if ($view->personal()) {
                $parameters[] = $viewerId;
            }
            $parent = $this->database->fetchAssociative('SELECT name FROM reports WHERE id = ?' . $owner, $parameters);
        }
        if ($parent === false) {
            throw new CatalogParentNotFound();
        }
        $owner = $view->personal() ? ' AND report.user_id = ?' : '';
        $source = match ($view) {
            ReportPluginView::AdminSettings, ReportPluginView::MySettings => 'SELECT report.id, report.name, report.user_id AS owner_id,
                report.enabled, report.subject, report.from_name, report.cformat AS custom_format, report.format_file,
                report.attachment_type, report.graph_linked, report.graph_height AS height, report.graph_width AS width,
                report.graph_columns FROM reports report WHERE report.id = ?' . $owner,
            ReportPluginView::AdminSchedule, ReportPluginView::MySchedule => 'SELECT report.id, report.name,
                report.intrvl AS interval_id, report.count AS repeat_count, report.offset AS offset_seconds,
                report.mailtime, report.lastsent FROM reports report WHERE report.id = ?' . $owner,
            // Repeat the owner predicate on the child query, rather than trusting a
            // prior owner lookup after a concurrent report ownership change.
            ReportPluginView::AdminItems, ReportPluginView::MyItems => 'SELECT item.id, item.item_text AS name,
                item.sequence, item.item_type, item.tree_id, item.branch_id, item.tree_cascade,
                item.graph_name_regexp AS graph_expression, item.site_id, item.host_template_id AS template_id,
                item.host_id AS device_id, item.graph_template_id, item.local_graph_id AS graph_id,
                item.timespan, item.align AS alignment, item.font_size FROM reports_items item
                INNER JOIN reports report ON report.id = item.report_id WHERE report.id = ?' . $owner,
            ReportPluginView::PluginSettings => 'SELECT id, name, directory, status, author, version, webpage FROM plugin_config WHERE id = ?',
            ReportPluginView::PluginHooks => 'SELECT id, hook AS name, file, `function` AS callback, status FROM plugin_hooks WHERE name = ?',
            ReportPluginView::PluginRealms => 'SELECT id, display AS name, file FROM plugin_realms WHERE plugin = ?',
            ReportPluginView::PluginChanges => 'SELECT id, `table` AS name, `column` AS column_name, method FROM plugin_db_changes WHERE plugin = ?',
        };
        if ($view->plugin() && $view !== ReportPluginView::PluginSettings) {
            $parameters = [$parent['directory']];
        }
        $records = $this->database->fetchAllAssociative('SELECT listing.* FROM (' . $source . ') listing WHERE COALESCE(listing.name, \'\') LIKE ? ORDER BY listing.`'
            . $filters->sortColumn . '` ' . $filters->sortDirection . ', listing.id ASC'
            . ' LIMIT ' . ($filters->rows + 1) . ' OFFSET ' . (($filters->page - 1) * $filters->rows), [...$parameters, '%' . $filters->filter . '%']);
        return CatalogPage::fromRows($records, $parent['name']);
    }
}
