<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Domain;

/**
 * One graph configuration field of an aggregate template as the worker defines
 * it: the legacy `$struct_graph` definition plus the value the template shows.
 * The page keeps no list of fields; it renders whatever the worker offers.
 */
final readonly class AggregateTemplateField
{
    /**
     * @param ?list<array{value: string, label: string}> $options the choices of a list or radio field, null for free text and checkboxes
     * @param ?array{int, int} $range the lowest and highest whole number the stored column holds, for a numeric text field
     */
    public function __construct(
        public string $name,
        public string $method,
        public string $label,
        public string $description,
        public ?int $maxLength,
        public ?string $none,
        public ?array $options,
        public bool $override,
        public string|bool $value,
        public ?array $range,
    ) {}

    /**
     * @param array<mixed> $data one entry of the worker's `fields`
     * @throws \UnexpectedValueException when the entry is not what the worker defines
     */
    public static function fromArray(array $data): self
    {
        $none = $data['none'] ?? null;
        $maxLength = $data['max_length'] ?? null;
        $value = $data['value'] ?? null;
        $options = null;
        if (($data['options'] ?? null) !== null) {
            $options = [];
            if (!is_array($data['options']) || !array_is_list($data['options'])) {
                throw self::malformed();
            }
            foreach ($data['options'] as $option) {
                if (!is_array($option) || !is_string($option['value'] ?? null) || !is_string($option['label'] ?? null)) {
                    throw self::malformed();
                }
                $options[] = ['value' => $option['value'], 'label' => $option['label']];
            }
        }
        $range = $data['range'] ?? null;
        if ($range !== null) {
            if (!is_array($range) || !array_is_list($range) || count($range) !== 2 || !is_int($range[0]) || !is_int($range[1]) || $range[0] > $range[1]) {
                throw self::malformed();
            }
            $range = [$range[0], $range[1]];
        }
        if (!is_string($data['name'] ?? null) || preg_match('/\A[a-z][a-z_]{0,39}\z/D', $data['name']) !== 1
            || !is_string($data['method'] ?? null) || !is_string($data['label'] ?? null) || !is_string($data['description'] ?? null)
            || !is_bool($data['override'] ?? null) || (!is_string($value) && !is_bool($value))
            || ($maxLength !== null && !is_int($maxLength)) || ($none !== null && !is_string($none))
            || (($data['method'] === 'checkbox') !== is_bool($value))) {
            throw self::malformed();
        }

        return new self($data['name'], $data['method'], $data['label'], $data['description'], $maxLength, $none, $options, $data['override'], $value, $range);
    }

    private static function malformed(): \UnexpectedValueException
    {
        return new \UnexpectedValueException('The graph configuration field is malformed.');
    }

    /**
     * Whether a posted whole number lies outside the column that stores it. Text that is not a
     * whole number is not decided here: the legacy validators refuse it with their own message.
     *
     * @param array{int, int} $range
     */
    public static function outOfRange(string $value, array $range): bool
    {
        if (preg_match('/\A-?[0-9]+\z/D', $value) !== 1) {
            return false;
        }
        // More digits than any column holds; this also keeps the cast below exact.
        if (strlen(ltrim($value, '-0')) > 18) {
            return true;
        }

        return (int) $value < $range[0] || (int) $value > $range[1];
    }

    /**
     * @param array{int, int} $range
     * @return array{string, array<string, string>} the message and its parameters for a value outside the column's range
     */
    public static function rangeMessage(array $range): array
    {
        return ['Enter a whole number from %min% to %max%.', ['%min%' => (string) $range[0], '%max%' => (string) $range[1]]];
    }
}
