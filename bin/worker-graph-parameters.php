<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

// Reads that the graph, template and aggregate editor workers share: the field
// list of the legacy graph configuration definitions ($struct_graph) with the
// range of each integer column it is stored in, the graph template items an
// aggregate is built from, and what RRDtool says to a graph. Plain PHP with no
// autoloader. The name is not legacy-*.php, so the worker runner refuses to
// start it as a worker.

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
 * RRDtool's command for a graph and what RRDtool says to it, as plain text. The library prints both, the command as
 * markup, and returns only "OK" and the reasons it does not start RRDtool for.
 *
 * @param array<string, int|string> $window the time span of the graph
 * @return array{string, string}
 */
function rrdtool_debug(int $graphId, array $window, int $actor): array
{
    $answer = static function (array $mode) use ($graphId, $window, $actor): string {
        $none = [];
        ob_start();
        $returned = @rrdtool_function_graph($graphId, 1, ['output_flag' => RRDTOOL_OUTPUT_STDERR] + $mode + $window, '', $none, $actor);

        return ob_get_clean() . (is_string($returned) ? $returned : '');
    };

    return [plain_text(str_replace('</pre>', "\n", $answer(['print_source' => 1]))), trim($answer(['get_error' => true]))];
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

/** @return list<array{value: string, label: string}> the colors a graph item can name */
function color_choices(\PDO $db): array
{
    $colors = $db->query("SELECT id, IF(name <> '', CONCAT(name, ' (#', hex, ')'), CONCAT('#', hex)) AS name FROM colors ORDER BY name, hex");

    return array_map(static fn(array $row): array => ['value' => (string) $row['id'], 'label' => (string) $row['name']], $colors->fetchAll(\PDO::FETCH_ASSOC));
}

/**
 * The fields an editor offers, as the legacy definitions ($struct_graph or $struct_graph_item) describe them.
 *
 * @param array<string, array<string, mixed>> $struct the legacy definitions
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
        } elseif ($field['method'] === 'drop_color') {
            $options = color_choices($db);
            $field['none_value'] = __('None');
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

/**
 * How a field of graph_parameter_fields() is shown with a stored value.
 *
 * @param array<string, mixed> $field
 * @return array{string, array<int|string, string>} "text", "checkbox" or "choice", and the labels of a choice by value
 */
function field_control(array $field, string $value): array
{
    if ($field['options'] === null) {
        return [$field['method'] === 'checkbox' ? 'checkbox' : 'text', []];
    }

    return ['choice', with_stored_choice(($field['none'] === null ? [] : ['0' => $field['none']]) + array_column($field['options'], 'label', 'value'), $value)];
}

/**
 * A stored value that is no longer offered stays selected until the user replaces it.
 *
 * @param array<int|string, string> $choices
 * @return array<int|string, string>
 */
function with_stored_choice(array $choices, string $value): array
{
    return isset($choices[$value]) ? $choices : [$value => $value === '' ? __('None') : '#' . $value] + $choices;
}

/** Whether a stored column holds what was posted: the same text, the same number, or an empty value either way. */
function same_value(mixed $stored, mixed $posted): bool
{
    $stored = (string) $stored;
    $posted = (string) $posted;

    return $stored === $posted || (is_numeric($stored) && is_numeric($posted) && (float) $stored === (float) $posted);
}

/**
 * The items of a graph template, in its order, as draw_aggregate_graph_items_list()
 * named them. "forced" marks an item that aggregation always skips.
 *
 * @param array<int, array<string, string|null>> $stored the rows that override items, keyed by graph template item id
 * @param array<int, string> $graph_item_types the legacy names of the graph item types
 * @param array<int, string> $consolidation_functions the legacy names of the consolidation functions
 * @return list<array{id: int, title: string, type: string, consolidation: string, color: string, hard_return: bool, forced: bool, color_template: int}>
 */
function aggregate_source_items(\PDO $db, int $graphTemplateId, array $stored, array $graph_item_types, array $consolidation_functions): array
{
    $query = $db->prepare('SELECT gti.id, gti.text_format, gti.value, gti.hard_return, gti.graph_type_id, gti.consolidation_function_id, colors.hex
        FROM graph_templates_item AS gti
        LEFT JOIN colors ON gti.color_id = colors.id
        WHERE gti.local_graph_id = 0 AND gti.graph_template_id = ?
        ORDER BY gti.sequence');
    $query->execute([$graphTemplateId]);
    $items = [];
    foreach ($query->fetchAll(\PDO::FETCH_ASSOC) as $item) {
        $id = (int) $item['id'];
        $type = (string) ($graph_item_types[$item['graph_type_id']] ?? '');
        $forced = false;
        $title = '';
        switch (true) {
            case preg_match('/(TEXTALIGN)/', $type) === 1:
                $title = 'TEXTALIGN: ';
                break;
            case preg_match('/(TICK)/', $type) === 1:
                $title = '(): ' . $item['text_format'];
                break;
            case preg_match('/(AREA|STACK|GPRINT|LINE[123])/', $type) === 1:
                $title = (string) $item['text_format'];
                break;
            case preg_match('/(HRULE)/', $type) === 1:
                $title = 'HRULE: ' . $item['value'];
                $forced = preg_match('/(:bits:|:bytes:|\|sum:)/', (string) $item['value']) !== 1;
                break;
            case preg_match('/(VRULE)/', $type) === 1:
                $title = 'VRULE: ' . $item['value'];
                $forced = true;
                break;
            case preg_match('/(COMMENT)/', $type) === 1:
                $title = 'COMMENT: ' . $item['text_format'];
                $forced = (string) $item['text_format'] === '';
                break;
        }
        $saved = $stored[$id] ?? null;
        // A graph type that is overridden is the one shown.
        if ($saved !== null && ($saved['t_graph_type_id'] ?? '') === 'on') {
            $type = (string) ($graph_item_types[$saved['graph_type_id']] ?? $type);
        }
        $items[] = [
            'id' => $id,
            'title' => $title,
            'type' => $type,
            'consolidation' => (string) ($consolidation_functions[$item['consolidation_function_id']] ?? ''),
            'color' => (string) ($item['hex'] ?? ''),
            'hard_return' => $item['hard_return'] === 'on',
            'forced' => $forced,
            'color_template' => $saved === null ? 0 : (int) $saved['color_template'],
        ];
    }

    return $items;
}
