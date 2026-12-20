<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Domain;

final readonly class AggregateGraphEdit
{
    public const int TITLE_LENGTH = 255;
    public const int PREFIX_LENGTH = 64;
    public const int VALUE_LENGTH = 255;
    public const int ID_MAX = 4294967295;
    public const int MAX_PARAMETERS = 64;
    public const int MAX_ITEMS = 500;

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
        self::text($titleFormat, 'title_format', self::TITLE_LENGTH);
        if (trim($titleFormat) === '') {
            throw new AggregateTemplateRejected('Enter a value.', [], 'title_format');
        }
        if ($graphTemplateId < 0 || $graphTemplateId > self::ID_MAX || $aggregateTemplateId < 0 || $aggregateTemplateId > self::ID_MAX) {
            throw new AggregateTemplateRejected('Invalid command.');
        }
        foreach (['graph_type' => $graphType, 'total' => $total, 'total_type' => $totalType, 'order_type' => $orderType] as $field => $value) {
            if ($value < 0 || $value > self::ID_MAX) {
                throw new AggregateTemplateRejected('Choose one of the offered values.', [], $field);
            }
        }
        self::text($gprintPrefix, 'gprint_prefix', self::PREFIX_LENGTH);
        self::text($totalPrefix, 'total_prefix', self::PREFIX_LENGTH);
        if (count($parameters) > self::MAX_PARAMETERS || count($items) > self::MAX_ITEMS) {
            throw new AggregateTemplateRejected('Invalid command.');
        }
        foreach ($parameters as $field => $parameter) {
            $value = $parameter['value'] ?? '';
            if (preg_match('/\A[a-z][a-z_]{0,39}\z/D', $field) !== 1) {
                throw new AggregateTemplateRejected('Invalid command.');
            }
            if (is_string($value)) {
                self::text($value, $field, self::VALUE_LENGTH);
            }
        }
        foreach ($items as $id => $item) {
            if ($id < 1 || $id > self::ID_MAX || $item['color_template'] < 0 || $item['color_template'] > self::ID_MAX) {
                throw new AggregateTemplateRejected('Invalid command.');
            }
        }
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
        $parameters = [];
        foreach ($data['parameters'] as $field => $parameter) {
            $keys = is_array($parameter) ? array_keys($parameter) : [];
            $value = is_array($parameter) ? $parameter['value'] ?? '' : '';
            if (!is_string($field) || !is_array($parameter) || !is_bool($parameter['override'] ?? null)
                || array_diff($keys, ['override', 'value']) !== [] || (!is_string($value) && !is_bool($value))) {
                throw new AggregateTemplateRejected('Invalid command.');
            }
            $parameters[$field] = $parameter['override'] ? ['override' => true, 'value' => $value] : ['override' => false];
        }
        $items = [];
        foreach ($data['items'] as $id => $item) {
            if (!is_array($item) || array_diff(array_keys($item), ['color_template', 'skip', 'total']) !== []
                || !is_int($item['color_template'] ?? null) || !is_bool($item['skip'] ?? null)
                || !is_bool($item['total'] ?? null) || preg_match('/\A[1-9][0-9]{0,9}\z/D', (string) $id) !== 1) {
                throw new AggregateTemplateRejected('Invalid command.');
            }
            $items[(int) $id] = ['color_template' => $item['color_template'], 'skip' => $item['skip'], 'total' => $item['total']];
        }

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

    private static function text(string $value, string $field, int $maxLength): void
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $value) === 1 || !mb_check_encoding($value, 'UTF-8')) {
            throw new AggregateTemplateRejected('Enter single-line text.', [], $field);
        }
        if (mb_strlen($value, 'UTF-8') > $maxLength) {
            throw new AggregateTemplateRejected('Enter at most %count% characters.', ['%count%' => (string) $maxLength], $field);
        }
    }
}
