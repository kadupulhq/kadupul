<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Domain;

final readonly class GraphEdit
{
    public const int ID_MAX = 16777215;
    public const int ROW_ID_MAX = 2147483647;
    public const int MAX_BATCH = 100;
    public const array DELETE_MODES = [1, 2];

    /**
     * @param array<string, string> $graphFields
     * @param array<int, string> $inputValues
     */
    public function __construct(
        public string $templateSpec,
        public int $hostId,
        public bool $untemplated,
        public array $graphFields,
        public array $inputValues,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'template_spec' => $this->templateSpec,
            'host_id' => $this->hostId,
            'untemplated' => $this->untemplated,
            'graph_fields' => $this->graphFields,
            'input_values' => $this->inputValues,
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
