<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Domain;

final readonly class GraphItemEditorState
{
    /**
     * @param array<int, string> $devices
     * @param array<int, string> $dataTemplates
     * @param array<int, string> $taskItems
     * @param array<int, string> $graphTypes
     * @param array<int, string> $colors
     * @param array<int, string> $consolidationFunctions
     * @param array<int, string> $cdefs
     * @param array<int, string> $vdefs
     * @param array<int, string> $gprints
     * @param array<string, string> $values
     */
    public function __construct(
        public int $graphId,
        public string $graphTitle,
        public int $itemId,
        public int $hostFilter,
        public int $dataTemplateFilter,
        public array $devices,
        public array $dataTemplates,
        public array $taskItems,
        public array $graphTypes,
        public array $colors,
        public array $consolidationFunctions,
        public array $cdefs,
        public array $vdefs,
        public array $gprints,
        public array $values,
        public string $revision,
    ) {}

    /** @param array<string, mixed> $payload */
    public static function fromArray(array $payload): self
    {
        $intMap = static function (mixed $raw): array {
            $map = [];
            if (is_array($raw)) {
                foreach ($raw as $k => $v) {
                    if ((is_int($k) || preg_match('/\A-?[0-9]+\z/', $k) === 1) && is_scalar($v)) {
                        $map[(int) $k] = (string) $v;
                    }
                }
            }

            return $map;
        };
        $vals = [];
        if (is_array($payload['values'] ?? null)) {
            foreach ($payload['values'] as $k => $v) {
                if (is_string($k) && is_scalar($v)) {
                    $vals[$k] = (string) $v;
                }
            }
        }

        return new self(
            graphId: is_numeric($payload['graph_id'] ?? null) ? (int) $payload['graph_id'] : 0,
            graphTitle: is_scalar($payload['graph_title'] ?? null) ? (string) $payload['graph_title'] : '',
            itemId: is_numeric($payload['item_id'] ?? null) ? (int) $payload['item_id'] : 0,
            hostFilter: is_numeric($payload['host_filter'] ?? null) ? (int) $payload['host_filter'] : -1,
            dataTemplateFilter: is_numeric($payload['data_template_filter'] ?? null) ? (int) $payload['data_template_filter'] : -1,
            devices: $intMap($payload['devices'] ?? []),
            dataTemplates: $intMap($payload['data_templates'] ?? []),
            taskItems: $intMap($payload['task_items'] ?? []),
            graphTypes: $intMap($payload['graph_types'] ?? []),
            colors: $intMap($payload['colors'] ?? []),
            consolidationFunctions: $intMap($payload['consolidation_functions'] ?? []),
            cdefs: $intMap($payload['cdefs'] ?? []),
            vdefs: $intMap($payload['vdefs'] ?? []),
            gprints: $intMap($payload['gprints'] ?? []),
            values: $vals,
            revision: is_string($payload['revision'] ?? null) ? $payload['revision'] : '',
        );
    }

    /** @return array<string, mixed> */
    public function formData(): array
    {
        return [
            'host_id' => $this->hostFilter,
            'data_template_id' => $this->dataTemplateFilter,
            'task_item_id' => (int) ($this->values['task_item_id'] ?? 0),
            'graph_type_id' => (int) ($this->values['graph_type_id'] ?? 4),
            'color_id' => (int) ($this->values['color_id'] ?? 0),
            'alpha' => strtoupper($this->values['alpha'] ?? 'FF'),
            'consolidation_function_id' => (int) ($this->values['consolidation_function_id'] ?? 1),
            'cdef_id' => (int) ($this->values['cdef_id'] ?? 0),
            'vdef_id' => (int) ($this->values['vdef_id'] ?? 0),
            'shift' => ($this->values['shift'] ?? '') === 'on',
            'value' => $this->values['value'] ?? '',
            'gprint_id' => (int) ($this->values['gprint_id'] ?? 2),
            'textalign' => $this->values['textalign'] ?? '',
            'text_format' => $this->values['text_format'] ?? '',
            'hard_return' => ($this->values['hard_return'] ?? '') === 'on',
            'line_width' => $this->values['line_width'] ?? '1.00',
            'dashes' => $this->values['dashes'] ?? '',
            'dash_offset' => $this->values['dash_offset'] ?? '',
            'revision' => $this->revision,
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function payload(array $data): array
    {
        return [
            'task_item_id' => is_int($data['task_item_id'] ?? null) ? $data['task_item_id'] : 0,
            'graph_type_id' => is_int($data['graph_type_id'] ?? null) ? $data['graph_type_id'] : 4,
            'color_id' => is_int($data['color_id'] ?? null) ? $data['color_id'] : 0,
            'alpha' => is_scalar($data['alpha'] ?? null) ? strtoupper((string) $data['alpha']) : 'FF',
            'consolidation_function_id' => is_int($data['consolidation_function_id'] ?? null) ? $data['consolidation_function_id'] : 1,
            'cdef_id' => is_int($data['cdef_id'] ?? null) ? $data['cdef_id'] : 0,
            'vdef_id' => is_int($data['vdef_id'] ?? null) ? $data['vdef_id'] : 0,
            'shift' => (bool) ($data['shift'] ?? false) ? 'on' : '',
            'value' => is_scalar($data['value'] ?? null) ? (string) $data['value'] : '',
            'gprint_id' => is_int($data['gprint_id'] ?? null) ? $data['gprint_id'] : 0,
            'textalign' => is_scalar($data['textalign'] ?? null) ? (string) $data['textalign'] : '',
            'text_format' => is_scalar($data['text_format'] ?? null) ? (string) $data['text_format'] : '',
            'hard_return' => (bool) ($data['hard_return'] ?? false) ? 'on' : '',
            'line_width' => is_scalar($data['line_width'] ?? null) ? (string) $data['line_width'] : '1.00',
            'dashes' => is_scalar($data['dashes'] ?? null) ? (string) $data['dashes'] : '',
            'dash_offset' => is_scalar($data['dash_offset'] ?? null) ? (string) $data['dash_offset'] : '',
        ];
    }
}
