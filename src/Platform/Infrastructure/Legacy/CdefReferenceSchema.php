<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Legacy;

/**
 * The table set and checks the installer, runtime and status routine must agree on.
 * Each caller runs its own queries, so failures keep naming the caller.
 */
final class CdefReferenceSchema
{
    public const TABLES = ['cdef', 'cdef_items', 'graph_templates_item', 'aggregate_graph_templates_item', 'aggregate_graphs_graph_item'];

    /**
     * Confirms the query and the fetch, which silent-error handles report only through their codes.
     *
     * @return list<array<string, mixed>>
     */
    public static function rows(\PDO $database, \PDOStatement|false $statement, string $readFailure, string $fetchFailure): array
    {
        if ($statement === false || $database->errorCode() !== '00000') {
            throw new \RuntimeException($readFailure);
        }
        $rows = $statement->fetchAll(\PDO::FETCH_ASSOC);
        if ($statement->errorCode() !== '00000') {
            throw new \RuntimeException($fetchFailure);
        }
        $result = [];
        foreach ($rows as $row) {
            if (is_array($row)) {
                $assoc = [];
                foreach ($row as $key => $value) {
                    $assoc[(string) $key] = $value;
                }
                $result[] = $assoc;
            }
        }

        return $result;
    }

    /** @param \Closure(string): list<array<string, mixed>> $read */
    public static function persistentInnoDb(\PDO $database, \Closure $read, string $table): bool
    {
        $create = $read("SHOW CREATE TABLE `$table`")[0]['Create Table'] ?? '';
        $storage = $read("SHOW TABLE STATUS WHERE Name=" . $database->quote($table));

        return is_string($create) && preg_match('/\ACREATE TABLE\s/i', $create) === 1
            && count($storage) === 1 && ($storage[0]['Name'] ?? null) === $table
            && is_string($storage[0]['Engine'] ?? null)
            && strcasecmp($storage[0]['Engine'], 'InnoDB') === 0;
    }

    /**
     * @param \Closure(string): list<array<string, mixed>> $read
     * @return array<string, array<string, mixed>>
     */
    public static function columns(\Closure $read, string $table): array
    {
        $columns = [];
        foreach ($read("SHOW COLUMNS FROM `$table`") as $column) {
            if (is_string($column['Field'] ?? null)) {
                $columns[$column['Field']] = $column;
            }
        }

        return $columns;
    }

    /** @param array<string, array<string, mixed>> $columns */
    public static function unsignedIdentity(array $columns, string $table): bool
    {
        $identity = $columns[$table === 'cdef' ? 'id' : 'cdef_id'] ?? [];
        $type = is_string($identity['Type'] ?? null) ? $identity['Type'] : '';
        $extra = is_string($identity['Extra'] ?? null) ? $identity['Extra'] : '';

        return preg_match('/^mediumint(?:\([0-9]+\))? unsigned$/D', $type) === 1
            && !str_contains(strtoupper($extra), 'GENERATED');
    }
}
