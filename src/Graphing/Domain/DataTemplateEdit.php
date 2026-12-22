<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Domain;

/**
 * Validated payload for creating or updating a Data Template, its Data Source row,
 * its currently selected RRD item, and its Custom Data inputs.
 */
final readonly class DataTemplateEdit
{
    public const int ROW_ID_MAX = 4294967295;
    private const string RRD_MIN_PATTERN = '/\A(?:U|-?(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)(?:[eE][+-]?[0-9]+)?)\z/D';
    private const string RRD_MAX_PATTERN = '/\A(?:U|\|query_ifSpeed\||-?(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)(?:[eE][+-]?[0-9]+)?)\z/D';

    /**
     * @param array<string, array{override: bool, value: string, clear: bool}> $customData
     */
    public function __construct(
        public string $templateName,
        public int $dataTemplateDataId,
        public int $dataTemplateRrdId,
        public int $dataInputId,
        public bool $tName,
        public string $name,
        public bool $tActive,
        public bool $active,
        public bool $tDataSourceProfileId,
        public int $dataSourceProfileId,
        public bool $tRrdMaximum,
        public string $rrdMaximum,
        public bool $tRrdMinimum,
        public string $rrdMinimum,
        public bool $tDataSourceTypeId,
        public int $dataSourceTypeId,
        public bool $tDataSourceName,
        public string $dataSourceName,
        public bool $tDataInputFieldId,
        public int $dataInputFieldId,
        public array $customData,
    ) {}

    /**
     * @param array<string, mixed> $data
     * @throws DataTemplateRejected
     */
    public static function fromArray(array $data): self
    {
        $templateName = trim(self::text($data['template_name'] ?? null, 'template_name', DataTemplateSelection::NAME_LENGTH));
        if ($templateName === '') {
            throw new DataTemplateRejected('Enter a Data Template name.', [], 'template_name');
        }
        $dataRowId = self::int($data['data_template_data_id'] ?? 0, 0, self::ROW_ID_MAX, 'data_template_data_id');
        $rrdRowId = self::int($data['data_template_rrd_id'] ?? 0, 0, self::ROW_ID_MAX, 'data_template_rrd_id');
        $dataInputId = self::int($data['data_input_id'] ?? 0, 0, DataTemplateSelection::ID_MAX, 'data_input_id');

        $tName = ($data['t_name'] ?? false) === true;
        $name = trim(self::text($data['name'] ?? '', 'name', 250));
        if (!$tName && $name === '') {
            throw new DataTemplateRejected('Enter a Data Source name or allow override.', [], 'name');
        }

        $tActive = ($data['t_active'] ?? false) === true;
        $active = ($data['active'] ?? false) === true;
        $tProfile = ($data['t_data_source_profile_id'] ?? false) === true;
        $profileId = self::int($data['data_source_profile_id'] ?? 0, 1, DataTemplateSelection::ID_MAX, 'data_source_profile_id');

        $tRrdMax = ($data['t_rrd_maximum'] ?? false) === true;
        $rrdMax = self::text($data['rrd_maximum'] ?? '', 'rrd_maximum', 20);
        if (!$tRrdMax && $rrdMax === '') {
            throw new DataTemplateRejected('Enter a valid maximum value.', [], 'rrd_maximum');
        }
        if ($rrdMax !== '' && preg_match(self::RRD_MAX_PATTERN, $rrdMax) !== 1) {
            throw new DataTemplateRejected('Enter a valid maximum value.', [], 'rrd_maximum');
        }

        $tRrdMin = ($data['t_rrd_minimum'] ?? false) === true;
        $rrdMin = self::text($data['rrd_minimum'] ?? '', 'rrd_minimum', 20);
        if (!$tRrdMin && $rrdMin === '') {
            throw new DataTemplateRejected('Enter a valid minimum value.', [], 'rrd_minimum');
        }
        if ($rrdMin !== '' && preg_match(self::RRD_MIN_PATTERN, $rrdMin) !== 1) {
            throw new DataTemplateRejected('Enter a valid minimum value.', [], 'rrd_minimum');
        }

        if ($rrdMin !== '' && $rrdMax !== '' && $rrdMin !== 'U' && $rrdMax !== 'U'
            && is_numeric($rrdMin) && is_numeric($rrdMax) && (float) $rrdMin >= (float) $rrdMax) {
            throw new DataTemplateRejected('The Maximum Value must be larger than the Minimum Value.', [], 'rrd_maximum');
        }

        $tSourceType = ($data['t_data_source_type_id'] ?? false) === true;
        $sourceTypeId = self::int($data['data_source_type_id'] ?? 1, 1, 255, 'data_source_type_id');

        $tSourceName = ($data['t_data_source_name'] ?? false) === true;
        $sourceName = self::text($data['data_source_name'] ?? '', 'data_source_name', 19);
        if (!$tSourceName && $sourceName === '') {
            throw new DataTemplateRejected('Enter an internal Data Source name.', [], 'data_source_name');
        }
        if ($sourceName !== '' && preg_match('/\A[a-zA-Z0-9_]{1,19}\z/D', $sourceName) !== 1) {
            throw new DataTemplateRejected('Use 1 to 19 letters, numbers, or underscores.', [], 'data_source_name');
        }

        $tFieldId = ($data['t_data_input_field_id'] ?? false) === true;
        $fieldId = self::int($data['data_input_field_id'] ?? 0, 0, self::ROW_ID_MAX, 'data_input_field_id');

        $rawCustom = is_array($data['custom_data'] ?? null) ? $data['custom_data'] : [];
        $custom = [];
        foreach ($rawCustom as $dataName => $entry) {
            if (!is_string($dataName) || preg_match('/\A[a-zA-Z0-9_-]{1,64}\z/D', $dataName) !== 1 || !is_array($entry)) {
                throw new DataTemplateRejected('Invalid custom data field.');
            }
            $custom[$dataName] = [
                'override' => ($entry['override'] ?? false) === true,
                'value' => self::text($entry['value'] ?? '', 'custom_' . $dataName, 1024),
                'clear' => ($entry['clear'] ?? false) === true,
            ];
        }

        return new self(
            $templateName,
            $dataRowId,
            $rrdRowId,
            $dataInputId,
            $tName,
            $name,
            $tActive,
            $active,
            $tProfile,
            $profileId,
            $tRrdMax,
            $rrdMax,
            $tRrdMin,
            $rrdMin,
            $tSourceType,
            $sourceTypeId,
            $tSourceName,
            $sourceName,
            $tFieldId,
            $fieldId,
            $custom,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'template_name' => $this->templateName,
            'data_template_data_id' => $this->dataTemplateDataId,
            'data_template_rrd_id' => $this->dataTemplateRrdId,
            'data_input_id' => $this->dataInputId,
            't_name' => $this->tName,
            'name' => $this->name,
            't_active' => $this->tActive,
            'active' => $this->active,
            't_data_source_profile_id' => $this->tDataSourceProfileId,
            'data_source_profile_id' => $this->dataSourceProfileId,
            't_rrd_maximum' => $this->tRrdMaximum,
            'rrd_maximum' => $this->rrdMaximum,
            't_rrd_minimum' => $this->tRrdMinimum,
            'rrd_minimum' => $this->rrdMinimum,
            't_data_source_type_id' => $this->tDataSourceTypeId,
            'data_source_type_id' => $this->dataSourceTypeId,
            't_data_source_name' => $this->tDataSourceName,
            'data_source_name' => $this->dataSourceName,
            't_data_input_field_id' => $this->tDataInputFieldId,
            'data_input_field_id' => $this->dataInputFieldId,
            'custom_data' => $this->customData,
        ];
    }

    /**
     * Computes the optimistic-concurrency revision across data_template, data_template_data,
     * all data_template_rrd rows, custom data, and usage count.
     *
     * @param array<string, mixed> $snapshot
     */
    public static function revision(array $snapshot): string
    {
        return hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR));
    }

    /**
     * Custom Data field tooltip selection rule matching legacy data_templates.php.
     *
     * @param array<string, mixed> $field
     * @param array<string, array<string, mixed>> $hostFields
     */
    public static function customFieldHelp(array $field, array $hostFields): string
    {
        $dataName = is_string($field['data_name'] ?? null) ? $field['data_name'] : '';
        if ($dataName === 'management_ip' && is_string($hostFields['hostname']['description'] ?? null)) {
            return $hostFields['hostname']['description'];
        }
        if ($dataName !== '' && is_string($hostFields[$dataName]['description'] ?? null)) {
            return $hostFields[$dataName]['description'];
        }

        return is_string($field['name'] ?? null) ? $field['name'] : $dataName;
    }

    private static function int(mixed $raw, int $min, int $max, string $field): int
    {
        if (is_int($raw)) {
            $value = $raw;
        } elseif (is_string($raw) && $raw === '') {
            $value = 0;
        } elseif (is_string($raw) && preg_match('/\A(?:0|[1-9][0-9]{0,9})\z/D', $raw) === 1) {
            $value = (int) $raw;
        } else {
            throw new DataTemplateRejected('Choose one of the offered values.', [], $field);
        }
        if ($value < $min || $value > $max) {
            throw new DataTemplateRejected('Choose one of the offered values.', [], $field);
        }

        return $value;
    }

    private static function text(mixed $raw, string $field, int $maxLength): string
    {
        if (!is_string($raw) || preg_match('/[\r\n\0]/', $raw) === 1 || !mb_check_encoding($raw, 'UTF-8')) {
            throw new DataTemplateRejected('Enter single-line text.', [], $field);
        }
        if (mb_strlen($raw, 'UTF-8') > $maxLength) {
            throw new DataTemplateRejected('Enter at most %count% characters.', ['%count%' => (string) $maxLength], $field);
        }

        return $raw;
    }
}
