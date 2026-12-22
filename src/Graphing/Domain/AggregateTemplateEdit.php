<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Domain;

/**
 * A validated edit of an aggregate template as the editor posts it: the
 * template's own settings, the graph configuration overrides and the way each
 * graph template item is aggregated. Only the shape and grammar are checked
 * here. Whether a value is one the installation offers, and how long a stored
 * column allows, is checked by the worker that saves, against the legacy
 * definitions it loads.
 */
final readonly class AggregateTemplateEdit
{
    /** aggregate_graph_templates.name and the two prefixes are varchar(64) in cacti.sql. */
    public const int TEXT_LENGTH = 64;
    /** The longest override value the editor accepts before the worker checks the column. */
    public const int VALUE_LENGTH = AggregateInput::VALUE_LENGTH;
    /** graph_templates.id, the item ids and color_template are unsigned ints. */
    public const int ID_MAX = AggregateInput::ID_MAX;
    public const int MAX_PARAMETERS = AggregateInput::MAX_PARAMETERS;
    public const int MAX_ITEMS = AggregateInput::MAX_ITEMS;
    /** The columns of the template, and of its graph parameters and items, that a revision covers. */
    public const array REVISION_COLUMNS = ['id', 'name', 'graph_template_id', 'gprint_prefix', 'gprint_format', 'graph_type', 'total', 'total_type', 'total_prefix', 'order_type', 'user_id'];

    /**
     * @param array<string, array{override: bool, value?: string|bool}> $parameters keyed by graph configuration field
     * @param array<int, array{color_template: int, skip: bool, total: bool}> $items keyed by graph template item id
     */
    public function __construct(
        public string $name,
        public int $graphTemplateId,
        public string $gprintPrefix,
        public bool $gprintFormat,
        public int $graphType,
        public int $total,
        public int $totalType,
        public string $totalPrefix,
        public int $orderType,
        public array $parameters,
        public array $items,
    ) {
        if ($graphTemplateId < 1 || $graphTemplateId > self::ID_MAX) {
            throw new AggregateTemplateRejected('Choose a graph template.', [], 'graph_template_id');
        }
        AggregateInput::offered(['graph_type' => $graphType, 'total' => $total, 'total_type' => $totalType, 'order_type' => $orderType]);
        AggregateInput::text($name, 'name', self::TEXT_LENGTH);
        if (trim($name) === '') {
            throw new AggregateTemplateRejected('Enter a value.', [], 'name');
        }
        AggregateInput::text($gprintPrefix, 'gprint_prefix', self::TEXT_LENGTH);
        AggregateInput::text($totalPrefix, 'total_prefix', self::TEXT_LENGTH);
        AggregateInput::check($parameters, $items);
    }

    /**
     * Builds the edit from a decoded payload, refusing anything that is not
     * the expected scalar so a malformed request never reaches the database.
     *
     * @param array<mixed> $data
     */
    public static function fromArray(array $data): self
    {
        foreach (['name', 'gprint_prefix', 'total_prefix'] as $field) {
            if (!is_string($data[$field] ?? null)) {
                throw new AggregateTemplateRejected('Enter single-line text.', [], $field);
            }
        }
        foreach (['graph_template_id', 'graph_type', 'total', 'total_type', 'order_type'] as $field) {
            if (!is_int($data[$field] ?? null)) {
                throw new AggregateTemplateRejected('Choose one of the offered values.', [], $field);
            }
        }
        if (!is_bool($data['gprint_format'] ?? null) || !is_array($data['parameters'] ?? null) || !is_array($data['items'] ?? null)) {
            throw new AggregateTemplateRejected('Invalid command.');
        }
        $parameters = AggregateInput::parameters($data['parameters']);
        $items = AggregateInput::items($data['items']);

        return new self(
            trim($data['name']),
            $data['graph_template_id'],
            $data['gprint_prefix'],
            $data['gprint_format'],
            $data['graph_type'],
            $data['total'],
            $data['total_type'],
            $data['total_prefix'],
            $data['order_type'],
            $parameters,
            $items
        );
    }

    /** @return array<string, mixed> the payload the worker decodes with fromArray() */
    public function toArray(): array
    {
        return ['name' => $this->name, 'graph_template_id' => $this->graphTemplateId, 'gprint_prefix' => $this->gprintPrefix, 'gprint_format' => $this->gprintFormat,
            'graph_type' => $this->graphType, 'total' => $this->total, 'total_type' => $this->totalType, 'total_prefix' => $this->totalPrefix, 'order_type' => $this->orderType,
            'parameters' => $this->parameters, 'items' => $this->items];
    }

    /**
     * The revision of a stored template: a change to the template row, its
     * graph parameters or its items, by this editor or another writer, makes an
     * open form stale.
     *
     * @param array<string, scalar|null> $row the aggregate_graph_templates row
     * @param array<string, scalar|null> $parameters the aggregate_graph_templates_graph row, empty when there is none
     * @param list<array<string, scalar|null>> $items the aggregate_graph_templates_item rows
     */
    public static function revision(array $row, array $parameters, array $items): string
    {
        $values = [];
        foreach (self::REVISION_COLUMNS as $column) {
            $value = $row[$column] ?? null;
            $values[$column] = is_int($value) || is_string($value) ? (string) $value : null;
        }
        ksort($parameters);
        usort($items, static fn(array $a, array $b): int => (int) ($a['graph_templates_item_id'] ?? 0) <=> (int) ($b['graph_templates_item_id'] ?? 0));

        return hash('sha256', json_encode(['template' => $values, 'parameters' => array_map('strval', array_filter($parameters, 'is_scalar')),
            'items' => array_map(static fn(array $item): array => array_map('strval', array_filter($item, 'is_scalar')), $items)], JSON_THROW_ON_ERROR));
    }
}
