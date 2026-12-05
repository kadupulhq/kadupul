<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Contract;

use Kadupul\Navigation\Contract\Management\CatalogScreen;

enum ReportPluginView: string
{
    case AdminSettings = 'report-settings';
    case AdminSchedule = 'report-schedules';
    case AdminItems = 'report-items';
    case MySettings = 'my-report-settings';
    case MySchedule = 'my-report-schedules';
    case MyItems = 'my-report-items';
    case PluginSettings = 'plugin-details';
    case PluginHooks = 'plugin-hooks';
    case PluginRealms = 'plugin-realms';
    case PluginChanges = 'plugin-database-changes';

    public function title(): string
    {
        return match ($this) {
            self::AdminSettings => 'Administrator Report Settings',
            self::AdminSchedule => 'Administrator Report Schedules',
            self::AdminItems => 'Administrator Report Items',
            self::MySettings => 'My Report Settings',
            self::MySchedule => 'My Report Schedules',
            self::MyItems => 'My Report Items',
            self::PluginSettings => 'Recorded Plugin Details',
            self::PluginHooks => 'Recorded Plugin Hooks',
            self::PluginRealms => 'Recorded Plugin Realms',
            self::PluginChanges => 'Recorded Plugin Database Changes',
        };
    }

    public function parentScreen(): CatalogScreen
    {
        return match ($this) {
            self::AdminSettings => CatalogScreen::AdminReports,
            self::AdminSchedule => CatalogScreen::AdminReports,
            self::AdminItems => CatalogScreen::AdminReports,
            self::MySettings => CatalogScreen::MyReports,
            self::MySchedule => CatalogScreen::MyReports,
            self::MyItems => CatalogScreen::MyReports,
            self::PluginSettings => CatalogScreen::Plugins,
            self::PluginHooks => CatalogScreen::Plugins,
            self::PluginRealms => CatalogScreen::Plugins,
            self::PluginChanges => CatalogScreen::Plugins,
        };
    }

    public function personal(): bool
    {
        return $this->parentScreen() === CatalogScreen::MyReports;
    }

    public function plugin(): bool
    {
        return $this->parentScreen() === CatalogScreen::Plugins;
    }

    public function maximumId(): int
    {
        return 16777215;
    }

    public function route(): string
    {
        return 'report_plugin_' . str_replace('-', '_', $this->value);
    }

    public function legacyScript(): string
    {
        return $this->parentScreen()->legacyScript();
    }

    /** @return array<string, int|string> */
    public function legacyQuery(int $id): array
    {
        if ($this->plugin()) {
            return [];
        }
        return ['action' => 'edit', 'tab' => in_array($this, [self::AdminItems, self::MyItems], true) ? 'items' : 'details', 'id' => $id];
    }

    /** @return array<string, string> */
    public function columns(): array
    {
        return ['name' => 'Name', 'id' => 'ID'] + match ($this) {
            self::AdminSettings, self::MySettings => ['owner_id' => 'Owner ID', 'enabled' => 'Enabled', 'subject' => 'Subject', 'from_name' => 'Sender Name', 'custom_format' => 'Custom Format Flag', 'format_file' => 'Format File', 'attachment_type' => 'Attachment Type ID', 'graph_linked' => 'Graph Links Flag', 'height' => 'Graph Height', 'width' => 'Graph Width', 'graph_columns' => 'Graph Columns'],
            self::AdminSchedule, self::MySchedule => ['interval_id' => 'Interval ID', 'repeat_count' => 'Interval Count', 'offset_seconds' => 'Offset Seconds', 'mailtime' => 'Next Run (Unix Seconds)', 'lastsent' => 'Last Sent (Unix Seconds)'],
            self::AdminItems, self::MyItems => ['sequence' => 'Sequence', 'item_type' => 'Item Type ID', 'tree_id' => 'Tree ID', 'branch_id' => 'Tree Item ID', 'tree_cascade' => 'Cascade Flag', 'graph_expression' => 'Graph Expression', 'site_id' => 'Site ID', 'template_id' => 'Device Template ID', 'device_id' => 'Device ID', 'graph_template_id' => 'Graph Template ID', 'graph_id' => 'Local Graph ID', 'timespan' => 'Timespan ID', 'alignment' => 'Alignment ID', 'font_size' => 'Font Size'],
            self::PluginSettings => ['directory' => 'Directory', 'status' => 'Recorded Status', 'author' => 'Author', 'version' => 'Version', 'webpage' => 'Website (Stored Text)'],
            self::PluginHooks => ['file' => 'File (Stored Text)', 'callback' => 'Callback (Stored Text)', 'status' => 'Recorded Status'],
            self::PluginRealms => ['file' => 'Files (Stored Text)'],
            self::PluginChanges => ['column_name' => 'Column', 'method' => 'Recorded Method'],
        };
    }
}
