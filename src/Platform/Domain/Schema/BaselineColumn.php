<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Domain\Schema;

/** One table_columns row: a column as a pristine install's SHOW COLUMNS listed it. */
final readonly class BaselineColumn
{
    public function __construct(
        public string $table,
        public int $sequence,
        public string $field,
        public ?string $type,
        public ?string $null,
        public ?string $key,
        public ?string $default,
        public ?string $extra,
        public ?string $collation = null,
    ) {}

    /**
     * @return array{
     *     table_name: string,
     *     table_sequence: int,
     *     table_field: string,
     *     table_type: ?string,
     *     table_null: ?string,
     *     table_key: ?string,
     *     table_default: ?string,
     *     table_extra: ?string,
     *     table_collation: ?string,
     * } keyed as table_columns names its columns, which ColumnDrift rewrites in place
     */
    public function row(): array
    {
        return ['table_name' => $this->table, 'table_sequence' => $this->sequence, 'table_field' => $this->field, 'table_type' => $this->type,
            'table_null' => $this->null, 'table_key' => $this->key, 'table_default' => $this->default, 'table_extra' => $this->extra,
            'table_collation' => $this->collation];
    }
}
