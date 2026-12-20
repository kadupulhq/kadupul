<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Domain;

/** A single choice or the pair of filters saved together on New Graphs. */
final readonly class GraphCreationPreference
{
    /** @param non-empty-array<string, int> $settings */
    private function __construct(
        public array $settings,
        public int $query,
        public ?int $item,
    ) {}

    /** @param list<int> $allowedRows */
    public static function filters(int $rows, int $type, array $allowedRows, int $defaultRows): ?self
    {
        if ($rows === -1) {
            $rows = $defaultRows;
        } elseif (!in_array($rows, $allowedRows, true)) {
            return null;
        }

        if ($rows < 1 || $rows > 5000 || $type < -2 || $type === 0 || $type > 16777215) {
            return null;
        }

        return new self(['num_rows_table' => $rows, 'graph_type' => $type], $type, null);
    }

    public static function query(int $query, int $item): ?self
    {
        if ($query < 1 || $query > 16777215 || $item < 1 || $item > 16777215) {
            return null;
        }

        return new self(['default_sgg_' . $query => $item], $query, $item);
    }
}
