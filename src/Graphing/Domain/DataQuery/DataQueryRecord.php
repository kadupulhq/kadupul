<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Domain\DataQuery;

/** A data query as the bulk actions show it: its name, the graphs that use it, and the revision of its row. */
final readonly class DataQueryRecord
{
    /** The snmp_query columns a revision covers. */
    public const array COLUMNS = ['id', 'hash', 'xml_path', 'name', 'description', 'graph_template_id', 'data_input_id'];
    /** snmp_query.id is an unsigned mediumint. */
    public const int MAX_ID = 16777215;
    /** snmp_query.name is a varchar(100). */
    public const int NAME_LENGTH = 100;
    /** The duplicate name format data_queries.php offered. The token is literal in every locale. */
    public const string NAME_FORMAT = '<dataquery_name> (1)';
    public const int NAME_FORMAT_LENGTH = 255;

    public function __construct(public int $id, public string $name, public int $graphs, public string $revision) {}

    /** @param array<string, mixed> $row */
    public static function revisionOf(array $row): string
    {
        $values = [];
        foreach (self::COLUMNS as $column) {
            $value = $row[$column] ?? null;
            $values[] = $value === null ? null : (is_scalar($value) ? (string) $value : '');
        }
        return hash('sha256', json_encode($values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * The name a copy of $name gets from $format. Like data_query_duplicate(),
     * it replaces <dataquery_name> and strips tags from the result.
     */
    public static function copyName(string $format, string $name): string
    {
        if (!mb_check_encoding($format, 'UTF-8') || mb_strlen($format, 'UTF-8') > self::NAME_FORMAT_LENGTH || preg_match('/[\x00-\x1f\x7f]/', $format) === 1) {
            throw new \InvalidArgumentException('Enter a valid name format.');
        }
        $copy = trim(strip_tags(str_replace('<dataquery_name>', $name, $format)));
        if ($copy === '' || mb_strlen($copy, 'UTF-8') > self::NAME_LENGTH) {
            throw new \InvalidArgumentException('The name format must give every copy a name of 1 to 100 characters.');
        }
        return $copy;
    }
}
