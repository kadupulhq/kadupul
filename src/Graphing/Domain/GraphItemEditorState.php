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
     * @throws GraphRejected
     */
    public function payload(array $data): array
    {
        $graphTypeId = is_int($data['graph_type_id'] ?? null) ? $data['graph_type_id'] : 4;
        $alpha = self::text($data['alpha'] ?? 'FF', 'alpha', 2);
        if ($alpha !== '' && preg_match('/\A[a-fA-F0-9]{2}\z/D', $alpha) !== 1) {
            throw new GraphRejected('Enter a valid value.', 'alpha');
        }
        $value = self::text($data['value'] ?? '', 'value', 255);
        $textAlign = self::text($data['textalign'] ?? '', 'textalign', 10);
        if ($textAlign !== '' && !in_array($textAlign, ['left', 'right', 'justified', 'center'], true)) {
            throw new GraphRejected('Choose one of the offered values.', 'textalign');
        }
        $textFormat = self::text($data['text_format'] ?? '', 'text_format', 255);
        $rawWidth = self::text($data['line_width'] ?? '1.00', 'line_width', 5);
        if ($rawWidth !== '' && preg_match('/\A(?:[0-9]+[\.,0-9]+|[0-9]+)\z/D', $rawWidth) !== 1) {
            throw new GraphRejected('Enter a valid value.', 'line_width');
        }
        $lineWidth = $rawWidth !== '' ? str_replace(',', '.', $rawWidth) : '1.00';
        if ($graphTypeId === 20 && (!is_numeric($lineWidth) || (float) $lineWidth <= 0.0 || (float) $lineWidth > 99.99)) {
            throw new GraphRejected('Enter a valid value.', 'line_width');
        }
        $dashes = self::text($data['dashes'] ?? '', 'dashes', 20);
        if ($dashes !== '' && preg_match('/\A[0-9]+(?:\.[0-9]+)?(?:,[0-9]+(?:\.[0-9]+)?)*\z/D', $dashes) !== 1) {
            throw new GraphRejected('Enter a valid value.', 'dashes');
        }
        $dashOffset = self::text($data['dash_offset'] ?? '', 'dash_offset', 4);
        if ($dashOffset !== '' && preg_match('/\A[0-9]+\z/D', $dashOffset) !== 1) {
            throw new GraphRejected('Enter a valid value.', 'dash_offset');
        }

        return [
            'task_item_id' => is_int($data['task_item_id'] ?? null) ? $data['task_item_id'] : 0,
            'graph_type_id' => $graphTypeId,
            'color_id' => is_int($data['color_id'] ?? null) ? $data['color_id'] : 0,
            'alpha' => strtoupper($alpha),
            'consolidation_function_id' => is_int($data['consolidation_function_id'] ?? null) ? $data['consolidation_function_id'] : 1,
            'cdef_id' => is_int($data['cdef_id'] ?? null) ? $data['cdef_id'] : 0,
            'vdef_id' => is_int($data['vdef_id'] ?? null) ? $data['vdef_id'] : 0,
            'shift' => (bool) ($data['shift'] ?? false) ? 'on' : '',
            'value' => $value,
            'gprint_id' => is_int($data['gprint_id'] ?? null) ? $data['gprint_id'] : 0,
            'textalign' => $textAlign,
            'text_format' => $textFormat,
            'hard_return' => (bool) ($data['hard_return'] ?? false) ? 'on' : '',
            'line_width' => $lineWidth,
            'dashes' => $dashes,
            'dash_offset' => $dashOffset,
        ];
    }

    private static function text(mixed $raw, string $field, int $maxLength): string
    {
        if (!is_scalar($raw) && $raw !== null) {
            throw new GraphRejected('Enter single-line text.', $field);
        }
        $value = $raw === null ? '' : (string) $raw;
        if (preg_match('/[\r\n\0]/', $value) === 1 || !mb_check_encoding($value, 'UTF-8')) {
            throw new GraphRejected('Enter single-line text.', $field);
        }
        if (mb_strlen($value, 'UTF-8') > $maxLength) {
            throw new GraphRejected('Enter at most %count% characters.', $field, ['%count%' => $maxLength]);
        }

        return $value;
    }
}
