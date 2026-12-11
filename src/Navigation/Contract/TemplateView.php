<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Contract;

use Kadupul\Navigation\Contract\Administration\ListScreen;

enum TemplateView: string
{
    case DataSettings = 'data-settings';
    case DataFields = 'data-input-fields';
    case DataGraphs = 'data-graph-templates';
    case DataQueries = 'data-query-mappings';
    case GraphSettings = 'graph-settings';
    case GraphSources = 'graph-data-sources';
    case GraphQueries = 'graph-query-mappings';
    case GraphAggregates = 'graph-aggregate-templates';
    case AggregateSettings = 'aggregate-settings';
    case AggregateGraph = 'aggregate-graph-settings';

    public function title(): string
    {
        return match ($this) {
            self::DataSettings => 'Data Template Settings',
            self::DataFields => 'Data Template Input Fields',
            self::DataGraphs => 'Data Template Graph References',
            self::DataQueries => 'Data Template Query Mappings',
            self::GraphSettings => 'Graph Template Settings',
            self::GraphSources => 'Graph Template Data Source References',
            self::GraphQueries => 'Graph Template Query Mappings',
            self::GraphAggregates => 'Graph Template Aggregate References',
            self::AggregateSettings => 'Aggregate Template Settings',
            self::AggregateGraph => 'Aggregate Template Graph Overrides',
        };
    }

    /** @return list<ListScreen> */
    public function requiredScreens(): array
    {
        return match ($this) {
            self::DataSettings => [ListScreen::DataTemplates],
            self::DataFields => [ListScreen::DataTemplates],
            self::DataGraphs => [ListScreen::DataTemplates, ListScreen::GraphTemplates],
            self::DataQueries => [ListScreen::DataTemplates, ListScreen::DataQueries],
            self::GraphSettings => [ListScreen::GraphTemplates],
            self::GraphSources => [ListScreen::GraphTemplates, ListScreen::DataTemplates],
            self::GraphQueries => [ListScreen::GraphTemplates, ListScreen::DataQueries],
            self::GraphAggregates => [ListScreen::GraphTemplates, ListScreen::AggregateTemplates],
            self::AggregateSettings => [ListScreen::AggregateTemplates, ListScreen::GraphTemplates],
            self::AggregateGraph => [ListScreen::AggregateTemplates],
        };
    }

    public function parentScreen(): ListScreen
    {
        return $this->requiredScreens()[0];
    }

    public function maximumId(): int
    {
        return $this->parentScreen() === ListScreen::AggregateTemplates ? 4294967295 : 16777215;
    }

    public function route(): string
    {
        return 'template_view_' . str_replace('-', '_', $this->value);
    }

    /** @return array<string, string> Display columns and complete sort allowlist. */
    public function columns(): array
    {
        return ['name' => 'Name', 'id' => 'ID'] + match ($this) {
            self::DataSettings => ['input_method' => 'Input Method', 'active' => 'Status', 'rrd_step' => 'RRD Step', 'profile' => 'Data Source Profile', 't_name' => 'Allow Name Override', 't_active' => 'Allow Status Override', 't_rrd_step' => 'Allow Step Override', 't_profile' => 'Allow Profile Override'],
            self::DataFields => ['field' => 'Field', 'direction' => 'Direction', 'type_code' => 'Type Code', 'sequence' => 'Sequence'],
            self::DataGraphs => ['template_id' => 'Graph Template ID', 'source' => 'Data Source', 'sequence' => 'Sequence'],
            self::DataQueries => ['query_id' => 'Data Query ID', 'query_name' => 'Data Query', 'source_id' => 'Data Source ID', 'field' => 'Field'],
            self::GraphSettings => ['height' => 'Height', 'width' => 'Width', 'image_format' => 'Image Format', 'vertical_label' => 'Vertical Label', 'lower_limit' => 'Lower Limit', 'upper_limit' => 'Upper Limit', 't_title' => 'Allow Title Override'],
            self::GraphSources => ['template_id' => 'Data Template ID', 'template' => 'Data Template', 'source_id' => 'Data Source ID', 'source' => 'Data Source', 'sequence' => 'Sequence'],
            self::GraphQueries => ['query_id' => 'Data Query ID', 'query_name' => 'Data Query'],
            self::GraphAggregates => ['graph_type' => 'Graph Type ID', 'total' => 'Total ID', 'order_type' => 'Order Type ID'],
            self::AggregateSettings => ['template_id' => 'Graph Template ID', 'template' => 'Graph Template', 'prefix' => 'GPRINT Prefix', 'format' => 'GPRINT Format', 'graph_type' => 'Graph Type ID', 'total' => 'Total ID', 'total_type' => 'Total Type ID', 'total_prefix' => 'Total Prefix', 'order_type' => 'Order Type ID'],
            self::AggregateGraph => ['height' => 'Height', 'width' => 'Width', 'image_format' => 'Image Format', 'vertical_label' => 'Vertical Label', 'lower_limit' => 'Lower Limit', 'upper_limit' => 'Upper Limit', 't_height' => 'Override Height', 't_width' => 'Override Width', 't_image_format' => 'Override Image Format', 't_vertical_label' => 'Override Vertical Label', 't_lower_limit' => 'Override Lower Limit', 't_upper_limit' => 'Override Upper Limit'],
        };
    }
}
