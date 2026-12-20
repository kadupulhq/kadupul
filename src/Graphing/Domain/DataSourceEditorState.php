<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Domain;

final readonly class DataSourceEditorState
{
    /**
     * @param array<int, string> $templates
     * @param array<int, string> $devices
     * @param array<int, string> $dataInputs
     * @param array<int, string> $profiles
     * @param array<int, string> $dataSourceTypes
     * @param array<int, string> $outputFields
     * @param array<string, bool> $editableSourceFields
     * @param array<string, string> $sourceValues
     * @param list<array{id: int, name: string, editable: array<string, bool>, values: array<string, string>}> $rrdItems
     * @param list<array{id: int, name: string, editable: bool, host_derived: bool, host_label: string, secret: bool, has_stored_value: bool, allow_nulls: bool, value: string}> $customFields
     * @param list<array{id: int, title: string}> $relatedGraphs
     */
    public function __construct(
        public int $id,
        public string $title,
        public int $dataTemplateId,
        public string $dataTemplateName,
        public int $hostId,
        public string $hostLabel,
        public bool $active,
        public bool $untemplated,
        public int $viewRrd,
        public array $templates,
        public array $devices,
        public array $dataInputs,
        public array $profiles,
        public array $dataSourceTypes,
        public array $outputFields,
        public array $editableSourceFields,
        public array $sourceValues,
        public array $rrdItems,
        public array $customFields,
        public array $relatedGraphs,
        public ?string $debugOutput,
        public ?string $infoOutput,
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

        $editableSource = [];
        if (is_array($payload['editable_source_fields'] ?? null)) {
            foreach ($payload['editable_source_fields'] as $k => $v) {
                if (is_string($k)) {
                    $editableSource[$k] = (bool) $v;
                }
            }
        }
        $sourceValues = [];
        if (is_array($payload['source_values'] ?? null)) {
            foreach ($payload['source_values'] as $k => $v) {
                if (is_string($k) && is_scalar($v)) {
                    $sourceValues[$k] = (string) $v;
                }
            }
        }

        $rrdItems = [];
        if (is_array($payload['rrd_items'] ?? null)) {
            foreach ($payload['rrd_items'] as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $ed = [];
                if (is_array($row['editable'] ?? null)) {
                    foreach ($row['editable'] as $fk => $fv) {
                        if (is_string($fk)) {
                            $ed[$fk] = (bool) $fv;
                        }
                    }
                }
                $vals = [];
                if (is_array($row['values'] ?? null)) {
                    foreach ($row['values'] as $fk => $fv) {
                        if (is_string($fk) && is_scalar($fv)) {
                            $vals[$fk] = (string) $fv;
                        }
                    }
                }
                $rrdItems[] = [
                    'id' => is_numeric($row['id'] ?? null) ? (int) $row['id'] : 0,
                    'name' => is_scalar($row['name'] ?? null) ? (string) $row['name'] : 'ds',
                    'editable' => $ed,
                    'values' => $vals,
                ];
            }
        }

        $customFields = [];
        if (is_array($payload['custom_fields'] ?? null)) {
            foreach ($payload['custom_fields'] as $cf) {
                if (!is_array($cf) || !is_numeric($cf['id'] ?? null)) {
                    continue;
                }
                $secret = (bool) ($cf['secret'] ?? false);
                $customFields[] = [
                    'id' => (int) $cf['id'],
                    'name' => is_scalar($cf['name'] ?? null) ? (string) $cf['name'] : '',
                    'editable' => (bool) ($cf['editable'] ?? false),
                    'host_derived' => (bool) ($cf['host_derived'] ?? false),
                    'host_label' => is_scalar($cf['host_label'] ?? null) ? (string) $cf['host_label'] : '',
                    'secret' => $secret,
                    'has_stored_value' => (bool) ($cf['has_stored_value'] ?? false),
                    'allow_nulls' => (bool) ($cf['allow_nulls'] ?? true),
                    'value' => $secret ? '' : (is_scalar($cf['value'] ?? null) ? (string) $cf['value'] : ''),
                ];
            }
        }

        $relatedGraphs = [];
        if (is_array($payload['related_graphs'] ?? null)) {
            foreach ($payload['related_graphs'] as $rg) {
                if (is_array($rg) && is_numeric($rg['id'] ?? null)) {
                    $relatedGraphs[] = [
                        'id' => (int) $rg['id'],
                        'title' => is_scalar($rg['title'] ?? null) ? (string) $rg['title'] : '',
                    ];
                }
            }
        }

        return new self(
            id: is_numeric($payload['id'] ?? null) ? (int) $payload['id'] : 0,
            title: is_scalar($payload['title'] ?? null) ? (string) $payload['title'] : '',
            dataTemplateId: is_numeric($payload['data_template_id'] ?? null) ? (int) $payload['data_template_id'] : 0,
            dataTemplateName: is_scalar($payload['data_template_name'] ?? null) ? (string) $payload['data_template_name'] : '',
            hostId: is_numeric($payload['host_id'] ?? null) ? (int) $payload['host_id'] : 0,
            hostLabel: is_scalar($payload['host_label'] ?? null) ? (string) $payload['host_label'] : '',
            active: (bool) ($payload['active'] ?? true),
            untemplated: (bool) ($payload['untemplated'] ?? false),
            viewRrd: is_numeric($payload['view_rrd'] ?? null) ? (int) $payload['view_rrd'] : 0,
            templates: $intMap($payload['templates'] ?? []),
            devices: $intMap($payload['devices'] ?? []),
            dataInputs: $intMap($payload['data_inputs'] ?? []),
            profiles: $intMap($payload['profiles'] ?? []),
            dataSourceTypes: $intMap($payload['data_source_types'] ?? []),
            outputFields: $intMap($payload['output_fields'] ?? []),
            editableSourceFields: $editableSource,
            sourceValues: $sourceValues,
            rrdItems: $rrdItems,
            customFields: $customFields,
            relatedGraphs: $relatedGraphs,
            debugOutput: is_string($payload['debug_output'] ?? null) ? $payload['debug_output'] : null,
            infoOutput: is_string($payload['info_output'] ?? null) ? $payload['info_output'] : null,
            revision: is_string($payload['revision'] ?? null) ? $payload['revision'] : '',
        );
    }

    /** @return array<string, mixed> */
    public function formData(): array
    {
        $data = [
            'data_template_id' => $this->dataTemplateId,
            'host_id' => $this->hostId,
            'revision' => $this->revision,
        ];
        foreach ($this->editableSourceFields as $field => $editable) {
            if (!$editable) {
                continue;
            }
            $val = $this->sourceValues[$field] ?? '';
            $data['ds_' . $field] = match ($field) {
                'active' => $val === 'on',
                'data_input_id', 'data_source_profile_id' => (int) $val,
                default => $val,
            };
        }
        foreach ($this->visibleRrdItems() as $item) {
            $prefix = 'rrd_' . $item['id'] . '_';
            foreach ($item['editable'] as $field => $editable) {
                if (!$editable) {
                    continue;
                }
                $val = $item['values'][$field] ?? '';
                $data[$prefix . $field] = in_array($field, ['data_source_type_id', 'data_input_field_id'], true) ? (int) $val : $val;
            }
        }
        foreach ($this->customFields as $cf) {
            if ($cf['editable']) {
                $data['custom_' . $cf['id']] = $cf['secret'] ? '' : $cf['value'];
            }
        }

        return $data;
    }

    /** @return list<array{id: int, name: string, editable: array<string, bool>, values: array<string, string>}> */
    public function visibleRrdItems(): array
    {
        if ($this->dataTemplateId > 0) {
            return $this->rrdItems;
        }
        foreach ($this->rrdItems as $item) {
            if ($item['id'] === $this->viewRrd) {
                return [$item];
            }
        }

        return $this->rrdItems === [] ? [] : [$this->rrdItems[0]];
    }

    private const int MEDIUMINT_SIGNED_MAX = 8_388_607;

    /**
     * @param array<string, mixed> $data
     * @throws DataSourceRejected
     */
    public function edit(array $data): DataSourceEdit
    {
        $sourceFields = [];
        foreach ($this->editableSourceFields as $field => $editable) {
            if (!$editable) {
                continue;
            }
            $formKey = 'ds_' . $field;
            $raw = $data[$formKey] ?? null;
            if ($field === 'active') {
                $sourceFields[$field] = (bool) $raw ? 'on' : '';
                continue;
            }
            $val = self::singleLine($raw, $formKey, $field === 'name' ? 250 : 255);
            if ($field === 'name' && trim($val) === '') {
                throw new DataSourceRejected('Enter a Data Source Name.', $formKey);
            }
            if ($field === 'rrd_step' && (preg_match('/\A[1-9][0-9]{0,6}\z/D', $val) !== 1 || (int) $val > self::MEDIUMINT_SIGNED_MAX)) {
                throw new DataSourceRejected('Enter a valid positive integer.', $formKey);
            }
            $sourceFields[$field] = $val;
        }
        $rrdFields = [];
        foreach ($this->visibleRrdItems() as $item) {
            $prefix = 'rrd_' . $item['id'] . '_';
            $itemMap = [];
            foreach ($item['editable'] as $field => $editable) {
                if (!$editable) {
                    continue;
                }
                $formKey = $prefix . $field;
                $raw = $data[$formKey] ?? null;
                $maxLen = match ($field) {
                    'data_source_name' => 19,
                    'rrd_minimum', 'rrd_maximum' => 20,
                    default => 10,
                };
                $val = self::singleLine($raw, $formKey, $maxLen);
                if ($field === 'data_source_name' && preg_match('/\A[a-zA-Z0-9_]{1,19}\z/D', $val) !== 1) {
                    throw new DataSourceRejected('Enter a valid Internal Data Source Name (1-19 alphanumeric or underscore characters).', $formKey);
                }
                if (($field === 'rrd_minimum' || $field === 'rrd_maximum') && trim($val) === '') {
                    throw new DataSourceRejected('Enter a valid RRD limit or U.', $formKey);
                }
                if ($field === 'rrd_heartbeat' && (preg_match('/\A[1-9][0-9]{0,6}\z/D', $val) !== 1 || (int) $val > self::MEDIUMINT_SIGNED_MAX)) {
                    throw new DataSourceRejected('Enter a valid positive integer.', $formKey);
                }
                $itemMap[$field] = $val;
            }
            if ($itemMap !== []) {
                $rrdFields[$item['id']] = $itemMap;
            }
        }
        $customValues = [];
        foreach ($this->customFields as $cf) {
            if (!$cf['editable']) {
                continue;
            }
            $formKey = 'custom_' . $cf['id'];
            $raw = $data[$formKey] ?? null;
            $str = self::singleLine($raw, $formKey, 65535);
            if ($cf['secret'] && $str === '' && $cf['has_stored_value']) {
                $customValues[$cf['id']] = ['submitted' => false, 'value' => ''];
            } else {
                $customValues[$cf['id']] = ['submitted' => true, 'value' => $str];
            }
        }

        return new DataSourceEdit(
            dataTemplateId: is_int($data['data_template_id'] ?? null) ? $data['data_template_id'] : $this->dataTemplateId,
            hostId: is_int($data['host_id'] ?? null) ? $data['host_id'] : $this->hostId,
            viewRrd: $this->viewRrd,
            untemplated: $this->untemplated,
            sourceFields: $sourceFields,
            rrdFields: $rrdFields,
            customValues: $customValues,
        );
    }

    private static function singleLine(mixed $raw, string $field, int $maxLength): string
    {
        if (!is_scalar($raw) && $raw !== null) {
            throw new DataSourceRejected('Enter single-line text.', $field);
        }
        $value = $raw === null ? '' : (string) $raw;
        if (preg_match('/[\r\n\0]/', $value) === 1 || !mb_check_encoding($value, 'UTF-8')) {
            throw new DataSourceRejected('Enter single-line text.', $field);
        }
        if (mb_strlen($value, 'UTF-8') > $maxLength) {
            throw new DataSourceRejected('Enter at most %count% characters.', $field, ['%count%' => $maxLength]);
        }

        return $value;
    }
}
