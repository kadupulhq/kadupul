<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Kadupul\Navigation\Contract\TemplateDependencies;
use Kadupul\Navigation\Contract\TemplateDependencyView;
use Kadupul\Navigation\Contract\Administration\ListFilters;
use Kadupul\Navigation\Contract\Administration\ListScreen;
use Kadupul\Navigation\Contract\Management\CatalogPage;
use Kadupul\Navigation\Contract\Management\CatalogParentNotFound;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsAlias(TemplateDependencies::class)]
final readonly class DbalTemplateDependencies implements TemplateDependencies
{
    /** The table that holds each owner screen's record. */
    private const array OWNERS = [
        ListScreen::DeviceTemplates->value => 'host_template',
        ListScreen::DataTemplates->value => 'data_template',
        ListScreen::GraphTemplates->value => 'graph_templates',
    ];

    public function __construct(#[Autowire(service: 'doctrine.dbal.web_connection')] private Connection $database) {}

    public function read(TemplateDependencyView $view, ListFilters $filters, int $parentId): CatalogPage
    {
        if (!array_key_exists($filters->sortColumn, $view->columns())) {
            throw new \InvalidArgumentException('Invalid template dependency sort.');
        }
        $table = self::OWNERS[$view->parentScreen()->value] ?? throw new \LogicException('Unsupported template owner.');
        $name = $this->database->fetchOne("SELECT name FROM `$table` WHERE id = ?", [$parentId]);
        if ($name === false) {
            throw new CatalogParentNotFound();
        }
        $source = match ($view) {
            TemplateDependencyView::DeviceAutomation => "SELECT id, COALESCE(NULLIF(sysName, ''), NULLIF(sysDescr, ''), sysOid, '') AS name,
                sequence, availability_method, sysDescr AS system_description, sysName AS system_name, sysOid AS system_oid
                FROM automation_templates WHERE host_template = ?",
            TemplateDependencyView::ProfileSettings => 'SELECT data.id, profile.name, data.data_source_profile_id AS profile_id,
                profile.step, profile.heartbeat, profile.x_files_factor, profile.default AS is_default, (profile.id IS NOT NULL) AS resolved
                FROM data_template_data data LEFT JOIN data_source_profiles profile ON profile.id = data.data_source_profile_id
                WHERE data.data_template_id = ? AND data.local_data_id = 0',
            TemplateDependencyView::ProfileFunctions => "SELECT CONCAT(functions.data_source_profile_id, ':', functions.consolidation_function_id) AS id,
                profile.name, functions.data_source_profile_id AS profile_id, functions.consolidation_function_id AS function_id,
                (profile.id IS NOT NULL) AS resolved FROM data_source_profiles_cf functions
                LEFT JOIN data_source_profiles profile ON profile.id = functions.data_source_profile_id WHERE EXISTS (
                    SELECT 1 FROM data_template_data data WHERE data.data_template_id = ? AND data.local_data_id = 0
                    AND data.data_source_profile_id = functions.data_source_profile_id)",
            TemplateDependencyView::ProfileRetention => 'SELECT archive.id, archive.name, archive.data_source_profile_id AS profile_id,
                profile.name AS profile_name, archive.steps, archive.rows AS archive_rows, archive.timespan, (profile.id IS NOT NULL) AS resolved
                FROM data_source_profiles_rra archive LEFT JOIN data_source_profiles profile ON profile.id = archive.data_source_profile_id
                WHERE EXISTS (SELECT 1 FROM data_template_data data WHERE data.data_template_id = ? AND data.local_data_id = 0
                    AND data.data_source_profile_id = archive.data_source_profile_id)',
            TemplateDependencyView::OutputMappings => "SELECT source.id, source.data_source_name AS name, source.data_input_field_id AS field_id,
                field.name AS field_name, field.data_name, field.sequence, (field.id IS NOT NULL) AS resolved FROM data_template_rrd source
                LEFT JOIN data_input_fields field ON field.id = source.data_input_field_id AND field.input_output = 'out'
                    AND EXISTS (SELECT 1 FROM data_template_data data WHERE data.data_template_id = source.data_template_id
                        AND data.local_data_id = 0 AND data.data_input_id = field.data_input_id)
                WHERE source.data_template_id = ? AND source.local_data_id = 0",
            TemplateDependencyView::GraphSuggestions => 'SELECT suggestion.id, suggestion.field_name AS name, suggestion.sequence,
                suggestion.text AS value, suggestion.snmp_query_graph_id AS mapping_id, mapping.name AS mapping_name,
                mapping.snmp_query_id AS query_id, query.name AS query_name, (query.id IS NOT NULL) AS resolved
                FROM snmp_query_graph_sv suggestion INNER JOIN snmp_query_graph mapping ON mapping.id = suggestion.snmp_query_graph_id
                LEFT JOIN snmp_query query ON query.id = mapping.snmp_query_id WHERE mapping.graph_template_id = ?',
            TemplateDependencyView::GraphDataSuggestions => 'SELECT suggestion.id, suggestion.field_name AS name, suggestion.sequence,
                suggestion.text AS value, suggestion.snmp_query_graph_id AS mapping_id, mapping.name AS mapping_name,
                mapping.snmp_query_id AS query_id, query.name AS query_name, suggestion.data_template_id AS template_id,
                template.name AS template_name, (query.id IS NOT NULL) AS query_found, (template.id IS NOT NULL) AS template_found
                FROM snmp_query_graph_rrd_sv suggestion INNER JOIN snmp_query_graph mapping ON mapping.id = suggestion.snmp_query_graph_id
                LEFT JOIN snmp_query query ON query.id = mapping.snmp_query_id LEFT JOIN data_template template ON template.id = suggestion.data_template_id
                WHERE mapping.graph_template_id = ?',
            TemplateDependencyView::DataSuggestions => 'SELECT suggestion.id, suggestion.field_name AS name, suggestion.sequence,
                suggestion.text AS value, suggestion.snmp_query_graph_id AS mapping_id, mapping.name AS mapping_name,
                mapping.snmp_query_id AS query_id, query.name AS query_name, (mapping.id IS NOT NULL) AS mapping_found,
                (query.id IS NOT NULL) AS query_found FROM snmp_query_graph_rrd_sv suggestion
                LEFT JOIN snmp_query_graph mapping ON mapping.id = suggestion.snmp_query_graph_id
                LEFT JOIN snmp_query query ON query.id = mapping.snmp_query_id WHERE suggestion.data_template_id = ?',
            TemplateDependencyView::DevicePrints => "SELECT CONCAT(link.graph_template_id, ':', COALESCE(item.id, 0)) AS id, item.text_format AS name,
                link.graph_template_id, graph.name AS graph_template_name, item.id AS item_id, item.gprint_id AS preset_id,
                preset.name AS preset_name, preset.gprint_text AS format_text, (graph.id IS NOT NULL) AS graph_found,
                (item.id IS NOT NULL) AS item_found, (preset.id IS NOT NULL) AS preset_found FROM host_template_graph link
                LEFT JOIN graph_templates graph ON graph.id = link.graph_template_id
                LEFT JOIN graph_templates_item item ON item.graph_template_id = graph.id AND item.local_graph_id = 0
                LEFT JOIN graph_templates_gprint preset ON preset.id = item.gprint_id WHERE link.host_template_id = ?",
            TemplateDependencyView::DeviceSources => "SELECT CONCAT(link.graph_template_id, ':', COALESCE(item.id, 0)) AS id, item.text_format AS name,
                link.graph_template_id, graph.name AS graph_template_name, item.id AS item_id, item.task_item_id AS source_id,
                source.data_source_name AS source_name, source.data_template_id AS template_id, source.data_source_type_id AS type_id,
                source.rrd_minimum AS minimum, source.rrd_maximum AS maximum, source.rrd_heartbeat AS heartbeat,
                (graph.id IS NOT NULL) AS graph_found, (item.id IS NOT NULL) AS item_found, (source.id IS NOT NULL) AS source_found
                FROM host_template_graph link LEFT JOIN graph_templates graph ON graph.id = link.graph_template_id
                LEFT JOIN graph_templates_item item ON item.graph_template_id = graph.id AND item.local_graph_id = 0
                LEFT JOIN data_template_rrd source ON source.id = item.task_item_id AND source.local_data_id = 0 WHERE link.host_template_id = ?",
        };
        $records = $this->database->fetchAllAssociative('SELECT listing.* FROM (' . $source . ') listing WHERE COALESCE(listing.name, \'\') LIKE ? ORDER BY listing.`'
            . $filters->sortColumn . '` ' . $filters->sortDirection . ', listing.id ASC LIMIT ' . ($filters->rows + 1)
            . ' OFFSET ' . (($filters->page - 1) * $filters->rows), [$parentId, '%' . $filters->filter . '%']);
        return CatalogPage::fromRows($records, $name);
    }
}
