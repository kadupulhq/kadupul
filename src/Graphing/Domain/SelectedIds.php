<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Domain;

/** The ids of a bulk delete, in the ascending order the rows are locked. */
final class SelectedIds
{
    /**
     * @param array<mixed> $ids
     * @return list<int> ascending and distinct; a repeated id counts toward $max
     * @throws \InvalidArgumentException With $error when there are none, more than $max, or one is not a positive integer.
     */
    public static function distinct(array $ids, int $max, string $error): array
    {
        if ($ids === [] || count($ids) > $max) {
            throw new \InvalidArgumentException($error);
        }
        $selected = [];
        foreach ($ids as $id) {
            if (!is_int($id) || $id < 1) {
                throw new \InvalidArgumentException($error);
            }
            $selected[] = $id;
        }
        $selected = array_values(array_unique($selected));
        sort($selected, SORT_NUMERIC);

        return $selected;
    }
}
