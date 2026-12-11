<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

/** Answers with the shape of GraphTemplateEditorGateway::find(), and the form that edits it. */
final class GraphTemplateSnapshot
{
    /** The revision of the items of template 3, as the editor reads it. */
    public const string ITEMS_REVISION = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    /**
     * A few fields of each method; template 3 is the existing one, 0 a new one.
     *
     * @param ?\Closure(array<string, mixed>): array<string, mixed> $tweak changes the answer, for a case the defaults do not reach
     * @return array<string, mixed>
     */
    public static function find(int $id, string $revision, bool $malformed = false, ?\Closure $tweak = null): array
    {
        $existing = $id === 3;
        $field = static fn(string $name, string $method, string $label, string|bool $value, array $more = []): array => $more + ['name' => $name, 'method' => $method,
            'label' => $label, 'description' => '', 'max_length' => null, 'default' => '', 'none' => null, 'options' => null, 'override' => false, 'value' => $value, 'range' => null];
        $numeric = ['range' => [-8388608, 8388607], 'max_length' => 50];
        $fields = [
            $field('title', 'textbox', 'Title (--title)', $existing ? 'Edge <t>' : '', ['max_length' => 255]),
            $field('height', 'textbox', 'Height (--height)', $existing ? '99' : '150', ['override' => $existing] + $numeric),
            $field('width', 'textbox', 'Width (--width)', '600', $numeric),
            $field('slope_mode', 'checkbox', 'Slope Mode (--slope-mode)', true, ['override' => $existing]),
            $field('image_format_id', 'drop_array', 'Image Format (--imgformat)', '1', ['options' => [['value' => '1', 'label' => 'PNG'], ['value' => '3', 'label' => 'SVG']]]),
            $field('auto_scale_opts', 'radio', 'Auto Scale Options', '3', ['override' => $existing, 'options' => [['value' => '1', 'label' => 'Use --alt-autoscale (ignoring given limits)'], ['value' => '3', 'label' => 'Use --alt-autoscale-max']]]),
        ];
        $item = static fn(int $itemId): array => ['id' => $itemId, 'sequence' => $itemId, 'type' => 'AREA', 'consolidation' => 'AVERAGE', 'data_source' => 'Traffic <b> (traffic_in)',
            'text_format' => 'In <i>', 'value' => '', 'hard_return' => $itemId === 12, 'gprint' => null, 'cdef' => null, 'vdef' => null, 'color' => '00FF00'];
        $result = ['template' => $existing ? ['id' => 3, 'name' => 'Edge <i>', 'multiple' => true, 'test_source' => false] : null,
            'graph_template_graph_id' => $existing ? 31 : 0, 'revision' => $existing ? $revision : '', 'graphs' => $existing ? 2 : 0,
            'fields' => $malformed ? [['name' => 'height']] : $fields,
            'items' => $existing ? [$item(11), $item(12)] : [], 'inputs' => $existing ? [['id' => 7, 'name' => 'Input <one>']] : [],
            'items_revision' => $existing ? self::ITEMS_REVISION : ''];

        return $tweak === null ? $result : $tweak($result);
    }

    /**
     * What the editor posts for template 3 when nothing changed from its opened state.
     *
     * @return array<string, mixed>
     */
    public static function posted(string $revision): array
    {
        return ['name' => 'Edge <i>', 'multiple' => '1', 'graph_template_graph_id' => '31', 'revision' => $revision, '_token' => 'csrf-token',
            'parameters' => ['title' => ['value' => 'Edge <t>'], 'height' => ['override' => '1', 'value' => '99'], 'width' => ['value' => '600'],
                'slope_mode' => ['override' => '1', 'value' => '1'], 'image_format_id' => ['value' => '1'], 'auto_scale_opts' => ['override' => '1', 'value' => '3']]];
    }
}
