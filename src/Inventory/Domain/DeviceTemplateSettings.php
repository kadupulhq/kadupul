<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Domain;

/**
 * A validated edit of a device template's own host_template columns. Its graph
 * template and data query links are changed one at a time. Whether the class
 * is one the installation offers is checked by the worker that saves, against
 * the class list it loads.
 */
final readonly class DeviceTemplateSettings
{
    /** Widths of host_template.name and class in cacti.sql. */
    public const int NAME_LENGTH = 100;
    public const int CLASS_LENGTH = 40;
    /** host_template.id and the linked ids are unsigned mediumints. */
    public const int ID_MAX = 16777215;
    /** The columns an open form's revision covers. */
    public const array REVISION_COLUMNS = ['id', 'hash', 'name', 'class'];

    public string $name;
    public string $class;

    public function __construct(string $name, string $class)
    {
        $this->name = self::text($name, 'name', self::NAME_LENGTH);
        $this->class = self::text($class, 'class', self::CLASS_LENGTH);
    }

    /**
     * Builds the settings from a decoded payload, refusing anything that is not
     * the expected scalar so a malformed request never reaches the database.
     *
     * @param array<mixed> $data
     */
    public static function fromArray(array $data): self
    {
        foreach (['name', 'class'] as $field) {
            if (!is_string($data[$field] ?? null)) {
                throw new DeviceTemplateRejected('Enter single-line text.', [], $field);
            }
        }

        return new self($data['name'], $data['class']);
    }

    /** @return array{name: string, class: string} */
    public function columns(): array
    {
        return ['name' => $this->name, 'class' => $this->class];
    }

    /**
     * The revision of a stored row: a change to any edited column, by this
     * editor or another writer, makes an open form stale.
     *
     * @param array<string, mixed> $row
     * @param int|null $devices the host rows referencing the template, for a revision that must go stale when one is added or removed
     */
    public static function revision(array $row, ?int $devices = null): string
    {
        $values = [];
        foreach (self::REVISION_COLUMNS as $column) {
            $value = $row[$column] ?? null;
            $values[$column] = is_int($value) || is_string($value) ? (string) $value : null;
        }
        if ($devices !== null) {
            $values['devices'] = (string) $devices;
        }

        return hash('sha256', json_encode($values, JSON_THROW_ON_ERROR));
    }

    private static function text(string $value, string $field, int $length): string
    {
        if (preg_match('//u', $value) !== 1 || preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
            throw new DeviceTemplateRejected('Enter single-line text.', [], $field);
        }
        $value = trim($value);
        // Legacy refused an empty name and an empty class alike (form_input_validate with nulls disallowed).
        if ($value === '') {
            throw new DeviceTemplateRejected('Enter a value.', [], $field);
        }
        if (mb_strlen($value) > $length) {
            throw new DeviceTemplateRejected('Enter at most %count% characters.', ['%count%' => (string) $length], $field);
        }

        return $value;
    }
}
