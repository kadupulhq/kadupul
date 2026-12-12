<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Domain\Settings;

/**
 * One row of a settings tab, as include/global_settings.php and the
 * config_settings plugin hooks declared it, with its effective value. A secret
 * never carries its stored value: value is null and the browser gets a blank,
 * unchanged-means-keep field.
 */
final readonly class SettingsField
{
    /** Single-choice drop-downs; the worker resolves each to a list of options. */
    public const array CHOICES = ['drop_array', 'drop_sql', 'drop_language', 'drop_files', 'drop_callback', 'drop_tree', 'drop_color', 'radio'];
    /** Free text the browser edits directly. */
    /** custom printed plugin HTML in legacy; here it is a plain text box so the plugin setting stays editable. */
    public const array TEXTS = ['textbox', 'filepath', 'dirpath', 'font', 'custom'];
    public const int NAME_MAX = 128;
    private const int TEXT_MAX = 65535;
    private const int OPTIONS_MAX = 10000;

    /**
     * @param list<string>|string|null $value the effective value; a list for drop_multi, null for a secret
     * @param list<array{value: string, label: string}>|null $options choices for drop-downs and drop_multi
     * @param list<array{name: string, label: string, value: string}> $items the members of a checkbox_group
     * @param array<string, mixed> $filterOptions the filter_var() options the declaration named
     * @param bool $regex the declaration's 'regex' flag: a non-empty value must be an expression usable as written
     */
    public function __construct(
        public string $name,
        public string $method,
        public string $label,
        public string $description,
        public string|array|null $value,
        public string $stored,
        public ?array $options = null,
        public array $items = [],
        public ?int $maxLength = null,
        public bool $secret = false,
        public ?int $filter = null,
        public array $filterOptions = [],
        public bool $binary = false,
        public bool $locked = false,
        public int $rows = 5,
        public int $columns = 50,
        public bool $regex = false,
    ) {
        if (!self::isName($name) || preg_match('/\A[a-z_]{1,32}\z/D', $method) !== 1) {
            throw new \InvalidArgumentException('Invalid settings field.');
        }
        if ($secret && ($value !== null || $stored !== '')) {
            throw new \InvalidArgumentException('A secret settings field cannot carry its value.');
        }
        foreach ($items as $item) {
            if (!self::isName($item['name'])) {
                throw new \InvalidArgumentException('Invalid settings field items.');
            }
        }
    }

    /** A legacy request name a settings declaration may use. */
    public static function isName(mixed $name): bool
    {
        return is_string($name) && preg_match('/\A[A-Za-z0-9_][A-Za-z0-9_.-]{0,127}\z/D', $name) === 1;
    }

    /**
     * Rebuilds a field from a worker answer, refusing anything outside the
     * shape the worker produces.
     */
    public static function fromArray(mixed $row): self
    {
        $keys = ['name', 'method', 'label', 'description', 'value', 'stored', 'options', 'items', 'max_length', 'secret', 'filter', 'filter_options', 'binary', 'locked', 'rows', 'columns', 'regex'];
        if (!is_array($row) || array_keys($row) !== $keys) {
            throw new \InvalidArgumentException('Invalid settings field.');
        }
        foreach (['name', 'method', 'label', 'description', 'stored'] as $key) {
            if (!is_string($row[$key]) || strlen($row[$key]) > self::TEXT_MAX) {
                throw new \InvalidArgumentException('Invalid settings field.');
            }
        }
        $value = $row['value'];
        if (is_array($value)) {
            $value = self::texts($value);
        } elseif ($value !== null && !is_string($value)) {
            throw new \InvalidArgumentException('Invalid settings field.');
        }
        $options = null;
        if ($row['options'] !== null) {
            if (!is_array($row['options']) || !array_is_list($row['options']) || count($row['options']) > self::OPTIONS_MAX) {
                throw new \InvalidArgumentException('Invalid settings field.');
            }
            $options = [];
            foreach ($row['options'] as $option) {
                if (!is_array($option) || array_keys($option) !== ['value', 'label'] || !is_string($option['value']) || !is_string($option['label'])) {
                    throw new \InvalidArgumentException('Invalid settings field options.');
                }
                $options[] = ['value' => $option['value'], 'label' => $option['label']];
            }
        }
        if (!is_array($row['items']) || !array_is_list($row['items']) || !is_array($row['filter_options'])
            || !is_int($row['max_length']) && $row['max_length'] !== null || !is_int($row['filter']) && $row['filter'] !== null
            || !is_bool($row['secret']) || !is_bool($row['binary']) || !is_bool($row['locked']) || !is_bool($row['regex']) || !is_int($row['rows']) || !is_int($row['columns'])) {
            throw new \InvalidArgumentException('Invalid settings field.');
        }
        $filterOptions = [];
        foreach ($row['filter_options'] as $key => $option) {
            if (!is_string($key)) {
                throw new \InvalidArgumentException('Invalid settings field.');
            }
            $filterOptions[$key] = $option;
        }

        $items = [];
        foreach ($row['items'] as $item) {
            if (!is_array($item) || array_keys($item) !== ['name', 'label', 'value'] || !is_string($item['name'])
                || !is_string($item['label']) || !is_string($item['value'])) {
                throw new \InvalidArgumentException('Invalid settings field items.');
            }
            $items[] = ['name' => $item['name'], 'label' => $item['label'], 'value' => $item['value']];
        }

        return new self(
            $row['name'],
            $row['method'],
            $row['label'],
            $row['description'],
            $value,
            $row['stored'],
            $options,
            $items,
            $row['max_length'],
            $row['secret'],
            $row['filter'],
            $filterOptions,
            $row['binary'],
            $row['locked'],
            $row['rows'],
            $row['columns'],
            $row['regex'],
        );
    }

    /** @return array<string, mixed> the worker answer fromArray() reads */
    public function toArray(): array
    {
        return [
            'name' => $this->name, 'method' => $this->method, 'label' => $this->label, 'description' => $this->description,
            'value' => $this->value, 'stored' => $this->stored, 'options' => $this->options, 'items' => $this->items,
            'max_length' => $this->maxLength, 'secret' => $this->secret, 'filter' => $this->filter, 'filter_options' => $this->filterOptions,
            'binary' => $this->binary, 'locked' => $this->locked, 'rows' => $this->rows, 'columns' => $this->columns,
            'regex' => $this->regex,
        ];
    }

    /** How the page draws this field. */
    public function kind(): string
    {
        return match (true) {
            $this->method === 'spacer' => 'section',
            $this->method === 'hidden' => 'hidden',
            $this->secret => 'secret',
            $this->method === 'checkbox' => 'checkbox',
            $this->method === 'checkbox_group' => 'group',
            $this->method === 'drop_multi' => 'multiple',
            $this->method === 'radio' => 'radio',
            in_array($this->method, self::CHOICES, true) => 'select',
            $this->method === 'textarea' => 'textarea',
            in_array($this->method, self::TEXTS, true) => 'text',
            // draw_edit_control() shows other methods as read-only text and
            // posts the value back unchanged.
            default => 'fixed',
        };
    }

    /**
     * @param array<mixed> $values
     * @return list<string>
     */
    private static function texts(array $values): array
    {
        if (!array_is_list($values) || count($values) > self::OPTIONS_MAX) {
            throw new \InvalidArgumentException('Invalid settings field.');
        }
        $texts = [];
        foreach ($values as $value) {
            $texts[] = is_string($value) ? $value : throw new \InvalidArgumentException('Invalid settings field.');
        }

        return $texts;
    }
}
