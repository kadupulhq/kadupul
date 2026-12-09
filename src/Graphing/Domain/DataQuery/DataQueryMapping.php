<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Domain\DataQuery;

/** One snmp_query_graph_rrd row: a template data source fed by an XML output column. */
final readonly class DataQueryMapping
{
    /** snmp_query_graph_rrd.snmp_field_name is a varchar(50). */
    public const int FIELD_LENGTH = 50;

    public function __construct(public int $dataTemplateId, public int $dataSourceId, public string $field)
    {
        if ($dataTemplateId < 1 || $dataSourceId < 1 || $field === '' || !mb_check_encoding($field, 'UTF-8')
            || mb_strlen($field, 'UTF-8') > self::FIELD_LENGTH || preg_match('/[\x00-\x1f\x7f]/', $field) === 1) {
            throw new \InvalidArgumentException('Choose an XML output column for every mapped data source.');
        }
    }
}
