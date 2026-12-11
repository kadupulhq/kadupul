<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Contract;

use Kadupul\Navigation\Contract\Administration\ListScreen;

enum TemplateDependencyView: string
{
    case DeviceAutomation = 'device-template-automation-selectors';
    case ProfileSettings = 'data-template-profile-settings';
    case ProfileFunctions = 'data-template-consolidation-functions';
    case ProfileRetention = 'data-template-retention';
    case OutputMappings = 'data-template-output-mappings';
    case GraphSuggestions = 'graph-template-query-suggestions';
    case GraphDataSuggestions = 'graph-template-data-suggestions';
    case DataSuggestions = 'data-template-query-suggestions';
    case DevicePrints = 'device-template-print-formats';
    case DeviceSources = 'device-template-source-definitions';

    public function title(): string
    {
        return match ($this) {
            self::DeviceAutomation => 'Device Template Automation Selectors',
            self::ProfileSettings => 'Data Template Profile Settings',
            self::ProfileFunctions => 'Data Template Consolidation Functions',
            self::ProfileRetention => 'Data Template Retention Definitions',
            self::OutputMappings => 'Data Template Output Mappings',
            self::GraphSuggestions => 'Graph Template Query Suggestions',
            self::GraphDataSuggestions => 'Graph Template Data Suggestions',
            self::DataSuggestions => 'Data Template Query Suggestions',
            self::DevicePrints => 'Device Template Print Formats',
            self::DeviceSources => 'Device Template Source Definitions',
        };
    }

    public function maximumId(): int
    {
        return 16777215;
    }

    public function requiresProfileAccess(): bool
    {
        return in_array($this, [self::ProfileSettings, self::ProfileFunctions, self::ProfileRetention], true);
    }

    /** @return list<ListScreen> */
    public function requiredScreens(): array
    {
        return match ($this) {
            self::DeviceAutomation => [ListScreen::DeviceTemplates, ListScreen::SnmpOptions],
            self::ProfileSettings => [ListScreen::DataTemplates],
            self::ProfileFunctions => [ListScreen::DataTemplates],
            self::ProfileRetention => [ListScreen::DataTemplates],
            self::OutputMappings => [ListScreen::DataTemplates],
            self::GraphSuggestions => [ListScreen::GraphTemplates, ListScreen::DataQueries],
            self::GraphDataSuggestions => [ListScreen::GraphTemplates, ListScreen::DataQueries, ListScreen::DataTemplates],
            self::DataSuggestions => [ListScreen::DataTemplates, ListScreen::DataQueries],
            self::DevicePrints => [ListScreen::DeviceTemplates, ListScreen::GraphTemplates, ListScreen::AggregateTemplates],
            self::DeviceSources => [ListScreen::DeviceTemplates, ListScreen::GraphTemplates, ListScreen::DataTemplates],
        };
    }

    public function parentScreen(): ListScreen
    {
        return $this->requiredScreens()[0];
    }

    public function route(): string
    {
        return 'template_dependency_' . str_replace('-', '_', $this->value);
    }

    /** @return array<string, string> */
    public function columns(): array
    {
        return ['name' => 'Name', 'id' => 'ID'] + match ($this) {
            self::DeviceAutomation => ['sequence' => 'Sequence', 'availability_method' => 'Availability Method ID', 'system_description' => 'System Description Expression', 'system_name' => 'System Name Expression', 'system_oid' => 'System OID Expression'],
            self::ProfileSettings => ['profile_id' => 'Data Source Profile ID', 'step' => 'Profile Step', 'heartbeat' => 'Profile Heartbeat', 'x_files_factor' => 'X-Files Factor', 'is_default' => 'Default Profile Flag', 'resolved' => 'Profile Found'],
            self::ProfileFunctions => ['profile_id' => 'Data Source Profile ID', 'function_id' => 'Consolidation Function ID', 'resolved' => 'Profile Found'],
            self::ProfileRetention => ['profile_id' => 'Data Source Profile ID', 'profile_name' => 'Profile Name', 'steps' => 'Archive Steps', 'archive_rows' => 'Archive Rows', 'timespan' => 'Archive Timespan', 'resolved' => 'Profile Found'],
            self::OutputMappings => ['field_id' => 'Output Field ID', 'field_name' => 'Output Field Name', 'data_name' => 'Output Data Name', 'sequence' => 'Output Field Sequence', 'resolved' => 'Output Field Found'],
            self::GraphSuggestions => ['sequence' => 'Sequence', 'value' => 'Suggested Value', 'mapping_id' => 'Query Mapping ID', 'mapping_name' => 'Query Mapping Name', 'query_id' => 'Data Query ID', 'query_name' => 'Data Query', 'resolved' => 'Query Found'],
            self::GraphDataSuggestions => ['sequence' => 'Sequence', 'value' => 'Suggested Value', 'mapping_id' => 'Query Mapping ID', 'mapping_name' => 'Query Mapping Name', 'query_id' => 'Data Query ID', 'query_name' => 'Data Query', 'template_id' => 'Data Template ID', 'template_name' => 'Data Template', 'query_found' => 'Query Found', 'template_found' => 'Data Template Found'],
            self::DataSuggestions => ['sequence' => 'Sequence', 'value' => 'Suggested Value', 'mapping_id' => 'Query Mapping ID', 'mapping_name' => 'Query Mapping Name', 'query_id' => 'Data Query ID', 'query_name' => 'Data Query', 'mapping_found' => 'Query Mapping Found', 'query_found' => 'Query Found'],
            self::DevicePrints => ['graph_template_id' => 'Graph Template ID', 'graph_template_name' => 'Graph Template', 'item_id' => 'Graph Item ID', 'preset_id' => 'Print Format ID', 'preset_name' => 'Print Format Name', 'format_text' => 'Print Format (Stored)', 'graph_found' => 'Graph Template Found', 'item_found' => 'Template Item Found', 'preset_found' => 'Print Format Found'],
            self::DeviceSources => ['graph_template_id' => 'Graph Template ID', 'graph_template_name' => 'Graph Template', 'item_id' => 'Graph Item ID', 'source_id' => 'Data Source ID', 'source_name' => 'Data Source Name', 'template_id' => 'Data Template ID', 'type_id' => 'Data Source Type ID', 'minimum' => 'Minimum (Stored)', 'maximum' => 'Maximum (Stored)', 'heartbeat' => 'Heartbeat Interval', 'graph_found' => 'Graph Template Found', 'item_found' => 'Template Item Found', 'source_found' => 'Source Found'],
        };
    }
}
