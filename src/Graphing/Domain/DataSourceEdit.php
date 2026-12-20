<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Domain;

final readonly class DataSourceEdit
{
    public const int ID_MAX = 16777215;
    public const int ROW_ID_MAX = 2147483647;
    public const int MAX_BATCH = 100;
    public const array DELETE_MODES = [1, 2, 3];

    /**
     * @param array<string, mixed> $sourceFields
     * @param array<int, array<string, string>> $rrdFields
     * @param array<int, array{submitted: bool, value: string}> $customValues
     */
    public function __construct(
        public int $dataTemplateId,
        public int $hostId,
        public int $viewRrd,
        public bool $untemplated,
        public array $sourceFields,
        public array $rrdFields,
        public array $customValues,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'data_template_id' => $this->dataTemplateId,
            'host_id' => $this->hostId,
            'view_rrd' => $this->viewRrd,
            'untemplated' => $this->untemplated,
            'source_fields' => $this->sourceFields,
            'rrd_fields' => $this->rrdFields,
            'custom_values' => $this->customValues,
        ];
    }

    /** @param array<string, mixed> $snapshot */
    public static function revision(array $snapshot): string
    {
        return hash('sha256', json_encode(self::canonical($snapshot), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    private static function canonical(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value === null ? '' : (is_scalar($value) ? (string) $value : '');
        }
        if (!array_is_list($value)) {
            ksort($value);
        }
        $normalized = [];
        foreach ($value as $key => $item) {
            $normalized[$key] = self::canonical($item);
        }

        return $normalized;
    }
}
