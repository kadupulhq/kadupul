<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Domain\DataQuery;

/**
 * A data query's association with a graph template (snmp_query_graph) and
 * the data source mappings (snmp_query_graph_rrd) that send XML output
 * columns to the template's data sources. The revision covers both, so a
 * change to either makes an open form stale.
 */
final readonly class DataQueryGraph
{
    public string $revision;

    /** @param list<DataQueryMapping> $mappings ordered by data template and data source */
    public function __construct(
        public int $id,
        public int $queryId,
        public string $name,
        public int $graphTemplateId,
        public array $mappings,
    ) {
        $this->revision = hash('sha256', json_encode([$id, $queryId, $name, $graphTemplateId, array_map(
            static fn(DataQueryMapping $mapping): array => [$mapping->dataTemplateId, $mapping->dataSourceId, $mapping->field],
            $mappings,
        )], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /** The XML output column mapped to a data source, or null when the data source is not mapped. */
    public function fieldOf(int $dataTemplateId, int $dataSourceId): ?string
    {
        return array_find($this->mappings, static fn(DataQueryMapping $mapping): bool => $mapping->dataTemplateId === $dataTemplateId && $mapping->dataSourceId === $dataSourceId)?->field;
    }
}
