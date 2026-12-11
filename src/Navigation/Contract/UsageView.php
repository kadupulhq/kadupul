<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Contract;

use Kadupul\Navigation\Contract\Administration\ListScreen;

enum UsageView: string
{
    case DeviceTemplateDevices = 'device-template-devices';
    case DataInstances = 'data-template-instances';
    case GraphInstances = 'graph-template-instances';
    case AggregateInstances = 'aggregate-template-instances';
    case QueryDevices = 'query-devices';
    case SnmpNetworks = 'snmp-option-networks';
    case TreeDestination = 'tree-rule-destination';
    case TreeItems = 'tree-items';
    case CollectorDevices = 'collector-devices';
    case NetworkDiscoveries = 'network-discoveries';

    public function title(): string
    {
        return match ($this) {
            self::DeviceTemplateDevices => 'Devices Using Device Template',
            self::DataInstances => 'Data Template Instances',
            self::GraphInstances => 'Graph Template Instances',
            self::AggregateInstances => 'Aggregate Template Instances',
            self::QueryDevices => 'Devices Using Data Query',
            self::SnmpNetworks => 'Networks Using SNMP Option Set',
            self::TreeDestination => 'Tree Rule Destination',
            self::TreeItems => 'Stored Tree Items',
            self::CollectorDevices => 'Collector Devices',
            self::NetworkDiscoveries => 'Network Discoveries',
        };
    }

    public function maximumId(): int
    {
        return match ($this) {
            self::DeviceTemplateDevices => 16777215,
            self::DataInstances => 16777215,
            self::GraphInstances => 16777215,
            self::AggregateInstances => 4294967295,
            self::QueryDevices => 16777215,
            self::SnmpNetworks => 4294967295,
            self::TreeDestination => 16777215,
            self::TreeItems => 65535,
            self::CollectorDevices => 65535,
            self::NetworkDiscoveries => 4294967295,
        };
    }

    /** @return list<ListScreen> */
    public function requiredScreens(): array
    {
        return match ($this) {
            self::DeviceTemplateDevices => [ListScreen::DeviceTemplates, ListScreen::Collectors],
            self::DataInstances => [ListScreen::DataTemplates, ListScreen::Collectors],
            self::GraphInstances => [ListScreen::GraphTemplates, ListScreen::AggregateTemplates],
            self::AggregateInstances => [ListScreen::AggregateTemplates],
            self::QueryDevices => [ListScreen::DataQueries, ListScreen::Collectors],
            self::SnmpNetworks => [ListScreen::SnmpOptions],
            self::TreeDestination => [ListScreen::TreeRules, ListScreen::Trees],
            self::TreeItems => [ListScreen::Trees],
            self::CollectorDevices => [ListScreen::Collectors],
            self::NetworkDiscoveries => [ListScreen::Networks],
        };
    }

    public function parentScreen(): ListScreen
    {
        return $this->requiredScreens()[0];
    }

    public function route(): string
    {
        return 'usage_' . str_replace('-', '_', $this->value);
    }

    /** @return array<string, string> Display and sort allowlist. */
    public function columns(): array
    {
        return ['name' => 'Name', 'id' => 'ID'] + match ($this) {
            self::DeviceTemplateDevices => ['hostname' => 'Hostname', 'collector_id' => 'Collector ID', 'site_id' => 'Site ID', 'disabled' => 'Disabled'],
            self::DataInstances => ['device_id' => 'Device ID', 'query_id' => 'Data Query ID', 'query_index' => 'Query Index', 'orphan' => 'Orphan Flag'],
            self::GraphInstances => ['device_id' => 'Device ID', 'query_id' => 'Data Query ID', 'query_index' => 'Query Index', 'mapping_id' => 'Graph Mapping ID'],
            self::AggregateInstances => ['graph_id' => 'Local Graph ID', 'graph_template_id' => 'Graph Template ID', 'propagation' => 'Template Propagation'],
            self::QueryDevices => ['hostname' => 'Hostname', 'reindex_method' => 'Reindex Method ID', 'sort_field' => 'Sort Field', 'title_format' => 'Title Format', 'resolved' => 'Device Found'],
            self::SnmpNetworks => ['enabled' => 'Enabled', 'collector_id' => 'Collector ID', 'site_id' => 'Site ID', 'subnet_range' => 'Subnet Ranges'],
            self::TreeDestination => ['branch_id' => 'Tree Item ID', 'branch' => 'Branch Title', 'resolved' => 'Tree Found', 'branch_resolved' => 'Branch Found', 'leaf_type' => 'Leaf Type ID', 'grouping_type' => 'Device Grouping ID'],
            self::TreeItems => ['parent_id' => 'Parent Item ID', 'position' => 'Position', 'graph_id' => 'Local Graph ID', 'device_id' => 'Device ID', 'site_id' => 'Site ID', 'grouping_type' => 'Device Grouping ID', 'sort_type' => 'Sort Type ID', 'graph_regex' => 'Graph Expression', 'host_regex' => 'Device Expression'],
            self::CollectorDevices => ['hostname' => 'Hostname', 'template_id' => 'Device Template ID', 'site_id' => 'Site ID', 'disabled' => 'Disabled'],
            self::NetworkDiscoveries => ['ip' => 'IP Address', 'system_name' => 'System Name', 'os' => 'Operating System', 'up' => 'Up Flag', 'snmp' => 'SNMP Flag', 'known' => 'Known Flag', 'seen_at' => 'Last Observed (Unix Seconds)'],
        };
    }
}
