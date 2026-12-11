<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

// Reads of the legacy graph configuration definitions ($struct_graph) that the
// template editor workers share: the editor's field list with the range of each
// integer column it is stored in. Plain PHP with no autoloader. The name is not
// legacy-*.php, so the worker runner refuses to start it as a worker.

namespace Kadupul\LegacyWorker;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/** Plain text of a legacy label or description: its line breaks kept, its markup and entities resolved. */
function plain_text(string $text): string
{
    return trim(html_entity_decode(strip_tags(preg_replace('/<br\s*\/?>/i', "\n", $text) ?? $text), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
}

/**
 * @param array<int|string, mixed> $labels legacy labels keyed by value
 * @return list<array{value: string, label: string}>
 */
function choices(array $labels): array
{
    $choices = [];
    foreach ($labels as $value => $label) {
        $choices[] = ['value' => (string) $value, 'label' => plain_text((string) $label)];
    }

    return $choices;
}

/**
 * The lowest and highest whole number each integer column of a table holds, from the installed
 * schema, so a value is refused before the database truncates it or rejects it.
 *
 * @return array<string, array{int, int}> keyed by column
 */
function integer_ranges(\PDO $db, string $table): array
{
    $bytes = ['tinyint' => 1, 'smallint' => 2, 'mediumint' => 3, 'int' => 4];
    $ranges = [];
    $columns = $db->prepare("SELECT COLUMN_NAME, DATA_TYPE, COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND DATA_TYPE IN ('tinyint', 'smallint', 'mediumint', 'int')");
    $columns->execute([$table]);
    foreach ($columns->fetchAll(\PDO::FETCH_ASSOC) as $column) {
        $bits = 8 * $bytes[$column['DATA_TYPE']];
        $ranges[$column['COLUMN_NAME']] = str_contains($column['COLUMN_TYPE'], 'unsigned') ? [0, (1 << $bits) - 1] : [-(1 << ($bits - 1)), (1 << ($bits - 1)) - 1];
    }

    return $ranges;
}

/**
 * The graph configuration fields an editor offers, as $struct_graph defines them.
 *
 * @param array<string, array<string, mixed>> $struct the legacy $struct_graph
 * @param string $table the table that stores the fields; it gives each text field's integer range
 * @param list<string> $skip fields the editor does not offer
 * @return array<string, array<string, mixed>> keyed by field name, in the form's order
 */
function graph_parameter_fields(\PDO $db, array $struct, string $table, array $skip = []): array
{
    $fields = [];
    $ranges = integer_ranges($db, $table);
    foreach ($struct as $name => $field) {
        if (in_array($name, $skip, true) || $field['method'] === 'spacer') {
            continue;
        }
        $options = null;
        if ($field['method'] === 'drop_array') {
            $options = choices($field['array']);
        } elseif ($field['method'] === 'drop_sql') {
            $options = array_map(static fn(array $row): array => ['value' => (string) $row['id'], 'label' => (string) $row['name']], $db->query($field['sql'])->fetchAll(\PDO::FETCH_ASSOC));
        } elseif ($field['method'] === 'radio') {
            $options = choices(array_column($field['items'], 'radio_caption', 'radio_value'));
        }
        $fields[$name] = ['name' => $name, 'method' => $field['method'], 'label' => plain_text((string) $field['friendly_name']),
            'description' => plain_text((string) ($field['description'] ?? '')), 'max_length' => isset($field['max_length']) ? (int) $field['max_length'] : null,
            'default' => (string) ($field['default'] ?? ''), 'none' => isset($field['none_value']) ? (string) $field['none_value'] : null, 'options' => $options,
            // Only free text is checked against its column; a choice is checked against its options.
            'range' => $field['method'] === 'textbox' ? ($ranges[$name] ?? null) : null];
    }

    return $fields;
}

/** Whether a stored column holds what was posted: the same text, the same number, or an empty value either way. */
function same_value(mixed $stored, mixed $posted): bool
{
    $stored = (string) $stored;
    $posted = (string) $posted;

    return $stored === $posted || (is_numeric($stored) && is_numeric($posted) && (float) $stored === (float) $posted);
}
