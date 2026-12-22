<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Domain;

final readonly class AggregateGraphEdit
{
    public const int TITLE_LENGTH = 128;
    public const int PREFIX_LENGTH = 64;
    public const int VALUE_LENGTH = AggregateInput::VALUE_LENGTH;
    public const int ID_MAX = AggregateInput::ID_MAX;
    public const int MAX_PARAMETERS = AggregateInput::MAX_PARAMETERS;
    public const int MAX_ITEMS = AggregateInput::MAX_ITEMS;

    /**
     * @param array<string, array{override: bool, value?: string|bool}> $parameters
     * @param array<int, array{color_template: int, skip: bool, total: bool}> $items
     */
    public function __construct(
        public string $titleFormat,
        public bool $templatePropagation,
        public int $graphTemplateId,
        public int $aggregateTemplateId,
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
        AggregateInput::text($titleFormat, 'title_format', self::TITLE_LENGTH);
        if (trim($titleFormat) === '') {
            throw new AggregateTemplateRejected('Enter a value.', [], 'title_format');
        }
        if ($graphTemplateId < 0 || $graphTemplateId > self::ID_MAX || $aggregateTemplateId < 0 || $aggregateTemplateId > self::ID_MAX) {
            throw new AggregateTemplateRejected('Invalid command.');
        }
        AggregateInput::offered(['graph_type' => $graphType, 'total' => $total, 'total_type' => $totalType, 'order_type' => $orderType]);
        AggregateInput::text($gprintPrefix, 'gprint_prefix', self::PREFIX_LENGTH);
        AggregateInput::text($totalPrefix, 'total_prefix', self::PREFIX_LENGTH);
        AggregateInput::check($parameters, $items);
    }

    /** @param array<mixed> $data */
    public static function fromArray(array $data): self
    {
        foreach (['title_format', 'gprint_prefix', 'total_prefix'] as $field) {
            if (!is_string($data[$field] ?? null)) {
                throw new AggregateTemplateRejected('Enter single-line text.', [], $field);
            }
        }
        foreach (['graph_template_id', 'aggregate_template_id', 'graph_type', 'total', 'total_type', 'order_type'] as $field) {
            if (!is_int($data[$field] ?? null)) {
                throw new AggregateTemplateRejected('Choose one of the offered values.', [], $field);
            }
        }
        if (!is_bool($data['template_propagation'] ?? null) || !is_bool($data['gprint_format'] ?? null)
            || !is_array($data['parameters'] ?? null) || !is_array($data['items'] ?? null)) {
            throw new AggregateTemplateRejected('Invalid command.');
        }
        $parameters = AggregateInput::parameters($data['parameters']);
        $items = AggregateInput::items($data['items']);

        return new self(
            trim($data['title_format']),
            $data['template_propagation'],
            $data['graph_template_id'],
            $data['aggregate_template_id'],
            $data['gprint_prefix'],
            $data['gprint_format'],
            $data['graph_type'],
            $data['total'],
            $data['total_type'],
            $data['total_prefix'],
            $data['order_type'],
            $parameters,
            $items,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'title_format' => $this->titleFormat,
            'template_propagation' => $this->templatePropagation,
            'graph_template_id' => $this->graphTemplateId,
            'aggregate_template_id' => $this->aggregateTemplateId,
            'gprint_prefix' => $this->gprintPrefix,
            'gprint_format' => $this->gprintFormat,
            'graph_type' => $this->graphType,
            'total' => $this->total,
            'total_type' => $this->totalType,
            'total_prefix' => $this->totalPrefix,
            'order_type' => $this->orderType,
            'parameters' => $this->parameters,
            'items' => $this->items,
        ];
    }

    /**
     * @param array<string, mixed> $aggregate
     * @param array<string, mixed> $graph
     * @param list<array<string, mixed>> $items
     */
    public static function revision(array $aggregate, array $graph, array $items): string
    {
        ksort($aggregate);
        ksort($graph);
        $normalized = [];
        foreach ($items as $item) {
            ksort($item);
            $normalized[] = array_map(static fn(mixed $v): string => is_scalar($v) ? (string) $v : '', $item);
        }

        return hash('sha256', json_encode([
            array_map(static fn(mixed $v): string => is_scalar($v) ? (string) $v : '', $aggregate),
            array_map(static fn(mixed $v): string => is_scalar($v) ? (string) $v : '', $graph),
            $normalized,
        ], JSON_THROW_ON_ERROR));
    }
}
