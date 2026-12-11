<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Contract;

use Kadupul\Navigation\Contract\Administration\ListScreen;

enum CollectionView: string
{
    case CollectorSites = 'collector-sites';
    case CollectorTemplates = 'collector-device-templates';
    case CollectorQueries = 'collector-query-assignments';
    case CollectorData = 'collector-data-templates';
    case CollectorGraphs = 'collector-graph-templates';
    case CollectorReindex = 'collector-reindex-summary';
    case QueryReindex = 'query-reindex-summary';
    case TreeRules = 'tree-automation-rules';
    case GraphRules = 'graph-template-automation-rules';
    case QueryRules = 'query-automation-rules';

    public function title(): string
    {
        return match ($this) {
            self::CollectorSites => 'Collector Site Summary',
            self::CollectorTemplates => 'Collector Device Template Summary',
            self::CollectorQueries => 'Collector Query Assignments',
            self::CollectorData => 'Collector Data Template Summary',
            self::CollectorGraphs => 'Collector Graph Template Summary',
            self::CollectorReindex => 'Collector Reindex Summary',
            self::QueryReindex => 'Data Query Reindex Summary',
            self::TreeRules => 'Tree Automation Rule References',
            self::GraphRules => 'Graph Template Automation Rule References',
            self::QueryRules => 'Data Query Automation Rule References',
        };
    }

    /** @return list<ListScreen> */
    public function requiredScreens(): array
    {
        return match ($this) {
            self::CollectorSites => [ListScreen::Collectors],
            self::CollectorTemplates => [ListScreen::Collectors, ListScreen::DeviceTemplates],
            self::CollectorQueries => [ListScreen::Collectors, ListScreen::DataQueries],
            self::CollectorData => [ListScreen::Collectors, ListScreen::DataTemplates],
            self::CollectorGraphs => [ListScreen::Collectors, ListScreen::GraphTemplates, ListScreen::AggregateTemplates],
            self::CollectorReindex => [ListScreen::Collectors, ListScreen::DataQueries, ListScreen::RrdCandidates],
            self::QueryReindex => [ListScreen::DataQueries, ListScreen::Collectors, ListScreen::RrdCandidates],
            self::TreeRules => [ListScreen::Trees, ListScreen::TreeRules],
            self::GraphRules => [ListScreen::GraphTemplates, ListScreen::GraphRules, ListScreen::DataQueries],
            self::QueryRules => [ListScreen::DataQueries, ListScreen::GraphRules, ListScreen::GraphTemplates],
        };
    }

    public function parentScreen(): ListScreen
    {
        return $this->requiredScreens()[0];
    }

    public function maximumId(): int
    {
        return in_array($this->parentScreen(), [ListScreen::Collectors, ListScreen::Trees], true) ? 65535 : 16777215;
    }

    public function route(): string
    {
        return 'collection_' . str_replace('-', '_', $this->value);
    }

    /** @return array<string, string> Display and sort allowlist. */
    public function columns(): array
    {
        return ['name' => 'Name', 'id' => 'ID'] + match ($this) {
            self::CollectorSites, self::CollectorTemplates => ['device_count' => 'Device Count', 'disabled_count' => 'Disabled Device Count', 'resolved' => 'Reference Found'],
            self::CollectorData, self::CollectorGraphs => ['instance_count' => 'Instance Count', 'resolved' => 'Template Found'],
            self::CollectorQueries => ['device_id' => 'Device ID', 'query_id' => 'Data Query ID', 'query_name' => 'Data Query', 'reindex_method' => 'Reindex Method ID', 'resolved' => 'Query Found'],
            self::CollectorReindex, self::QueryReindex => ['device_id' => 'Device ID', 'query_id' => 'Data Query ID', 'query_name' => 'Data Query', 'collector_id' => 'Collector ID', 'record_count' => 'Reindex Record Count', 'present_count' => 'Present Reindex Record Count', 'action_count' => 'Distinct Reindex Action Count', 'device_found' => 'Device Found', 'query_found' => 'Query Found'],
            self::TreeRules => ['enabled' => 'Enabled', 'branch_id' => 'Tree Item ID', 'branch_name' => 'Branch Title', 'branch_found' => 'Branch Found', 'leaf_type' => 'Leaf Type ID', 'grouping_type' => 'Device Grouping ID'],
            self::GraphRules, self::QueryRules => ['enabled' => 'Enabled', 'query_id' => 'Data Query ID', 'query_name' => 'Data Query', 'mapping_id' => 'Query Mapping ID', 'mapping_name' => 'Query Mapping Name', 'graph_template_id' => 'Graph Template ID', 'graph_name' => 'Graph Template', 'mapping_found' => 'Query Mapping Found', 'graph_found' => 'Graph Template Found'],
        };
    }
}
