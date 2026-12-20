<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Domain;

/**
 * Snapshot for creating or editing a Data Template.
 */
final readonly class DataTemplateEditorState
{
    /**
     * @param ?array{id: int, name: string} $template
     * @param list<array{id: int, name: string}> $rrdTabs
     * @param array<string, string|int|bool> $values
     * @param list<array{id: int, data_name: string, name: string, help: string, secret: bool, has_stored_secret: bool, disabled: bool, override: bool, value: string, derived_hint: bool}> $customFields
     * @param array<string, array<int|string, string>> $choices
     * @param list<string> $missingOutputWarnings
     */
    public function __construct(
        public ?array $template,
        public int $dataRowId,
        public int $rrdRowId,
        public int $viewRrd,
        public bool $inUse,
        public int $dataSourcesCount,
        public bool $isSnmpGet,
        public int $nonSystemDataInputId,
        public string $dataInputName,
        public bool $hasOutputFieldSelector,
        public string $revision,
        public array $rrdTabs,
        public array $values,
        public array $customFields,
        public array $choices,
        public array $missingOutputWarnings,
    ) {}

    /** @param array<mixed> $data */
    public static function fromArray(array $data): self
    {
        $template = $data['template'] ?? null;
        if (($template !== null && (!is_array($template) || !is_int($template['id'] ?? null) || !is_string($template['name'] ?? null)))
            || !is_int($data['data_template_data_id'] ?? null) || !is_int($data['data_template_rrd_id'] ?? null)
            || !is_int($data['view_rrd'] ?? null) || !is_bool($data['in_use'] ?? null)
            || !is_int($data['data_sources'] ?? null) || !is_bool($data['is_snmp_get'] ?? null)
            || !is_int($data['nonsystem_data_input_id'] ?? null) || !is_string($data['data_input_name'] ?? null)
            || !is_bool($data['has_output_field_selector'] ?? null) || !is_string($data['revision'] ?? null)
            || !is_array($data['rrd_tabs'] ?? null) || !is_array($data['values'] ?? null)
            || !is_array($data['custom_fields'] ?? null) || !is_array($data['choices'] ?? null)
            || !is_array($data['missing_output_warnings'] ?? null)) {
            throw new \UnexpectedValueException('The Data Template snapshot is malformed.');
        }

        $tabs = [];
        foreach ($data['rrd_tabs'] as $tab) {
            if (!is_array($tab) || !is_int($tab['id'] ?? null) || !is_string($tab['name'] ?? null)) {
                throw new \UnexpectedValueException('Invalid RRD tab in Data Template snapshot.');
            }
            $tabs[] = ['id' => $tab['id'], 'name' => $tab['name']];
        }

        $values = [];
        foreach ($data['values'] as $key => $val) {
            if (!is_string($key) || (!is_string($val) && !is_int($val) && !is_bool($val))) {
                throw new \UnexpectedValueException('Invalid value in Data Template snapshot.');
            }
            $values[$key] = $val;
        }

        $customFields = [];
        foreach ($data['custom_fields'] as $field) {
            if (!is_array($field) || !is_int($field['id'] ?? null) || !is_string($field['data_name'] ?? null)
                || !is_string($field['name'] ?? null) || !is_string($field['help'] ?? null)
                || !is_bool($field['secret'] ?? null) || !is_bool($field['has_stored_secret'] ?? null)
                || !is_bool($field['disabled'] ?? null) || !is_bool($field['override'] ?? null)
                || !is_string($field['value'] ?? null) || !is_bool($field['derived_hint'] ?? null)) {
                throw new \UnexpectedValueException('Invalid custom field in Data Template snapshot.');
            }
            $customFields[] = [
                'id' => $field['id'],
                'data_name' => $field['data_name'],
                'name' => $field['name'],
                'help' => $field['help'],
                'secret' => $field['secret'],
                'has_stored_secret' => $field['has_stored_secret'],
                'disabled' => $field['disabled'],
                'override' => $field['override'],
                'value' => $field['secret'] ? '' : $field['value'],
                'derived_hint' => $field['derived_hint'],
            ];
        }

        $choices = [];
        foreach (['data_inputs', 'profiles', 'source_types', 'output_fields'] as $group) {
            if (!is_array($data['choices'][$group] ?? null)) {
                throw new \UnexpectedValueException("Missing choice group $group.");
            }
            $choices[$group] = [];
            foreach ($data['choices'][$group] as $key => $label) {
                if (!is_string($label)) {
                    throw new \UnexpectedValueException("Invalid choice in $group.");
                }
                $choices[$group][(string) $key] = $label;
            }
        }

        $warnings = [];
        foreach ($data['missing_output_warnings'] as $warning) {
            if (!is_string($warning)) {
                throw new \UnexpectedValueException('Invalid warning in Data Template snapshot.');
            }
            $warnings[] = $warning;
        }

        return new self(
            $template === null ? null : ['id' => $template['id'], 'name' => $template['name']],
            $data['data_template_data_id'],
            $data['data_template_rrd_id'],
            $data['view_rrd'],
            $data['in_use'],
            $data['data_sources'],
            $data['is_snmp_get'],
            $data['nonsystem_data_input_id'],
            $data['data_input_name'],
            $data['has_output_field_selector'],
            $data['revision'],
            $tabs,
            $values,
            $customFields,
            $choices,
            $warnings,
        );
    }

    /** @return array<string, mixed> */
    public function formData(): array
    {
        $firstProfile = array_key_first($this->choices['profiles']);
        $defaultProfile = $firstProfile === null ? '1' : (string) $firstProfile;
        $firstInput = array_key_first($this->choices['data_inputs']);
        $defaultInput = $firstInput === null ? '0' : (string) $firstInput;
        $firstOutput = array_key_first($this->choices['output_fields']);
        $defaultOutputField = $firstOutput === null ? '0' : (string) $firstOutput;

        $data = [
            'template_name' => $this->template['name'] ?? '',
            'data_template_data_id' => (string) $this->dataRowId,
            'data_template_rrd_id' => (string) $this->rrdRowId,
            'data_input_id' => (string) ($this->values['data_input_id'] ?? $defaultInput),
            't_name' => ($this->values['t_name'] ?? false) === true,
            'name' => (string) ($this->values['name'] ?? ''),
            't_active' => ($this->values['t_active'] ?? false) === true,
            'active' => ($this->values['active'] ?? true) === true,
            't_data_source_profile_id' => ($this->values['t_data_source_profile_id'] ?? false) === true,
            'data_source_profile_id' => (string) (($this->values['data_source_profile_id'] ?? 0) !== 0 ? $this->values['data_source_profile_id'] : $defaultProfile),
            't_rrd_maximum' => ($this->values['t_rrd_maximum'] ?? false) === true,
            'rrd_maximum' => (string) ($this->values['rrd_maximum'] ?? 'U'),
            't_rrd_minimum' => ($this->values['t_rrd_minimum'] ?? false) === true,
            'rrd_minimum' => (string) ($this->values['rrd_minimum'] ?? '0'),
            't_data_source_type_id' => ($this->values['t_data_source_type_id'] ?? false) === true,
            'data_source_type_id' => (string) ($this->values['data_source_type_id'] ?? '1'),
            't_data_source_name' => ($this->values['t_data_source_name'] ?? false) === true,
            'data_source_name' => (string) ($this->values['data_source_name'] ?? 'ds'),
            't_data_input_field_id' => ($this->values['t_data_input_field_id'] ?? false) === true,
            'data_input_field_id' => (string) (($this->values['data_input_field_id'] ?? 0) !== 0 ? $this->values['data_input_field_id'] : $defaultOutputField),
            'revision' => $this->revision,
        ];

        foreach ($this->customFields as $field) {
            $key = $field['data_name'];
            $data['t_custom_' . $key] = $field['override'];
            $data['custom_' . $key] = $field['secret'] ? '' : $field['value'];
            if ($field['secret']) {
                $data['clear_custom_' . $key] = false;
            }
        }

        return $data;
    }

    /**
     * Converts submitted form data into a validated DataTemplateEdit,
     * preserving stored values for fields that are disabled because the template is in use or derived.
     *
     * @param array<string, mixed> $formData
     * @throws DataTemplateRejected
     */
    public function edit(array $formData): DataTemplateEdit
    {
        $payload = $formData;
        if ($this->inUse) {
            // Disabled controls in HTML forms are omitted on submit; restore immutable stored values;
            // the worker also re-enforces immutability under transaction lock.
            $payload['data_input_id'] = (string) ($this->values['data_input_id'] ?? '0');
            $payload['data_source_name'] = (string) ($this->values['data_source_name'] ?? '');
            $payload['t_data_source_name'] = ($this->values['t_data_source_name'] ?? false) === true;
            $payload['data_source_type_id'] = (string) ($this->values['data_source_type_id'] ?? '1');
            $payload['t_data_source_type_id'] = ($this->values['t_data_source_type_id'] ?? false) === true;
        }
        if (!$this->hasOutputFieldSelector) {
            $payload['data_input_field_id'] = '0';
            $payload['t_data_input_field_id'] = false;
        }

        $customData = [];
        foreach ($this->customFields as $field) {
            $key = $field['data_name'];
            if ($field['disabled']) {
                $customData[$key] = [
                    'override' => $field['override'],
                    'value' => $field['value'],
                    'clear' => false,
                ];
            } else {
                $customData[$key] = [
                    'override' => ($formData['t_custom_' . $key] ?? false) === true,
                    'value' => is_string($formData['custom_' . $key] ?? null) ? $formData['custom_' . $key] : '',
                    'clear' => $field['secret'] && (($formData['clear_custom_' . $key] ?? false) === true),
                ];
            }
        }
        $payload['custom_data'] = $customData;

        return DataTemplateEdit::fromArray($payload);
    }
}
