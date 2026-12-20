<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Domain;

final readonly class GraphEditorState
{
    /**
     * @param array<string, string> $templates
     * @param array<int, string> $devices
     * @param array<int, string> $imageFormats
     * @param array<string, bool> $editableGraphFields
     * @param array<string, string> $graphValues
     * @param list<array{id: int, name: string, column_name: string, kind: string, choices: array<string, string>, value: string}> $inputFields
     * @param list<array{id: int, sequence: int, type: string, data_source: string, cf: string, text_format: string, value: string, color_hex: string, hard_return: bool}> $items
     * @param list<array{id: int, name: string}> $relatedDataSources
     */
    public function __construct(
        public int $id,
        public string $title,
        public int $graphTemplateId,
        public string $templateSpec,
        public string $graphTemplateName,
        public int $hostId,
        public string $hostLabel,
        public bool $multiDevice,
        public bool $locked,
        public bool $untemplated,
        public bool $canChangeTemplate,
        public bool $canChangeDevice,
        public array $templates,
        public array $devices,
        public array $imageFormats,
        public array $editableGraphFields,
        public array $graphValues,
        public array $inputFields,
        public array $items,
        public array $relatedDataSources,
        public ?string $debugCommand,
        public ?string $debugOutput,
        public string $revision,
    ) {}

    /** @param array<string, mixed> $payload */
    public static function fromArray(array $payload): self
    {
        $strMap = static function (mixed $raw): array {
            $map = [];
            if (is_array($raw)) {
                foreach ($raw as $k => $v) {
                    if (is_scalar($v)) {
                        $map[(string) $k] = (string) $v;
                    }
                }
            }

            return $map;
        };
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

        $editableGraph = [];
        if (is_array($payload['editable_graph_fields'] ?? null)) {
            foreach ($payload['editable_graph_fields'] as $k => $v) {
                if (is_string($k)) {
                    $editableGraph[$k] = (bool) $v;
                }
            }
        }
        $graphValues = [];
        if (is_array($payload['graph_values'] ?? null)) {
            foreach ($payload['graph_values'] as $k => $v) {
                if (is_string($k) && is_scalar($v)) {
                    $graphValues[$k] = (string) $v;
                }
            }
        }

        $inputFields = [];
        if (is_array($payload['input_fields'] ?? null)) {
            foreach ($payload['input_fields'] as $inf) {
                if (!is_array($inf) || !is_numeric($inf['id'] ?? null)) {
                    continue;
                }
                $inputFields[] = [
                    'id' => (int) $inf['id'],
                    'name' => is_scalar($inf['name'] ?? null) ? (string) $inf['name'] : '',
                    'column_name' => is_scalar($inf['column_name'] ?? null) ? (string) $inf['column_name'] : '',
                    'kind' => is_scalar($inf['kind'] ?? null) ? (string) $inf['kind'] : 'text',
                    'choices' => $strMap($inf['choices'] ?? []),
                    'value' => is_scalar($inf['value'] ?? null) ? (string) $inf['value'] : '',
                ];
            }
        }

        $items = [];
        if (is_array($payload['items'] ?? null)) {
            foreach ($payload['items'] as $it) {
                if (!is_array($it) || !is_numeric($it['id'] ?? null)) {
                    continue;
                }
                $items[] = [
                    'id' => (int) $it['id'],
                    'sequence' => is_numeric($it['sequence'] ?? null) ? (int) $it['sequence'] : 0,
                    'type' => is_scalar($it['type'] ?? null) ? (string) $it['type'] : '',
                    'data_source' => is_scalar($it['data_source'] ?? null) ? (string) $it['data_source'] : '',
                    'cf' => is_scalar($it['cf'] ?? null) ? (string) $it['cf'] : '',
                    'text_format' => is_scalar($it['text_format'] ?? null) ? (string) $it['text_format'] : '',
                    'value' => is_scalar($it['value'] ?? null) ? (string) $it['value'] : '',
                    'color_hex' => is_scalar($it['color_hex'] ?? null) ? (string) $it['color_hex'] : '',
                    'hard_return' => (bool) ($it['hard_return'] ?? false),
                ];
            }
        }

        $relatedDs = [];
        if (is_array($payload['related_data_sources'] ?? null)) {
            foreach ($payload['related_data_sources'] as $ds) {
                if (is_array($ds) && is_numeric($ds['id'] ?? null)) {
                    $relatedDs[] = [
                        'id' => (int) $ds['id'],
                        'name' => is_scalar($ds['name'] ?? null) ? (string) $ds['name'] : '',
                    ];
                }
            }
        }

        return new self(
            id: is_numeric($payload['id'] ?? null) ? (int) $payload['id'] : 0,
            title: is_scalar($payload['title'] ?? null) ? (string) $payload['title'] : '',
            graphTemplateId: is_numeric($payload['graph_template_id'] ?? null) ? (int) $payload['graph_template_id'] : 0,
            templateSpec: is_scalar($payload['template_spec'] ?? null) ? (string) $payload['template_spec'] : '0',
            graphTemplateName: is_scalar($payload['graph_template_name'] ?? null) ? (string) $payload['graph_template_name'] : '',
            hostId: is_numeric($payload['host_id'] ?? null) ? (int) $payload['host_id'] : 0,
            hostLabel: is_scalar($payload['host_label'] ?? null) ? (string) $payload['host_label'] : '',
            multiDevice: (bool) ($payload['multi_device'] ?? false),
            locked: (bool) ($payload['locked'] ?? false),
            untemplated: (bool) ($payload['untemplated'] ?? false),
            canChangeTemplate: (bool) ($payload['can_change_template'] ?? true),
            canChangeDevice: (bool) ($payload['can_change_device'] ?? true),
            templates: $strMap($payload['templates'] ?? []),
            devices: $intMap($payload['devices'] ?? []),
            imageFormats: $intMap($payload['image_formats'] ?? []),
            editableGraphFields: $editableGraph,
            graphValues: $graphValues,
            inputFields: $inputFields,
            items: $items,
            relatedDataSources: $relatedDs,
            debugCommand: is_string($payload['debug_command'] ?? null) ? $payload['debug_command'] : null,
            debugOutput: is_string($payload['debug_output'] ?? null) ? $payload['debug_output'] : null,
            revision: is_string($payload['revision'] ?? null) ? $payload['revision'] : '',
        );
    }

    /** @return array<string, mixed> */
    public function formData(): array
    {
        $data = [
            'revision' => $this->revision,
        ];
        if ($this->canChangeTemplate) {
            $data['template_spec'] = $this->templateSpec;
        }
        if ($this->canChangeDevice) {
            $data['host_id'] = $this->hostId;
        }
        foreach ($this->editableGraphFields as $field => $editable) {
            if (!$editable) {
                continue;
            }
            $val = $this->graphValues[$field] ?? '';
            $data['g_' . $field] = in_array($field, ['slope_mode', 'auto_scale', 'auto_scale_log', 'scale_log_units', 'auto_scale_rigid', 'auto_padding', 'alt_y_grid', 'no_gridfit', 'dynamic_labels', 'force_rules_legend'], true)
                ? ($val === 'on')
                : ($field === 'image_format_id' ? (int) $val : $val);
        }
        foreach ($this->inputFields as $inf) {
            $data['inp_' . $inf['id']] = $inf['kind'] === 'checkbox' ? ($inf['value'] === 'on') : $inf['value'];
        }

        return $data;
    }

    private const int MEDIUMINT_SIGNED_MAX = 8_388_607;

    private const array COLUMN_MAX_LENGTHS = [
        'title' => 255,
        'vertical_label' => 200,
        'right_axis_label' => 200,
        'upper_limit' => 20,
        'lower_limit' => 20,
        'unit_value' => 20,
        'right_axis' => 20,
        'tab_width' => 20,
        'unit_length' => 10,
        'right_axis_formatter' => 10,
        'left_axis_formatter' => 10,
        'unit_exponent_value' => 5,
        'height' => 7,
        'width' => 7,
        'base_value' => 7,
        'right_axis_format' => 7,
        'textalign' => 10,
        'dashes' => 20,
        'dash_offset' => 4,
        'line_width' => 5,
    ];

    public static function maxLengthForColumn(string $column): int
    {
        return self::COLUMN_MAX_LENGTHS[$column] ?? 255;
    }

    /**
     * @param array<string, mixed> $data
     * @throws GraphRejected
     */
    public function edit(array $data): GraphEdit
    {
        $graphFields = [];
        foreach ($this->editableGraphFields as $field => $editable) {
            if (!$editable) {
                continue;
            }
            $formKey = 'g_' . $field;
            $raw = $data[$formKey] ?? null;
            if (in_array($field, ['slope_mode', 'auto_scale', 'auto_scale_log', 'scale_log_units', 'auto_scale_rigid', 'auto_padding', 'alt_y_grid', 'no_gridfit', 'dynamic_labels', 'force_rules_legend'], true)) {
                $graphFields[$field] = (bool) $raw ? 'on' : '';
            } elseif ($field === 'image_format_id') {
                $graphFields[$field] = is_int($raw) || (is_string($raw) && ctype_digit($raw)) ? (string) $raw : '1';
            } else {
                $val = self::singleLine($raw, $formKey, self::maxLengthForColumn($field));
                if ($field === 'title' && trim($val) === '') {
                    throw new GraphRejected('Enter a Graph Title.', $formKey);
                }
                if (in_array($field, ['height', 'width', 'base_value'], true)
                    && (preg_match('/\A[1-9][0-9]{0,6}\z/D', $val) !== 1 || (int) $val > self::MEDIUMINT_SIGNED_MAX)) {
                    throw new GraphRejected('Enter a valid positive integer.', $formKey);
                }
                if ($field === 'right_axis_format' && $val !== ''
                    && (preg_match('/\A(?:0|[1-9][0-9]{0,6})\z/D', $val) !== 1 || (int) $val > self::MEDIUMINT_SIGNED_MAX)) {
                    throw new GraphRejected('Enter a valid integer.', $formKey);
                }
                $graphFields[$field] = $val;
            }
        }
        $inputValues = [];
        foreach ($this->inputFields as $inf) {
            $formKey = 'inp_' . $inf['id'];
            $raw = $data[$formKey] ?? null;
            if ($inf['kind'] === 'checkbox') {
                $inputValues[$inf['id']] = (bool) $raw ? 'on' : '';
            } else {
                $inputValues[$inf['id']] = self::singleLine($raw, $formKey, self::maxLengthForColumn($inf['column_name']));
            }
        }

        return new GraphEdit(
            templateSpec: $this->canChangeTemplate && is_string($data['template_spec'] ?? null) ? $data['template_spec'] : $this->templateSpec,
            hostId: $this->canChangeDevice && is_int($data['host_id'] ?? null) ? $data['host_id'] : $this->hostId,
            untemplated: $this->untemplated,
            graphFields: $graphFields,
            inputValues: $inputValues,
        );
    }

    private static function singleLine(mixed $raw, string $field, int $maxLength): string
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
