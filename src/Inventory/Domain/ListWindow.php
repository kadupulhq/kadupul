<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Domain;

/** The page sizes and positions an inventory list accepts. */
final class ListWindow
{
    /**
     * A web list has numbered pages of 25, 50 or 100 rows. With a row offset it is an API list of 1 to 100 rows.
     */
    public static function accepts(int $page, int $pageSize, ?int $rowOffset): bool
    {
        return $rowOffset === null
            ? $page >= 1 && $page <= 100000 && in_array($pageSize, [25, 50, 100], true)
            : $rowOffset >= 0 && $rowOffset <= 10_000_000 && $pageSize >= 1 && $pageSize <= 100;
    }
}
