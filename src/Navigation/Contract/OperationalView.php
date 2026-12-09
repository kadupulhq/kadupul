<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Contract;

use Kadupul\Navigation\Contract\Administration\ListScreen;

enum OperationalView: string
{
    case NetworkNotifications = 'network-notifications';
    case NetworkResult = 'network-last-run';
    case NetworkQueue = 'network-scan-queue';
    case NetworkProcesses = 'network-processes';
    case CollectorTimings = 'collector-timings';
    case CollectorNetworks = 'collector-networks';
    case CollectorDiscovery = 'collector-discovery-processes';
    case CollectorCommands = 'collector-command-summary';
    case CollectorStats = 'collector-polling-statistics';
    case CollectorSync = 'collector-synchronization';

    public function title(): string
    {
        return match ($this) {
            self::NetworkNotifications => 'Discovery Notifications',
            self::NetworkResult => 'Discovery Last Run',
            self::NetworkQueue => 'Discovery Scan Queue',
            self::NetworkProcesses => 'Discovery Process Records',
            self::CollectorTimings => 'Collector Timing History',
            self::CollectorNetworks => 'Collector Discovery Networks',
            self::CollectorDiscovery => 'Collector Discovery Processes',
            self::CollectorCommands => 'Collector Command Summary',
            self::CollectorStats => 'Collector Polling Statistics',
            self::CollectorSync => 'Collector Synchronization State',
        };
    }

    public function maximumId(): int
    {
        return match ($this) {
            self::NetworkNotifications => 4294967295,
            self::NetworkResult => 4294967295,
            self::NetworkQueue => 4294967295,
            self::NetworkProcesses => 4294967295,
            self::CollectorTimings => 65535,
            self::CollectorNetworks => 65535,
            self::CollectorDiscovery => 65535,
            self::CollectorCommands => 65535,
            self::CollectorStats => 65535,
            self::CollectorSync => 65535,
        };
    }

    /** @return list<ListScreen> */
    public function requiredScreens(): array
    {
        return match ($this) {
            self::NetworkNotifications => [ListScreen::Networks],
            self::NetworkResult => [ListScreen::Networks],
            self::NetworkQueue => [ListScreen::Networks],
            self::NetworkProcesses => [ListScreen::Networks],
            self::CollectorTimings => [ListScreen::Collectors, ListScreen::RrdCandidates],
            self::CollectorNetworks => [ListScreen::Collectors, ListScreen::Networks],
            self::CollectorDiscovery => [ListScreen::Collectors, ListScreen::Networks],
            self::CollectorCommands => [ListScreen::Collectors, ListScreen::RrdCandidates],
            self::CollectorStats => [ListScreen::Collectors, ListScreen::RrdCandidates],
            self::CollectorSync => [ListScreen::Collectors, ListScreen::RrdCandidates],
        };
    }

    public function parentScreen(): ListScreen
    {
        return $this->requiredScreens()[0];
    }

    public function route(): string
    {
        return 'operational_' . str_replace('-', '_', $this->value);
    }

    /** @return array<string, string> Complete projection and sort allowlist. */
    public function columns(): array
    {
        return ['name' => 'Name', 'id' => 'ID'] + match ($this) {
            self::NetworkNotifications => ['enabled' => 'Notifications Enabled', 'email' => 'Notification Recipients', 'sender_name' => 'Notification Sender Name', 'sender_email' => 'Notification Sender Email'],
            self::NetworkResult => ['enabled' => 'Enabled', 'total_ips' => 'Total IPs', 'up_hosts' => 'Up Hosts', 'snmp_hosts' => 'SNMP Hosts', 'last_runtime' => 'Last Runtime', 'last_started' => 'Last Started (Stored)', 'last_status' => 'Last Result (Stored)'],
            self::NetworkQueue => ['process_id' => 'Process ID', 'thread_id' => 'Thread ID', 'status' => 'Recorded Status'],
            self::NetworkProcesses => ['collector_id' => 'Collector ID', 'network_id' => 'Network ID', 'status' => 'Recorded Status', 'up_hosts' => 'Up Hosts', 'snmp_hosts' => 'SNMP Hosts', 'heartbeat' => 'Heartbeat (Stored)'],
            self::CollectorTimings => ['process_id' => 'Process ID', 'ended' => 'End Time (Stored)'],
            self::CollectorNetworks => ['enabled' => 'Enabled', 'site_id' => 'Site ID', 'subnet_range' => 'Subnet Ranges', 'schedule_type' => 'Schedule Type ID'],
            self::CollectorDiscovery => ['collector_id' => 'Collector ID', 'network_id' => 'Network ID', 'status' => 'Recorded Status', 'up_hosts' => 'Up Hosts', 'snmp_hosts' => 'SNMP Hosts', 'heartbeat' => 'Heartbeat (Stored)'],
            self::CollectorCommands => ['queued_rows' => 'Stored Command Rows', 'first_queued' => 'First Queued (Stored)', 'last_updated' => 'Last Updated (Stored)'],
            self::CollectorStats => ['disabled' => 'Disabled', 'status' => 'Recorded Status', 'total_time' => 'Total Time', 'max_time' => 'Maximum Time', 'min_time' => 'Minimum Time', 'avg_time' => 'Average Time', 'total_polls' => 'Total Polls', 'snmp' => 'SNMP Requests', 'script' => 'Script Requests', 'server' => 'Script Server Requests', 'last_update' => 'Last Finished (Stored)', 'last_status' => 'Last Status Update (Stored)'],
            self::CollectorSync => ['disabled' => 'Disabled', 'requires_sync' => 'Synchronization Required', 'sync_interval' => 'Synchronization Interval', 'last_sync' => 'Last Sync (Stored)', 'last_update' => 'Last Finished (Stored)', 'last_status' => 'Last Status Update (Stored)'],
        };
    }
}
