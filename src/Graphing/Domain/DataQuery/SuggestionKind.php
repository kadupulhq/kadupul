<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Domain\DataQuery;

/** The two suggested value lists of an association: graph fields and data source fields. */
enum SuggestionKind: string
{
    case Graph = 'graph';
    case DataSource = 'data';

    /** The table that stores this kind; a fixed identifier, never request text. */
    public function table(): string
    {
        return match ($this) {
            self::Graph => 'snmp_query_graph_sv',
            self::DataSource => 'snmp_query_graph_rrd_sv',
        };
    }
}
