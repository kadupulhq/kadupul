<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Contract;

use Kadupul\Navigation\Contract\Administration\ListScreen;

enum FunctionReferenceView: string
{
    case GraphCdefs = 'graph-template-cdefs';
    case GraphVdefs = 'graph-template-vdefs';
    case DeviceCdefs = 'device-template-cdefs';
    case DeviceVdefs = 'device-template-vdefs';
    case DataCdefs = 'data-template-cdefs';
    case DataVdefs = 'data-template-vdefs';
    case QueryCdefs = 'query-cdefs';
    case QueryVdefs = 'query-vdefs';
    case AggregateBase = 'aggregate-base-cdefs';
    case AggregateOverrides = 'aggregate-override-cdefs';

    public function title(): string
    {
        return match ($this) {
            self::GraphCdefs => 'Graph Template CDEF References',
            self::GraphVdefs => 'Graph Template VDEF References',
            self::DeviceCdefs => 'Device Template CDEF References',
            self::DeviceVdefs => 'Device Template VDEF References',
            self::DataCdefs => 'Data Template CDEF References',
            self::DataVdefs => 'Data Template VDEF References',
            self::QueryCdefs => 'Data Query CDEF References',
            self::QueryVdefs => 'Data Query VDEF References',
            self::AggregateBase => 'Aggregate Base CDEF References',
            self::AggregateOverrides => 'Aggregate Override CDEF References',
        };
    }

    /** @return list<ListScreen> */
    public function requiredScreens(): array
    {
        return match ($this) {
            self::GraphCdefs => [ListScreen::GraphTemplates],
            self::GraphVdefs => [ListScreen::GraphTemplates],
            self::DeviceCdefs => [ListScreen::DeviceTemplates, ListScreen::GraphTemplates],
            self::DeviceVdefs => [ListScreen::DeviceTemplates, ListScreen::GraphTemplates],
            self::DataCdefs => [ListScreen::DataTemplates, ListScreen::GraphTemplates],
            self::DataVdefs => [ListScreen::DataTemplates, ListScreen::GraphTemplates],
            self::QueryCdefs => [ListScreen::DataQueries, ListScreen::GraphTemplates],
            self::QueryVdefs => [ListScreen::DataQueries, ListScreen::GraphTemplates],
            self::AggregateBase => [ListScreen::AggregateTemplates, ListScreen::GraphTemplates],
            self::AggregateOverrides => [ListScreen::AggregateTemplates, ListScreen::GraphTemplates],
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
        return 'function_reference_' . str_replace('-', '_', $this->value);
    }

    /** @return array<string, string> */
    public function columns(): array
    {
        return ['name' => 'Name', 'id' => 'ID', 'graph_template_id' => 'Graph Template ID',
            'graph_name' => 'Graph Template', 'item_id' => 'Graph Item ID', 'sequence' => 'Sequence',
            'function_id' => 'Function ID', 'function_name' => 'Function Name', 'resolved' => 'Function Found',
            'override_flag' => 'CDEF Override Flag'];
    }
}
