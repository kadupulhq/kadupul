<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Contract;

use Kadupul\Navigation\Contract\Administration\ListScreen;

enum ConfigurationView: string
{
    case DeviceTemplate = 'device-templates';
    case DataQuery = 'data-queries';
    case GraphRule = 'graph-rules';
    case TreeRule = 'tree-rules';
    case Network = 'discovery-settings';
    case Schedule = 'discovery-schedules';
    case Collector = 'collectors';
    case Tree = 'graph-trees';
    case Domain = 'authentication-domains';
    case Receiver = 'notification-receivers';

    public function title(): string
    {
        return match ($this) {
            self::DeviceTemplate => 'Device Template Configuration',
            self::DataQuery => 'Data Query Configuration',
            self::GraphRule => 'Graph Rule Configuration',
            self::TreeRule => 'Tree Rule Configuration',
            self::Network => 'Discovery Configuration',
            self::Schedule => 'Discovery Schedule',
            self::Collector => 'Collector Configuration',
            self::Tree => 'Graph Tree Configuration',
            self::Domain => 'Authentication Domain Configuration',
            self::Receiver => 'Notification Receiver Configuration',
        };
    }

    public function parentScreen(): ListScreen
    {
        return match ($this) {
            self::DeviceTemplate => ListScreen::DeviceTemplates,
            self::DataQuery => ListScreen::DataQueries,
            self::GraphRule => ListScreen::GraphRules,
            self::TreeRule => ListScreen::TreeRules,
            self::Network => ListScreen::Networks,
            self::Schedule => ListScreen::Networks,
            self::Collector => ListScreen::Collectors,
            self::Tree => ListScreen::Trees,
            self::Domain => ListScreen::UserDomains,
            self::Receiver => ListScreen::NotificationReceivers,
        };
    }

    public function maximumId(): int
    {
        return match ($this) {
            self::DeviceTemplate => 16777215,
            self::DataQuery => 16777215,
            self::GraphRule => 16777215,
            self::TreeRule => 16777215,
            self::Network => 4294967295,
            self::Schedule => 4294967295,
            self::Collector => 65535,
            self::Tree => 65535,
            self::Domain => 4294967295,
            self::Receiver => 4294967295,
        };
    }

    public function route(): string
    {
        return 'configuration_' . str_replace('-', '_', $this->value);
    }

    /** @return array<string, string> */
    public function columns(): array
    {
        return ['name' => 'Setting', 'value' => 'Stored Value'];
    }

    /** Fixed public projection. Credential fields never enter the view model.
     * @return array<string, string> Storage key => display label.
     */
    public function fields(): array
    {
        return match ($this) {
            self::DeviceTemplate => ['id' => 'ID', 'name' => 'Name', 'hash' => 'Template Hash', 'class' => 'Device Class'],
            self::DataQuery => ['id' => 'ID', 'name' => 'Name', 'description' => 'Description', 'xml_path' => 'XML Path', 'graph_template_id' => 'Graph Template ID', 'data_input_id' => 'Input Method ID', 'hash' => 'Template Hash'],
            self::GraphRule => ['id' => 'ID', 'name' => 'Name', 'enabled' => 'Enabled', 'snmp_query_id' => 'Data Query ID', 'graph_type_id' => 'Graph Mapping ID'],
            self::TreeRule => ['id' => 'ID', 'name' => 'Name', 'enabled' => 'Enabled', 'tree_id' => 'Tree ID', 'tree_item_id' => 'Tree Item ID', 'leaf_type' => 'Leaf Type ID', 'host_grouping_type' => 'Device Grouping ID'],
            self::Network => ['id' => 'ID', 'name' => 'Name', 'enabled' => 'Enabled', 'poller_id' => 'Collector ID', 'site_id' => 'Site ID', 'subnet_range' => 'Subnet Ranges', 'dns_servers' => 'DNS Servers', 'enable_netbios' => 'NetBIOS Enabled', 'add_to_cacti' => 'Add Discovered Devices', 'same_sysname' => 'Match System Name', 'ping_method' => 'Ping Method ID', 'ping_port' => 'Ping Port', 'ping_timeout' => 'Ping Timeout', 'ping_retries' => 'Ping Retries', 'rerun_data_queries' => 'Rerun Data Queries'],
            self::Schedule => ['id' => 'ID', 'name' => 'Name', 'sched_type' => 'Schedule Type ID', 'threads' => 'Threads', 'run_limit' => 'Runtime Limit', 'start_at' => 'Start At', 'next_start' => 'Next Start (Stored)', 'recur_every' => 'Recurrence', 'day_of_week' => 'Days of Week', 'month' => 'Months', 'day_of_month' => 'Days of Month', 'monthly_week' => 'Monthly Week', 'monthly_day' => 'Monthly Day'],
            self::Collector => ['id' => 'ID', 'name' => 'Name', 'disabled' => 'Disabled', 'hostname' => 'Hostname', 'timezone' => 'Timezone', 'processes' => 'Processes', 'threads' => 'Threads', 'sync_interval' => 'Synchronization Interval'],
            self::Tree => ['id' => 'ID', 'name' => 'Name', 'enabled' => 'Enabled', 'sort_type' => 'Sort Type ID', 'sequence' => 'Sequence', 'locked' => 'Locked', 'locked_date' => 'Locked At (Stored)', 'last_modified' => 'Last Modified (Stored)', 'modified_by' => 'Modified By ID', 'user_id' => 'Owner ID'],
            self::Domain => ['domain_id' => 'ID', 'domain_name' => 'Name', 'enabled' => 'Enabled', 'type' => 'Authentication Type ID', 'defdomain' => 'Default Domain', 'user_id' => 'Template Account ID'],
            self::Receiver => ['id' => 'ID', 'description' => 'Description', 'hostname' => 'Hostname', 'disabled' => 'Disabled', 'max_log_size' => 'Maximum Log Size', 'snmp_version' => 'SNMP Version ID', 'snmp_port' => 'SNMP Port', 'snmp_message_type' => 'SNMP Message Type ID'],
        };
    }
}
