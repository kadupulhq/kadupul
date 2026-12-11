<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

/** Answers with the shape of AggregateTemplateEditorGateway::find(), and the form that edits them. */
final class AggregateTemplateSnapshot
{
    /**
     * A few fields of each method, template 3 as the existing one and graph template 5 as the chosen one.
     *
     * @param ?\Closure(array<string, mixed>): array<string, mixed> $tweak changes the answer, for a case the defaults do not reach
     * @return array<string, mixed>
     */
    public static function find(int $id, int $graphTemplateId, string $revision, bool $malformed = false, ?\Closure $tweak = null): array
    {
        $graphTemplates = [['id' => 5, 'name' => 'Traffic <b>'], ['id' => 6, 'name' => 'Traffic <b>']];
        if ($id === 0 && $graphTemplateId === 0) {
            return ['template' => null, 'graph_template' => null, 'revision' => '', 'graphs' => 0, 'graph_templates' => $graphTemplates];
        }
        $existing = $id === 3;
        $field = static fn(string $name, string $method, string $label, string|bool $value, array $more = []): array => $more + ['name' => $name, 'method' => $method, 'label' => $label, 'description' => $label . ' description',
            'max_length' => null, 'default' => '', 'none' => null, 'options' => null, 'override' => false, 'value' => $value, 'range' => null];
        $numeric = ['range' => [-8388608, 8388607], 'max_length' => 50];
        $fields = [
            $field('height', 'textbox', 'Height (--height)', $existing ? '99' : '150', ['override' => $existing] + $numeric),
            $field('width', 'textbox', 'Width (--width)', '600', $numeric),
            $field('base_value', 'textbox', 'Base Value (--base)', '1000', $numeric),
            $field('vertical_label', 'textbox', 'Vertical Label (--vertical-label)', $existing ? 'p<x>' : 'bits', ['max_length' => 255, 'override' => $existing]),
            $field('slope_mode', 'checkbox', 'Slope Mode (--slope-mode)', true, ['override' => $existing]),
            $field('image_format_id', 'drop_array', 'Image Format (--imgformat)', '1', ['options' => [['value' => '1', 'label' => 'PNG'], ['value' => '3', 'label' => 'SVG']]]),
            $field('auto_scale_opts', 'radio', 'Auto Scale Options', '3', ['override' => $existing, 'options' => [['value' => '1', 'label' => 'Use --alt-autoscale (ignoring given limits)'], ['value' => '3', 'label' => 'Use --alt-autoscale-min (accepting an upper limit)']]]),
            $field('right_axis_format', 'drop_sql', 'Right Axis Format (--right-axis-format <format>)', '0', ['none' => 'None', 'override' => $existing, 'options' => [['value' => '8388607', 'label' => 'Format <one>']]]),
        ];
        $template = $existing ? ['id' => 3, 'name' => 'Edge <i>', 'graph_template_id' => 5, 'gprint_prefix' => 'pfx', 'gprint_format' => true, 'graph_type' => 4, 'total' => 2, 'total_type' => 1, 'total_prefix' => 'Sum', 'order_type' => 4] : null;
        $item = static fn(int $id, string $title, string $color, bool $forced, bool $skip, bool $total): array => ['id' => $id, 'title' => $title, 'type' => 'AREA', 'consolidation' => 'AVERAGE', 'color' => $color,
            'hard_return' => $id === 13, 'forced' => $forced, 'color_template' => $id === 11 && $existing ? 4 : 0, 'skip' => $skip, 'total' => $total];
        $result = ['template' => $template, 'graph_template' => ['id' => 5, 'name' => 'Traffic <b>'], 'revision' => $existing ? $revision : '', 'graphs' => $existing ? 2 : 0, 'graph_templates' => $graphTemplates,
            'fields' => $malformed ? [['name' => 'height']] : $fields,
            'items' => [$item(11, 'Inbound', '00FF00', false, false, true), $item(12, 'HRULE: 5', '', true, $existing, false), $item(13, 'Outbound', '', false, false, true)],
            'color_templates' => [['id' => 4, 'name' => 'Blue <team>']], 'helpers' => '|host_description|, |query_ifIndex|',
            'choices' => ['graph_type' => [['value' => '0', 'label' => 'Keep Graph Types'], ['value' => '4', 'label' => 'Convert to LINE1 Graph'], ['value' => '8', 'label' => 'Convert to AREA/STACK Graph']],
                'total' => [['value' => '1', 'label' => 'No Totals'], ['value' => '2', 'label' => 'Print All Legend Items']],
                'total_type' => [['value' => '1', 'label' => 'Total Similar Data Sources'], ['value' => '2', 'label' => 'Total All Data Sources']],
                'order_type' => [['value' => '1', 'label' => 'No Reordering'], ['value' => '4', 'label' => 'Base Graph Order']]],
            'defaults' => ['graph_type' => 8, 'total' => 1, 'total_type' => 1, 'order_type' => 1]];

        return $tweak === null ? $result : $tweak($result);
    }

    /**
     * What the editor posts for template 3 when nothing changed from its opened state, with an item totaled.
     *
     * @return array<string, mixed>
     */
    public static function posted(string $revision): array
    {
        return ['name' => 'Edge <i>', 'gprint_prefix' => 'pfx', 'gprint_format' => '1', 'graph_type' => '4', 'total' => '2', 'total_type' => '1', 'total_prefix' => 'Sum', 'order_type' => '4',
            'revision' => $revision, '_token' => 'csrf-token',
            'parameters' => ['height' => ['override' => '1', 'value' => '99'], 'slope_mode' => ['override' => '1', 'value' => '1'], 'auto_scale_opts' => ['override' => '1', 'value' => '3'],
                'right_axis_format' => ['override' => '1', 'value' => '0']],
            'items' => [11 => ['color_template' => '4', 'total' => '1'], 13 => ['skip' => '1']]];
    }
}
