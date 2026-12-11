<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Domain;

/**
 * What the graph template editor shows, read from the worker's `find` answer in
 * one snapshot, and the way a submitted form becomes an edit. The graph
 * configuration fields are the worker's (the legacy definitions); nothing here
 * lists them.
 */
final readonly class GraphTemplateEditorState
{
    /**
     * @param ?array{id: int, name: string, multiple: bool, test_source: bool} $template null for a new template
     * @param list<GraphParameterField> $fields
     * @param list<array{id: int, type: string, consolidation: string, data_source: ?string, text_format: string, hard_return: bool, color: ?string}> $items
     * @param list<array{id: int, name: string}> $inputs
     * @param string $itemsRevision the revision of the template's items that a move or removal must carry; empty for a new template
     */
    public function __construct(
        public ?array $template,
        public int $graphTemplateGraphId,
        public string $revision,
        public int $graphs,
        public array $fields,
        public array $items,
        public array $inputs,
        public string $itemsRevision,
    ) {}

    /**
     * @param array<mixed> $data the answer of GraphTemplateEditorGateway::find()
     * @throws \UnexpectedValueException when the answer is not the shape the worker defines
     */
    public static function fromArray(array $data): self
    {
        $template = $data['template'] ?? null;
        if (!is_int($data['graph_template_graph_id'] ?? null) || !is_string($data['revision'] ?? null) || !is_int($data['graphs'] ?? null)
            || !is_array($data['fields'] ?? null) || !is_array($data['items'] ?? null) || !is_array($data['inputs'] ?? null) || !is_string($data['items_revision'] ?? null)
            || ($template !== null && (!is_array($template) || !is_int($template['id'] ?? null) || !is_string($template['name'] ?? null)
                || !is_bool($template['multiple'] ?? null) || !is_bool($template['test_source'] ?? null)))) {
            throw self::malformed();
        }

        return new self(
            $template === null ? null : ['id' => $template['id'], 'name' => $template['name'], 'multiple' => $template['multiple'], 'test_source' => $template['test_source']],
            $data['graph_template_graph_id'],
            $data['revision'],
            $data['graphs'],
            array_map(static fn(mixed $field): GraphParameterField => is_array($field) ? GraphParameterField::fromArray($field) : throw self::malformed(), array_values($data['fields'])),
            array_map(self::item(...), array_values($data['items'])),
            array_map(static fn(mixed $input): array => is_array($input) && is_int($input['id'] ?? null) && is_string($input['name'] ?? null)
                ? ['id' => $input['id'], 'name' => $input['name']] : throw self::malformed(), array_values($data['inputs'])),
            $data['items_revision'],
        );
    }

    /**
     * What the form shows before anything is posted: the stored template, or the defaults of a new one.
     *
     * @return array<string, mixed>
     */
    public function formData(): array
    {
        $data = ['name' => $this->template['name'] ?? '', 'multiple' => $this->template['multiple'] ?? false, 'test_source' => $this->template['test_source'] ?? false,
            'graph_template_graph_id' => (string) $this->graphTemplateGraphId, 'revision' => $this->revision, 'parameters' => []];
        foreach ($this->fields as $field) {
            $data['parameters'][$field->name] = ['override' => $field->override, 'value' => $field->value];
        }

        return $data;
    }

    /**
     * Builds the edit a valid form submitted. Every field is sent with its value, as the worker requires, and a
     * whole number outside the column that stores it is refused here, before the worker is started.
     *
     * @param array<string, mixed> $data the form's data
     * @throws GraphTemplateRejected
     */
    public function edit(array $data): GraphTemplateEdit
    {
        $submitted = is_array($data['parameters'] ?? null) ? $data['parameters'] : [];
        $parameters = [];
        foreach ($this->fields as $field) {
            $row = is_array($submitted[$field->name] ?? null) ? $submitted[$field->name] : [];
            $value = $row['value'] ?? null;
            $value = $field->method === 'checkbox' ? $value === true : (is_string($value) ? $value : '');
            if (is_string($value) && $field->range !== null && GraphParameterField::outOfRange($value, $field->range)) {
                [$message, $messageParameters] = GraphParameterField::rangeMessage($field->range);
                throw new GraphTemplateRejected($message, $messageParameters, $field->name);
            }
            $parameters[$field->name] = ['override' => ($row['override'] ?? false) === true, 'value' => $value];
        }
        $rowId = $data['graph_template_graph_id'] ?? null;

        return new GraphTemplateEdit(
            is_string($data['name'] ?? null) ? trim($data['name']) : '',
            ($data['multiple'] ?? false) === true,
            ($data['test_source'] ?? false) === true,
            // Only the worker knows the template's own row: what the form posted is checked against it there.
            is_string($rowId) && preg_match('/\A(?:0|[1-9][0-9]{0,9})\z/D', $rowId) === 1 ? (int) $rowId : -1,
            $parameters,
        );
    }

    private static function malformed(): \UnexpectedValueException
    {
        return new \UnexpectedValueException('The graph template is malformed.');
    }

    /**
     * The columns of the item list the page draws; the worker answers more, which the page does not use.
     *
     * @return array{id: int, type: string, consolidation: string, data_source: ?string, text_format: string, hard_return: bool, color: ?string}
     */
    private static function item(mixed $row): array
    {
        $optional = static fn(string $key): ?string => is_array($row) && is_string($row[$key] ?? null) ? $row[$key] : null;
        if (!is_array($row) || !is_int($row['id'] ?? null) || !is_string($row['type'] ?? null) || !is_string($row['consolidation'] ?? null)
            || !is_string($row['text_format'] ?? null) || !is_bool($row['hard_return'] ?? null)) {
            throw self::malformed();
        }

        return ['id' => $row['id'], 'type' => $row['type'], 'consolidation' => $row['consolidation'], 'data_source' => $optional('data_source'),
            'text_format' => $row['text_format'], 'hard_return' => $row['hard_return'], 'color' => $optional('color')];
    }
}
