<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Automation\Domain;

/** Validated options common to the matching-device, graph and tree-header pages. */
final readonly class RulePreviewFilters
{
    public const array SORTS = ['description', 'hostname', 'status', 'host_template_name', 'id', 'title_cache', 'local_graph_id', 'name'];
    public const array SIZES = [10, 15, 16, 17, 18, 19, 20, 21, 22, 23, 24, 25, 26, 27, 30, 40, 44, 45, 50, 100, 250, 500, 750, 1000, 2000, 3000, 4000, 5000];

    private function __construct(
        public string $filter,
        public int $page,
        public int $rows,
        public int $host_status,
        public int $host_template_id,
        public int $host_id,
        public int $template_id,
        public string $sort_column,
        public string $sort_direction,
        public int $item,
    ) {}

    /** @return array<string, int|string> normalized options suitable for a bookmark or worker command */
    public function query(): array
    {
        return [
            'filter' => $this->filter, 'page' => $this->page, 'rows' => $this->rows, 'host_status' => $this->host_status,
            'host_template_id' => $this->host_template_id, 'host_id' => $this->host_id, 'template_id' => $this->template_id,
            'sort_column' => $this->sort_column, 'sort_direction' => $this->sort_direction, 'item' => $this->item,
        ];
    }

    /** @param array<mixed> $query */
    public static function from(array $query): self
    {
        $int = static function (string $key, int $default, int $min, int $max) use ($query): int {
            $raw = $query[$key] ?? $default;
            if ((!is_int($raw) && !is_string($raw)) || preg_match('/^-?[0-9]{1,10}$/D', (string) $raw) !== 1 || (int) $raw < $min || (int) $raw > $max) {
                throw new \InvalidArgumentException('Invalid preview options.');
            }
            return (int) $raw;
        };
        $text = $query['filter'] ?? '';
        $sort = $query['sort_column'] ?? 'description';
        $direction = $query['sort_direction'] ?? 'ASC';
        $rows = $int('rows', -1, -1, 5000);
        if (!is_string($text) || mb_strlen($text, 'UTF-8') > 255 || preg_match('/[[:cntrl:]]/u', $text) !== 0
            || !in_array($sort, self::SORTS, true) || !in_array($direction, ['ASC', 'DESC'], true) || $rows === 0) {
            throw new \InvalidArgumentException('Invalid preview options.');
        }
        return new self(
            $text,
            $int('page', 1, 1, 1000000),
            $rows,
            $int('host_status', -1, -4, 3),
            $int('host_template_id', -1, -1, 4294967295),
            $int('host_id', -1, -1, 4294967295),
            $int('template_id', -1, -1, 4294967295),
            $sort,
            $direction,
            $int('item', 0, 0, 4294967295)
        );
    }
}
