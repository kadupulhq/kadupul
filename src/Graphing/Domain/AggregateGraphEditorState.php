<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Domain;

final readonly class AggregateGraphEditorState
{
    public const array SETTINGS = ['graph_type', 'total', 'total_type', 'order_type'];

    /**
     * @param ?array{id: int, name: string} $graphTemplate
     * @param list<GraphParameterField> $fields
     * @param list<array{id: int, title: string, type: string, consolidation: string, color: string, hard_return: bool, forced: bool, color_template: int, skip: bool, total: bool}> $items
     * @param list<array{id: int, name: string}> $colorTemplates
     * @param array<string, list<array{value: string, label: string}>> $choices
     * @param array<string, int> $settings
     * @param list<array{id: int, title: string, size: string, included: bool}> $memberRows
     */
    public function __construct(
        public int $localGraphId,
        public int $aggregateGraphId,
        public string $title,
        public string $titleFormat,
        public int $aggregateTemplateId,
        public string $aggregateTemplateName,
        public bool $templatePropagation,
        public string $gprintPrefix,
        public bool $gprintFormat,
        public string $totalPrefix,
        public ?array $graphTemplate,
        public string $revision,
        public array $fields,
        public array $items,
        public array $colorTemplates,
        public array $choices,
        public array $settings,
        public string $helpers,
        public int $defaultRraId,
        public ?string $debugCommand,
        public ?string $debugOutput,
        public array $memberRows,
        public bool $memberHasNext,
        public int $totalMembers,
    ) {}

    /** @param array<mixed> $data */
    public static function fromArray(array $data): self
    {
        if (!is_int($data['local_graph_id'] ?? null) || !is_int($data['aggregate_graph_id'] ?? null)
            || !is_string($data['title'] ?? null) || !is_string($data['title_format'] ?? null)
            || !is_int($data['aggregate_template_id'] ?? null) || !is_string($data['aggregate_template_name'] ?? null)
            || !is_bool($data['template_propagation'] ?? null) || !is_string($data['gprint_prefix'] ?? null)
            || !is_bool($data['gprint_format'] ?? null) || !is_string($data['total_prefix'] ?? null)
            || !is_string($data['revision'] ?? null) || !is_array($data['fields'] ?? null)
            || !is_array($data['items'] ?? null) || !is_array($data['color_templates'] ?? null)
            || !is_array($data['choices'] ?? null) || !is_array($data['settings'] ?? null)
            || !is_string($data['helpers'] ?? null) || !is_int($data['default_rra_id'] ?? null)
            || !is_array($data['member_rows'] ?? null) || !is_bool($data['member_has_next'] ?? null)
            || !is_int($data['total_members'] ?? null)) {
            throw new \UnexpectedValueException('The aggregate graph state is malformed.');
        }
        $graphTemplateRaw = $data['graph_template'] ?? null;
        $graphTemplate = null;
        if (is_array($graphTemplateRaw) && is_int($graphTemplateRaw['id'] ?? null) && is_string($graphTemplateRaw['name'] ?? null)) {
            $graphTemplate = ['id' => $graphTemplateRaw['id'], 'name' => $graphTemplateRaw['name']];
        }
        $choices = [];
        $settings = [];
        foreach (self::SETTINGS as $setting) {
            $list = $data['choices'][$setting] ?? null;
            $current = $data['settings'][$setting] ?? null;
            if (!is_array($list) || !array_is_list($list) || !is_int($current)) {
                throw new \UnexpectedValueException('The aggregate graph state is malformed.');
            }
            $choices[$setting] = array_map(
                static fn(mixed $opt): array => is_array($opt) && is_string($opt['value'] ?? null) && is_string($opt['label'] ?? null)
                    ? ['value' => $opt['value'], 'label' => $opt['label']]
                    : throw new \UnexpectedValueException('The aggregate graph state is malformed.'),
                $list,
            );
            $settings[$setting] = $current;
        }
        $items = [];
        foreach ($data['items'] as $row) {
            if (!is_array($row) || !is_int($row['id'] ?? null) || !is_string($row['title'] ?? null)
                || !is_string($row['type'] ?? null) || !is_string($row['consolidation'] ?? null)
                || !is_string($row['color'] ?? null) || !is_bool($row['hard_return'] ?? null)
                || !is_bool($row['forced'] ?? null) || !is_int($row['color_template'] ?? null)
                || !is_bool($row['skip'] ?? null) || !is_bool($row['total'] ?? null)) {
                throw new \UnexpectedValueException('The aggregate graph state is malformed.');
            }
            $items[] = [
                'id' => $row['id'],
                'title' => $row['title'],
                'type' => $row['type'],
                'consolidation' => $row['consolidation'],
                'color' => $row['color'],
                'hard_return' => $row['hard_return'],
                'forced' => $row['forced'],
                'color_template' => $row['color_template'],
                'skip' => $row['skip'],
                'total' => $row['total'],
            ];
        }
        $colorTemplates = [];
        foreach ($data['color_templates'] as $ct) {
            if (!is_array($ct) || !is_int($ct['id'] ?? null) || !is_string($ct['name'] ?? null)) {
                throw new \UnexpectedValueException('The aggregate graph state is malformed.');
            }
            $colorTemplates[] = ['id' => $ct['id'], 'name' => $ct['name']];
        }
        $members = [];
        foreach ($data['member_rows'] as $member) {
            if (!is_array($member) || !is_int($member['id'] ?? null) || !is_string($member['title'] ?? null)
                || !is_string($member['size'] ?? null) || !is_bool($member['included'] ?? null)) {
                throw new \UnexpectedValueException('The aggregate graph state is malformed.');
            }
            $members[] = [
                'id' => $member['id'],
                'title' => $member['title'],
                'size' => $member['size'],
                'included' => $member['included'],
            ];
        }

        return new self(
            $data['local_graph_id'],
            $data['aggregate_graph_id'],
            $data['title'],
            $data['title_format'],
            $data['aggregate_template_id'],
            $data['aggregate_template_name'],
            $data['template_propagation'],
            $data['gprint_prefix'],
            $data['gprint_format'],
            $data['total_prefix'],
            $graphTemplate,
            $data['revision'],
            array_map(
                static fn(mixed $field): GraphParameterField => is_array($field)
                    ? GraphParameterField::fromArray($field)
                    : throw new \UnexpectedValueException('The aggregate graph state is malformed.'),
                array_values($data['fields']),
            ),
            $items,
            $colorTemplates,
            $choices,
            $settings,
            $data['helpers'],
            $data['default_rra_id'],
            is_string($data['debug_command'] ?? null) ? $data['debug_command'] : null,
            is_string($data['debug_output'] ?? null) ? $data['debug_output'] : null,
            $members,
            $data['member_has_next'],
            $data['total_members'],
        );
    }

    public function setting(string $name): int
    {
        return $this->settings[$name];
    }

    /** @return array<string, mixed> */
    public function formData(): array
    {
        $data = [
            'title_format' => $this->titleFormat,
            'template_propagation' => $this->templatePropagation,
            'gprint_prefix' => $this->gprintPrefix,
            'gprint_format' => $this->gprintFormat,
            'total_prefix' => $this->totalPrefix,
            'revision' => $this->revision,
            'parameters' => [],
            'items' => [],
        ];
        foreach (self::SETTINGS as $setting) {
            $data[$setting] = (string) $this->setting($setting);
        }
        foreach ($this->fields as $field) {
            $data['parameters'][$field->name] = ['override' => $field->override, 'value' => $field->value];
        }
        foreach ($this->items as $item) {
            $data['items'][$item['id']] = [
                'color_template' => $item['color_template'] > 0 ? (string) $item['color_template'] : null,
                'skip' => $item['skip'],
                'total' => $item['total'],
            ];
        }

        return $data;
    }

    /** @param array<string, mixed> $data */
    public function edit(array $data): AggregateGraphEdit
    {
        $propagate = $this->aggregateTemplateId > 0 && ($data['template_propagation'] ?? false) === true;
        $parameters = [];
        $submitted = is_array($data['parameters'] ?? null) ? $data['parameters'] : [];
        foreach ($this->fields as $field) {
            $row = is_array($submitted[$field->name] ?? null) ? $submitted[$field->name] : [];
            if ($propagate || ($row['override'] ?? false) !== true) {
                $parameters[$field->name] = ['override' => false];
                continue;
            }
            $value = $row['value'] ?? null;
            $value = $field->method === 'checkbox' ? $value === true : (is_string($value) ? $value : '');
            if (is_string($value) && $field->range !== null && GraphParameterField::outOfRange($value, $field->range)) {
                [$message, $messageParameters] = GraphParameterField::rangeMessage($field->range);
                throw new AggregateTemplateRejected($message, $messageParameters, $field->name);
            }
            $parameters[$field->name] = ['override' => true, 'value' => $value];
        }

        $items = [];
        $rows = is_array($data['items'] ?? null) ? $data['items'] : [];
        $selectableCount = 0;
        foreach ($this->items as $item) {
            if ($propagate) {
                $items[$item['id']] = [
                    'color_template' => $item['color_template'],
                    'skip' => $item['skip'],
                    'total' => $item['total'],
                ];
                continue;
            }
            $row = is_array($rows[$item['id']] ?? null) ? $rows[$item['id']] : [];
            $color = $item['color'] === '' ? $item['color_template'] : (is_string($row['color_template'] ?? null) ? (int) $row['color_template'] : 0);
            if ($item['forced']) {
                $items[$item['id']] = ['color_template' => $color, 'skip' => $item['skip'], 'total' => false];
                continue;
            }
            $selectableCount++;
            $skip = ($row['skip'] ?? false) === true;
            $total = ($row['total'] ?? false) === true;
            if ($skip && $total) {
                throw new AggregateTemplateRejected('An item cannot be both skipped and totaled.', [], 'items');
            }
            $items[$item['id']] = ['color_template' => $color, 'skip' => $skip, 'total' => $total];
        }
        if (!$propagate && $selectableCount > 0 && !in_array(true, array_column($items, 'total'), true)) {
            throw new AggregateTemplateRejected('Tick Total on at least one item.', [], 'items');
        }

        $val = static fn(string $key): mixed => $data[$key] ?? null;

        return new AggregateGraphEdit(
            is_string($val('title_format')) ? trim($val('title_format')) : '',
            $propagate,
            $this->graphTemplate['id'] ?? 0,
            $propagate ? $this->aggregateTemplateId : 0,
            $propagate ? $this->gprintPrefix : (is_string($val('gprint_prefix')) ? $val('gprint_prefix') : ''),
            $propagate ? $this->gprintFormat : ($val('gprint_format') === true),
            $propagate ? $this->setting('graph_type') : self::whole($val('graph_type')),
            $propagate ? $this->setting('total') : self::whole($val('total')),
            $propagate ? $this->setting('total_type') : self::whole($val('total_type')),
            $propagate ? $this->totalPrefix : (is_string($val('total_prefix')) ? $val('total_prefix') : ''),
            $propagate ? $this->setting('order_type') : self::whole($val('order_type')),
            $parameters,
            $items,
        );
    }

    private static function whole(mixed $value): int
    {
        return is_string($value) && preg_match('/\A(?:0|[1-9][0-9]{0,9})\z/D', $value) === 1 ? (int) $value : -1;
    }
}
