<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Domain;

/** What the Aggregate Graph and Aggregate Template forms both accept: text, choices, graph parameters and items. */
final class AggregateInput
{
    public const int VALUE_LENGTH = 255;
    /** graph_templates.id, the item ids and color_template are unsigned ints. */
    public const int ID_MAX = 4294967295;
    public const int MAX_PARAMETERS = 64;
    public const int MAX_ITEMS = 500;

    /** @throws AggregateTemplateRejected unless the value is single-line UTF-8 that fits */
    public static function text(string $value, string $field, int $maxLength): void
    {
        if (preg_match('//u', $value) !== 1 || preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
            throw new AggregateTemplateRejected('Enter single-line text.', [], $field);
        }
        if (mb_strlen($value, 'UTF-8') > $maxLength) {
            throw new AggregateTemplateRejected('Enter at most %count% characters.', ['%count%' => (string) $maxLength], $field);
        }
    }

    /**
     * @param array<string, int> $choices field => chosen value
     * @throws AggregateTemplateRejected
     */
    public static function offered(array $choices): void
    {
        foreach ($choices as $field => $value) {
            if ($value < 0 || $value > self::ID_MAX) {
                throw new AggregateTemplateRejected('Choose one of the offered values.', [], $field);
            }
        }
    }

    /**
     * @param array<string, array{override: bool, value?: string|bool}> $parameters
     * @param array<int, array{color_template: int, skip: bool, total: bool}> $items
     * @throws AggregateTemplateRejected
     */
    public static function check(array $parameters, array $items): void
    {
        if (count($parameters) > self::MAX_PARAMETERS || count($items) > self::MAX_ITEMS) {
            throw new AggregateTemplateRejected('Invalid command.');
        }
        foreach ($parameters as $field => $parameter) {
            $value = $parameter['value'] ?? '';
            if (preg_match('/\A[a-z][a-z_]{0,39}\z/D', $field) !== 1) {
                throw new AggregateTemplateRejected('Invalid command.');
            }
            if (is_string($value)) {
                self::text($value, $field, self::VALUE_LENGTH);
            }
        }
        foreach ($items as $id => $item) {
            if ($id < 1 || $id > self::ID_MAX || $item['color_template'] < 0 || $item['color_template'] > self::ID_MAX) {
                throw new AggregateTemplateRejected('Invalid command.');
            }
        }
    }

    /**
     * @param array<mixed> $data a decoded payload
     * @return array<string, array{override: bool, value?: string|bool}>
     * @throws AggregateTemplateRejected
     */
    public static function parameters(array $data): array
    {
        $parameters = [];
        foreach ($data as $field => $parameter) {
            $keys = is_array($parameter) ? array_keys($parameter) : [];
            $value = is_array($parameter) ? $parameter['value'] ?? '' : '';
            if (!is_string($field) || !is_array($parameter) || !is_bool($parameter['override'] ?? null)
                || array_diff($keys, ['override', 'value']) !== [] || (!is_string($value) && !is_bool($value))) {
                throw new AggregateTemplateRejected('Invalid command.');
            }
            $parameters[$field] = $parameter['override'] ? ['override' => true, 'value' => $value] : ['override' => false];
        }

        return $parameters;
    }

    /**
     * @param array<mixed> $data a decoded payload
     * @return array<int, array{color_template: int, skip: bool, total: bool}>
     * @throws AggregateTemplateRejected
     */
    public static function items(array $data): array
    {
        $items = [];
        foreach ($data as $id => $item) {
            if (!is_array($item) || array_diff(array_keys($item), ['color_template', 'skip', 'total']) !== []
                || !is_int($item['color_template'] ?? null) || !is_bool($item['skip'] ?? null)
                || !is_bool($item['total'] ?? null) || preg_match('/\A[1-9][0-9]{0,9}\z/D', (string) $id) !== 1) {
                throw new AggregateTemplateRejected('Invalid command.');
            }
            $items[(int) $id] = ['color_template' => $item['color_template'], 'skip' => $item['skip'], 'total' => $item['total']];
        }

        return $items;
    }
}
