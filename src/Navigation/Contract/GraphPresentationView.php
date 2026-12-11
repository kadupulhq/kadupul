<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Contract;

use Kadupul\Navigation\Contract\Administration\ListScreen;

enum GraphPresentationView: string
{
    case GraphScaling = 'graph-scaling';
    case GraphGrid = 'graph-grid';
    case GraphAxes = 'graph-axes';
    case GraphLegend = 'graph-legend';
    case GraphUnits = 'graph-units';
    case AggregateScaling = 'aggregate-scaling';
    case AggregateGrid = 'aggregate-grid';
    case AggregateAxes = 'aggregate-axes';
    case AggregateLegend = 'aggregate-legend';
    case AggregateUnits = 'aggregate-units';

    public function title(): string
    {
        return match ($this) {
            self::GraphScaling => 'Graph Template Scaling Settings',
            self::GraphGrid => 'Graph Template Grid Settings',
            self::GraphAxes => 'Graph Template Axes Settings',
            self::GraphLegend => 'Graph Template Legend Settings',
            self::GraphUnits => 'Graph Template Units Settings',
            self::AggregateScaling => 'Aggregate Template Scaling Settings',
            self::AggregateGrid => 'Aggregate Template Grid Settings',
            self::AggregateAxes => 'Aggregate Template Axes Settings',
            self::AggregateLegend => 'Aggregate Template Legend Settings',
            self::AggregateUnits => 'Aggregate Template Units Settings',
        };
    }

    public function isAggregate(): bool
    {
        return in_array($this, [self::AggregateScaling, self::AggregateGrid, self::AggregateAxes, self::AggregateLegend, self::AggregateUnits], true);
    }

    public function parentScreen(): ListScreen
    {
        return $this->isAggregate() ? ListScreen::AggregateTemplates : ListScreen::GraphTemplates;
    }

    /** @return list<ListScreen> */
    public function requiredScreens(): array
    {
        return [$this->parentScreen()];
    }

    public function maximumId(): int
    {
        return $this->isAggregate() ? 4294967295 : 16777215;
    }

    public function route(): string
    {
        return 'presentation_' . str_replace('-', '_', $this->value);
    }

    /** @return array<string, string> Display and sort allowlist. */
    public function columns(): array
    {
        return ['name' => 'Setting', 'definition_id' => 'Definition ID', 'value' => 'Stored Value',
            'override_flag' => $this->isAggregate() ? 'Apply Aggregate Override' : 'Allow Instance Override'];
    }

    /** @return array<string, string> Fixed storage fields and display labels. */
    public function fields(): array
    {
        return match ($this) {
            self::GraphScaling, self::AggregateScaling => ['auto_scale' => 'Auto Scale', 'auto_scale_opts' => 'Auto Scale Option ID', 'auto_scale_log' => 'Logarithmic Scaling', 'scale_log_units' => 'SI Logarithmic Units', 'auto_scale_rigid' => 'Rigid Boundaries', 'auto_padding' => 'Automatic Padding', 'lower_limit' => 'Lower Limit', 'upper_limit' => 'Upper Limit'],
            self::GraphGrid, self::AggregateGrid => ['unit_value' => 'Unit Grid Value', 'alt_y_grid' => 'Alternative Y Grid', 'no_gridfit' => 'Disable Grid Fitting'],
            self::GraphAxes, self::AggregateAxes => ['right_axis' => 'Right Axis Scale and Shift', 'right_axis_label' => 'Right Axis Label', 'right_axis_format' => 'Right Axis Format ID', 'right_axis_formatter' => 'Right Axis Formatter', 'left_axis_formatter' => 'Left Axis Formatter'],
            self::GraphLegend, self::AggregateLegend => ['dynamic_labels' => 'Dynamic Labels', 'force_rules_legend' => 'Force Rules Legend', 'legend_position' => 'Legend Position', 'legend_direction' => 'Legend Direction', 'tab_width' => 'Legend Tab Width'],
            self::GraphUnits, self::AggregateUnits => ['base_value' => 'Base Value', 'grouping' => 'Digit Grouping', 'unit_exponent_value' => 'Unit Exponent', 'unit_length' => 'Unit Length'],
        };
    }
}
