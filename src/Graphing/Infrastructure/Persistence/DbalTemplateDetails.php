<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Kadupul\Navigation\Contract\TemplateDetails;
use Kadupul\Navigation\Contract\TemplateView;
use Kadupul\Navigation\Contract\Administration\ListFilters;
use Kadupul\Navigation\Contract\Administration\ListScreen;
use Kadupul\Navigation\Contract\Management\CatalogPage;
use Kadupul\Navigation\Contract\Management\CatalogParentNotFound;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsAlias(TemplateDetails::class)]
final readonly class DbalTemplateDetails implements TemplateDetails
{
    /** The table that holds each owner screen's record. */
    private const array OWNERS = [
        ListScreen::DataTemplates->value => 'data_template',
        ListScreen::GraphTemplates->value => 'graph_templates',
        ListScreen::AggregateTemplates->value => 'aggregate_graph_templates',
    ];

    public function __construct(#[Autowire(service: 'doctrine.dbal.web_connection')] private Connection $database) {}

    public function read(TemplateView $view, ListFilters $filters, int $parentId): CatalogPage
    {
        if (!array_key_exists($filters->sortColumn, $view->columns())) {
            throw new \InvalidArgumentException('Invalid template sort.');
        }
        $table = self::OWNERS[$view->parentScreen()->value] ?? throw new \LogicException('Invalid template owner.');
        $name = $this->database->fetchOne("SELECT name FROM $table WHERE id = ?", [$parentId]);
        if ($name === false) {
            throw new CatalogParentNotFound();
        }
        $source = match ($view) {
            TemplateView::DataSettings => 'SELECT data.id, data.name, input.name AS input_method, data.active, data.rrd_step, profile.name AS profile,
                data.t_name, data.t_active, data.t_rrd_step, data.t_data_source_profile_id AS t_profile
                FROM data_template_data data LEFT JOIN data_input input ON input.id = data.data_input_id
                LEFT JOIN data_source_profiles profile ON profile.id = data.data_source_profile_id
                WHERE data.data_template_id = ? AND data.local_data_id = 0',
            // Field definitions only: data_input_data values may contain credentials.
            TemplateView::DataFields => 'SELECT field.id, field.name, field.data_name AS field, field.input_output AS direction, field.type_code, field.sequence
                FROM data_input_fields field WHERE field.input_output = \'in\' AND EXISTS (
                    SELECT 1 FROM data_template_data data WHERE data.data_template_id = ? AND data.local_data_id = 0 AND data.data_input_id = field.data_input_id)',
            TemplateView::DataGraphs => 'SELECT item.id, graph.name, graph.id AS template_id, source.data_source_name AS source, item.sequence
                FROM graph_templates_item item INNER JOIN graph_templates graph ON graph.id = item.graph_template_id
                INNER JOIN data_template_rrd source ON source.id = item.task_item_id AND source.local_data_id = 0
                WHERE source.data_template_id = ? AND item.local_graph_id = 0',
            TemplateView::DataQueries => 'SELECT link.snmp_query_graph_id AS id, mapping.name, mapping.snmp_query_id AS query_id, query.name AS query_name,
                link.data_template_rrd_id AS source_id, link.snmp_field_name AS field
                FROM snmp_query_graph_rrd link LEFT JOIN snmp_query_graph mapping ON mapping.id = link.snmp_query_graph_id
                LEFT JOIN snmp_query query ON query.id = mapping.snmp_query_id WHERE link.data_template_id = ?',
            TemplateView::GraphSettings => 'SELECT id, title AS name, height, width, image_format_id AS image_format, vertical_label, lower_limit, upper_limit, t_title
                FROM graph_templates_graph WHERE graph_template_id = ? AND local_graph_id = 0',
            // Keep unresolved item references visible; never resolve a template item to a local data-source instance.
            TemplateView::GraphSources => 'SELECT item.id, item.text_format AS name, source.data_template_id AS template_id, template.name AS template,
                item.task_item_id AS source_id, source.data_source_name AS source, item.sequence
                FROM graph_templates_item item LEFT JOIN data_template_rrd source ON source.id = item.task_item_id AND source.local_data_id = 0
                LEFT JOIN data_template template ON template.id = source.data_template_id
                WHERE item.graph_template_id = ? AND item.local_graph_id = 0 AND item.task_item_id <> 0',
            TemplateView::GraphQueries => 'SELECT mapping.id, mapping.name, mapping.snmp_query_id AS query_id, query.name AS query_name
                FROM snmp_query_graph mapping LEFT JOIN snmp_query query ON query.id = mapping.snmp_query_id WHERE mapping.graph_template_id = ?',
            TemplateView::GraphAggregates => 'SELECT id, name, graph_type, total, order_type FROM aggregate_graph_templates WHERE graph_template_id = ?',
            TemplateView::AggregateSettings => 'SELECT aggregate.id, aggregate.name, aggregate.graph_template_id AS template_id, template.name AS template,
                aggregate.gprint_prefix AS prefix, aggregate.gprint_format AS format, aggregate.graph_type, aggregate.total, aggregate.total_type,
                aggregate.total_prefix, aggregate.order_type FROM aggregate_graph_templates aggregate
                LEFT JOIN graph_templates template ON template.id = aggregate.graph_template_id WHERE aggregate.id = ?',
            TemplateView::AggregateGraph => 'SELECT settings.aggregate_template_id AS id, owner.name, settings.height, settings.width,
                settings.image_format_id AS image_format, settings.vertical_label, settings.lower_limit, settings.upper_limit,
                settings.t_height, settings.t_width, settings.t_image_format_id AS t_image_format, settings.t_vertical_label, settings.t_lower_limit, settings.t_upper_limit
                FROM aggregate_graph_templates_graph settings INNER JOIN aggregate_graph_templates owner ON owner.id = settings.aggregate_template_id
                WHERE settings.aggregate_template_id = ?',
        };
        // The data-query mapping has a composite identity; source ID is part of the stable order.
        $tie = $view === TemplateView::DataQueries ? ', listing.source_id ASC, listing.field ASC' : '';
        $records = $this->database->fetchAllAssociative('SELECT listing.* FROM (' . $source . ') listing WHERE COALESCE(listing.name, \'\') LIKE ? ORDER BY listing.`'
            . $filters->sortColumn . '` ' . $filters->sortDirection . ', listing.id ASC' . $tie
            . ' LIMIT ' . ($filters->rows + 1) . ' OFFSET ' . (($filters->page - 1) * $filters->rows), [$parentId, '%' . $filters->filter . '%']);
        return CatalogPage::fromRows($records, $name);
    }
}
