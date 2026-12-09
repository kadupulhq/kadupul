<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Kadupul\Navigation\Contract\FunctionReferences;
use Kadupul\Navigation\Contract\FunctionReferenceView;
use Kadupul\Navigation\Contract\Administration\ListFilters;
use Kadupul\Navigation\Contract\Administration\ListScreen;
use Kadupul\Navigation\Contract\Management\CatalogPage;
use Kadupul\Navigation\Contract\Management\CatalogParentNotFound;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsAlias(FunctionReferences::class)]
final readonly class DbalFunctionReferences implements FunctionReferences
{
    /** The table that holds each owner screen's record. */
    private const array OWNERS = [
        ListScreen::DeviceTemplates->value => 'host_template',
        ListScreen::DataTemplates->value => 'data_template',
        ListScreen::GraphTemplates->value => 'graph_templates',
        ListScreen::DataQueries->value => 'snmp_query',
        ListScreen::AggregateTemplates->value => 'aggregate_graph_templates',
    ];

    public function __construct(#[Autowire(service: 'doctrine.dbal.web_connection')] private Connection $database) {}

    public function read(FunctionReferenceView $view, ListFilters $filters, int $parentId): CatalogPage
    {
        if (!array_key_exists($filters->sortColumn, $view->columns())) {
            throw new \InvalidArgumentException('Invalid function reference sort.');
        }
        $table = self::OWNERS[$view->parentScreen()->value] ?? throw new \LogicException('Unsupported template owner.');
        $name = $this->database->fetchOne("SELECT name FROM `$table` WHERE id = ?", [$parentId]);
        if ($name === false) {
            throw new CatalogParentNotFound();
        }
        $function = in_array($view, [FunctionReferenceView::GraphVdefs, FunctionReferenceView::DeviceVdefs,
            FunctionReferenceView::DataVdefs, FunctionReferenceView::QueryVdefs], true) ? 'vdef' : 'cdef';
        $scope = match ($view) {
            FunctionReferenceView::GraphCdefs, FunctionReferenceView::GraphVdefs =>
                'item.graph_template_id = ? AND item.local_graph_id = 0',
            FunctionReferenceView::DeviceCdefs, FunctionReferenceView::DeviceVdefs =>
                'item.local_graph_id = 0 AND EXISTS (SELECT 1 FROM host_template_graph link
                    WHERE link.host_template_id = ? AND link.graph_template_id = item.graph_template_id)',
            FunctionReferenceView::DataCdefs, FunctionReferenceView::DataVdefs =>
                'item.local_graph_id = 0 AND EXISTS (SELECT 1 FROM data_template_rrd source
                    WHERE source.id = item.task_item_id AND source.data_template_id = ? AND source.local_data_id = 0)',
            FunctionReferenceView::QueryCdefs, FunctionReferenceView::QueryVdefs =>
                'item.local_graph_id = 0 AND EXISTS (SELECT 1 FROM snmp_query_graph mapping
                    WHERE mapping.snmp_query_id = ? AND mapping.graph_template_id = item.graph_template_id)',
            FunctionReferenceView::AggregateBase =>
                'item.local_graph_id = 0 AND EXISTS (SELECT 1 FROM aggregate_graph_templates aggregate_template
                    WHERE aggregate_template.id = ? AND aggregate_template.graph_template_id = item.graph_template_id)',
            FunctionReferenceView::AggregateOverrides => '',
        };
        // These views report recorded selections, including inactive overrides and missing functions.
        $source = $view === FunctionReferenceView::AggregateOverrides
            ? "SELECT CONCAT(overrides.aggregate_template_id, ':', overrides.graph_templates_item_id) AS id,
                item.text_format AS name, parent.graph_template_id, graph.name AS graph_name,
                overrides.graph_templates_item_id AS item_id, overrides.sequence, overrides.cdef_id AS function_id,
                definition.name AS function_name, (definition.id IS NOT NULL) AS resolved, overrides.t_cdef_id AS override_flag
                FROM aggregate_graph_templates_item overrides
                INNER JOIN aggregate_graph_templates parent ON parent.id = overrides.aggregate_template_id
                LEFT JOIN graph_templates graph ON graph.id = parent.graph_template_id
                LEFT JOIN graph_templates_item item ON item.id = overrides.graph_templates_item_id
                    AND item.graph_template_id = parent.graph_template_id AND item.local_graph_id = 0
                LEFT JOIN cdef definition ON definition.id = overrides.cdef_id
                WHERE overrides.aggregate_template_id = ?"
            : "SELECT item.id, item.text_format AS name, item.graph_template_id, graph.name AS graph_name,
                item.id AS item_id, item.sequence, item.{$function}_id AS function_id,
                definition.name AS function_name, (definition.id IS NOT NULL) AS resolved,
                '' AS override_flag FROM graph_templates_item item
                LEFT JOIN graph_templates graph ON graph.id = item.graph_template_id
                LEFT JOIN {$function} definition ON definition.id = item.{$function}_id WHERE " . $scope . " AND item.{$function}_id > 0";
        $records = $this->database->fetchAllAssociative('SELECT listing.* FROM (' . $source . ') listing WHERE COALESCE(listing.name, \'\') LIKE ? ORDER BY listing.`'
            . $filters->sortColumn . '` ' . $filters->sortDirection . ', listing.id ASC LIMIT ' . ($filters->rows + 1)
            . ' OFFSET ' . (($filters->page - 1) * $filters->rows), [$parentId, '%' . $filters->filter . '%']);
        return CatalogPage::fromRows($records, $name);
    }
}
