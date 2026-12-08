<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Domain;

/**
 * What the editor shows, read from the worker's `find` answer in one snapshot,
 * and the way a submitted form becomes an edit. The fields, items and choices
 * are the worker's; nothing here lists the legacy definitions.
 */
final readonly class AggregateTemplateEditorState
{
    /** The choices of the four template settings, in the order the editor shows them. */
    public const array SETTINGS = ['graph_type', 'total', 'total_type', 'order_type'];

    /**
     * @param ?array{id: int, name: string, gprint_prefix: string, gprint_format: bool, graph_type: int, total: int, total_type: int, total_prefix: string, order_type: int} $template null for a new template
     * @param ?array{id: int, name: string} $graphTemplate null while a new template has none chosen
     * @param list<array{id: int, name: string}> $graphTemplates
     * @param list<AggregateTemplateField> $fields
     * @param list<array{id: int, title: string, type: string, consolidation: string, color: string, hard_return: bool, forced: bool, color_template: int, skip: bool, total: bool}> $items
     * @param list<array{id: int, name: string}> $colorTemplates
     * @param array<string, list<array{value: string, label: string}>> $choices keyed by the four settings
     * @param array<string, int> $settings the value of each of the four settings: the stored template's, or the default of a new one
     */
    public function __construct(
        public ?array $template,
        public ?array $graphTemplate,
        public string $revision,
        public int $graphs,
        public array $graphTemplates,
        public array $fields,
        public array $items,
        public array $colorTemplates,
        public array $choices,
        public array $settings,
        public string $helpers,
    ) {}

    /**
     * @param array<mixed> $data the answer of AggregateTemplateEditorGateway::find()
     * @throws \UnexpectedValueException when the answer is not the shape the worker defines
     */
    public static function fromArray(array $data): self
    {
        $template = $data['template'] ?? null;
        $chosen = $data['graph_template'] ?? null;
        if (!is_string($data['revision'] ?? null) || !is_int($data['graphs'] ?? null) || !is_array($data['graph_templates'] ?? null)
            || ($template !== null && !is_array($template)) || ($chosen !== null && !is_array($chosen))) {
            throw new \UnexpectedValueException('The aggregate template is malformed.');
        }
        $graphTemplates = self::named($data['graph_templates']);
        $graphTemplate = $chosen === null ? null : self::named([$chosen])[0];
        if ($graphTemplate === null) {
            return new self(null, null, $data['revision'], $data['graphs'], $graphTemplates, [], [], [], [], [], '');
        }
        $choices = is_array($data['choices'] ?? null) ? $data['choices'] : [];
        $defaults = is_array($data['defaults'] ?? null) ? $data['defaults'] : [];
        $options = [];
        $starts = [];
        foreach (self::SETTINGS as $setting) {
            $list = $choices[$setting] ?? null;
            if (!is_array($list) || !array_is_list($list) || !is_int($defaults[$setting] ?? null)) {
                throw new \UnexpectedValueException('The aggregate template is malformed.');
            }
            $options[$setting] = array_map(static fn(mixed $option): array => is_array($option) && is_string($option['value'] ?? null) && is_string($option['label'] ?? null)
                ? ['value' => $option['value'], 'label' => $option['label']] : throw new \UnexpectedValueException('The aggregate template is malformed.'), $list);
            $starts[$setting] = $defaults[$setting];
        }
        if (!is_array($data['fields'] ?? null) || !is_array($data['items'] ?? null) || !is_string($data['helpers'] ?? null) || !is_array($data['color_templates'] ?? null)) {
            throw new \UnexpectedValueException('The aggregate template is malformed.');
        }

        $stored = $template === null ? null : self::template($template);
        foreach (self::SETTINGS as $setting) {
            $starts[$setting] = $stored[$setting] ?? $starts[$setting];
        }

        return new self(
            $stored,
            $graphTemplate,
            $data['revision'],
            $data['graphs'],
            $graphTemplates,
            array_map(static fn(mixed $field): AggregateTemplateField => is_array($field) ? AggregateTemplateField::fromArray($field) : throw new \UnexpectedValueException('The aggregate template is malformed.'), array_values($data['fields'])),
            array_map(self::item(...), array_values($data['items'])),
            self::named($data['color_templates']),
            $options,
            $starts,
            $data['helpers'],
        );
    }

    /** The value a setting is shown with: the stored template's, or the default of a new one. */
    public function setting(string $name): int
    {
        return $this->settings[$name];
    }

    /**
     * What the form shows before anything is posted: the stored template, or the defaults of a new one.
     *
     * @return array<string, mixed>
     */
    public function formData(): array
    {
        $template = $this->template;
        $data = ['name' => $template['name'] ?? '', 'gprint_prefix' => $template['gprint_prefix'] ?? '', 'gprint_format' => $template['gprint_format'] ?? false,
            'total_prefix' => $template['total_prefix'] ?? '', 'revision' => $this->revision, 'parameters' => [], 'items' => []];
        foreach (self::SETTINGS as $setting) {
            $data[$setting] = (string) $this->setting($setting);
        }
        foreach ($this->fields as $field) {
            $data['parameters'][$field->name] = ['override' => $field->override, 'value' => $field->value];
        }
        foreach ($this->items as $item) {
            $data['items'][$item['id']] = ['color_template' => $item['color_template'] > 0 ? (string) $item['color_template'] : null, 'skip' => $item['skip'], 'total' => $item['total']];
        }

        return $data;
    }

    /**
     * Builds the edit a valid form submitted. An item the legacy page forced to Skip is not offered a
     * Skip or Total box, so it is saved as the snapshot shows it whatever the request posted.
     *
     * @param array<string, mixed> $data the form's data
     * @throws AggregateTemplateRejected
     */
    public function edit(array $data): AggregateTemplateEdit
    {
        if ($this->graphTemplate === null) {
            throw new AggregateTemplateRejected('Choose a graph template.', [], 'graph_template_id');
        }
        $parameters = [];
        $submitted = is_array($data['parameters'] ?? null) ? $data['parameters'] : [];
        foreach ($this->fields as $field) {
            $row = is_array($submitted[$field->name] ?? null) ? $submitted[$field->name] : [];
            if (($row['override'] ?? false) !== true) {
                $parameters[$field->name] = ['override' => false];
                continue;
            }
            $value = $row['value'] ?? null;
            $value = $field->method === 'checkbox' ? $value === true : (is_string($value) ? $value : '');
            // A whole number the column cannot hold is refused here, before the worker is started.
            if (is_string($value) && $field->range !== null && AggregateTemplateField::outOfRange($value, $field->range)) {
                [$message, $messageParameters] = AggregateTemplateField::rangeMessage($field->range);
                throw new AggregateTemplateRejected($message, $messageParameters, $field->name);
            }
            $parameters[$field->name] = ['override' => true, 'value' => $value];
        }
        $items = [];
        $rows = is_array($data['items'] ?? null) ? $data['items'] : [];
        foreach ($this->items as $item) {
            $row = is_array($rows[$item['id']] ?? null) ? $rows[$item['id']] : [];
            // An item with no color has no select, so it keeps what is stored; with one, "None" posts nothing and clears it.
            $color = $item['color'] === '' ? $item['color_template'] : (is_string($row['color_template'] ?? null) ? (int) $row['color_template'] : 0);
            $items[$item['id']] = $item['forced']
                ? ['color_template' => $color, 'skip' => $item['skip'], 'total' => false]
                : ['color_template' => $color, 'skip' => ($row['skip'] ?? false) === true, 'total' => ($row['total'] ?? false) === true];
            // The old page's script unticked one box when the other was ticked.
            if ($items[$item['id']]['skip'] && $items[$item['id']]['total'] && !$item['forced']) {
                throw new AggregateTemplateRejected('An item cannot be both skipped and totaled.', [], 'items');
            }
        }
        // ...and kept Save disabled until an item was totaled.
        if (!in_array(true, array_column($items, 'total'), true)) {
            throw new AggregateTemplateRejected('Tick Total on at least one item.', [], 'items');
        }
        $value = static fn(string $field): mixed => $data[$field] ?? null;

        return new AggregateTemplateEdit(
            is_string($value('name')) ? trim($value('name')) : '',
            $this->graphTemplate['id'],
            is_string($value('gprint_prefix')) ? $value('gprint_prefix') : '',
            $value('gprint_format') === true,
            self::whole($value('graph_type')),
            self::whole($value('total')),
            self::whole($value('total_type')),
            is_string($value('total_prefix')) ? $value('total_prefix') : '',
            self::whole($value('order_type')),
            $parameters,
            $items,
        );
    }

    private static function whole(mixed $value): int
    {
        return is_string($value) && preg_match('/\A(?:0|[1-9][0-9]{0,9})\z/D', $value) === 1 ? (int) $value : -1;
    }

    /**
     * @param array<mixed> $rows
     * @return list<array{id: int, name: string}>
     */
    private static function named(array $rows): array
    {
        $named = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !is_int($row['id'] ?? null) || !is_string($row['name'] ?? null)) {
                throw new \UnexpectedValueException('The aggregate template is malformed.');
            }
            $named[] = ['id' => $row['id'], 'name' => $row['name']];
        }

        return $named;
    }

    /**
     * @param array<mixed> $row
     * @return array{id: int, name: string, gprint_prefix: string, gprint_format: bool, graph_type: int, total: int, total_type: int, total_prefix: string, order_type: int}
     */
    private static function template(array $row): array
    {
        if (!is_int($row['id'] ?? null) || !is_string($row['name'] ?? null) || !is_string($row['gprint_prefix'] ?? null) || !is_bool($row['gprint_format'] ?? null)
            || !is_string($row['total_prefix'] ?? null) || !is_int($row['graph_type'] ?? null) || !is_int($row['total'] ?? null)
            || !is_int($row['total_type'] ?? null) || !is_int($row['order_type'] ?? null)) {
            throw new \UnexpectedValueException('The aggregate template is malformed.');
        }

        return ['id' => $row['id'], 'name' => $row['name'], 'gprint_prefix' => $row['gprint_prefix'], 'gprint_format' => $row['gprint_format'], 'graph_type' => $row['graph_type'],
            'total' => $row['total'], 'total_type' => $row['total_type'], 'total_prefix' => $row['total_prefix'], 'order_type' => $row['order_type']];
    }

    /**
     * @return array{id: int, title: string, type: string, consolidation: string, color: string, hard_return: bool, forced: bool, color_template: int, skip: bool, total: bool}
     */
    private static function item(mixed $row): array
    {
        if (!is_array($row) || !is_int($row['id'] ?? null) || !is_string($row['title'] ?? null) || !is_string($row['type'] ?? null) || !is_string($row['consolidation'] ?? null)
            || !is_string($row['color'] ?? null) || !is_bool($row['hard_return'] ?? null) || !is_bool($row['forced'] ?? null) || !is_int($row['color_template'] ?? null)
            || !is_bool($row['skip'] ?? null) || !is_bool($row['total'] ?? null)) {
            throw new \UnexpectedValueException('The aggregate template is malformed.');
        }

        return ['id' => $row['id'], 'title' => $row['title'], 'type' => $row['type'], 'consolidation' => $row['consolidation'], 'color' => $row['color'],
            'hard_return' => $row['hard_return'], 'forced' => $row['forced'], 'color_template' => $row['color_template'], 'skip' => $row['skip'], 'total' => $row['total']];
    }
}
