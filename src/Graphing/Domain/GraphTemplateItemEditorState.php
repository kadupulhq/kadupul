<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Domain;

/**
 * Snapshot for creating or editing one item of a Graph Template.
 */
final readonly class GraphTemplateItemEditorState
{
    /**
     * @param array{id: int, name: string} $template
     * @param ?array<string, string|int|bool> $item
     * @param array<string, array<int|string, string>> $choices
     */
    public function __construct(
        public array $template,
        public ?array $item,
        public int $dataTemplateFilter,
        public int $defaultTaskItemId,
        public string $itemsRevision,
        public array $choices,
    ) {}

    /** @param array<mixed> $data */
    public static function fromArray(array $data): self
    {
        $template = $data['template'] ?? null;
        $item = $data['item'] ?? null;
        $choices = $data['choices'] ?? null;
        if (!is_array($template) || !is_int($template['id'] ?? null) || !is_string($template['name'] ?? null)
            || !is_int($data['data_template_id'] ?? null) || !is_int($data['default_task_item_id'] ?? null)
            || !is_string($data['items_revision'] ?? null) || !is_array($choices)
            || ($item !== null && (!is_array($item) || !is_int($item['id'] ?? null)))) {
            throw new \UnexpectedValueException('The graph template item snapshot is malformed.');
        }
        $normalizedChoices = [];
        foreach (['data_templates', 'data_sources', 'colors', 'alphas', 'graph_types', 'consolidation_functions', 'cdefs', 'vdefs', 'gprints', 'textaligns'] as $group) {
            if (!is_array($choices[$group] ?? null)) {
                throw new \UnexpectedValueException("Missing choice group $group.");
            }
            $normalizedChoices[$group] = [];
            foreach ($choices[$group] as $key => $label) {
                if (!is_string($label)) {
                    throw new \UnexpectedValueException("Invalid choice in $group.");
                }
                $normalizedChoices[$group][(string) $key] = $label;
            }
        }
        $normalizedItem = null;
        if ($item !== null) {
            $normalizedItem = [];
            foreach ($item as $key => $value) {
                if (!is_string($key) || (!is_string($value) && !is_int($value) && !is_bool($value))) {
                    throw new \UnexpectedValueException('Invalid graph template item field.');
                }
                $normalizedItem[$key] = $value;
            }
        }

        return new self(
            ['id' => $template['id'], 'name' => $template['name']],
            $normalizedItem,
            $data['data_template_id'],
            $data['default_task_item_id'],
            $data['items_revision'],
            $normalizedChoices,
        );
    }

    /** @return array<string, mixed> */
    public function formData(): array
    {
        $item = $this->item;
        $firstGprint = array_key_first($this->choices['gprints']);
        $defaultGprint = array_key_exists(2, $this->choices['gprints'])
            ? '2'
            : ($firstGprint === null ? '0' : (string) $firstGprint);
        $firstCf = array_key_first($this->choices['consolidation_functions']);
        $defaultCf = array_key_exists(1, $this->choices['consolidation_functions'])
            ? '1'
            : ($firstCf === null ? '0' : (string) $firstCf);

        return [
            'data_template_id' => (string) $this->dataTemplateFilter,
            'graph_type_id' => (string) ($item['graph_type_id'] ?? '4'),
            'task_item_id' => (string) ($item['task_item_id'] ?? $this->defaultTaskItemId),
            'color_id' => (string) ($item['color_id'] ?? '0'),
            'alpha' => (string) (($item['alpha'] ?? '') !== '' ? $item['alpha'] : 'FF'),
            'consolidation_function_id' => (string) (($item['consolidation_function_id'] ?? 0) !== 0 ? $item['consolidation_function_id'] : $defaultCf),
            'cdef_id' => (string) ($item['cdef_id'] ?? '0'),
            'vdef_id' => (string) ($item['vdef_id'] ?? '0'),
            'shift' => ($item['shift'] ?? false) === true,
            'value' => (string) ($item['value'] ?? ''),
            'gprint_id' => (string) (($item['gprint_id'] ?? 0) !== 0 ? $item['gprint_id'] : $defaultGprint),
            'textalign' => (string) ($item['textalign'] ?? ''),
            'text_format' => (string) ($item['text_format'] ?? ''),
            'hard_return' => ($item['hard_return'] ?? false) === true,
            'line_width' => (string) ($item['line_width'] ?? '1.00'),
            'dashes' => (string) ($item['dashes'] ?? ''),
            'dash_offset' => (string) ($item['dash_offset'] ?? ''),
            'revision' => $this->itemsRevision,
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @throws GraphTemplateRejected
     */
    public function edit(array $data): GraphTemplateItemEdit
    {
        return GraphTemplateItemEdit::fromArray($data);
    }
}
