<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Contract;

/**
 * Reads a value that an access or session decision depends on.
 * The legacy connection reports a failed query by returning false, which must not be taken for a setting that is absent.
 */
final class RequiredValue
{
    /**
     * Returns the first column of the first row, or false when there is no row.
     *
     * @throws \RuntimeException When the query itself failed.
     */
    public static function of(\PDOStatement|false $query): mixed
    {
        return $query === false ? throw new \RuntimeException('Required installation data is unavailable.') : $query->fetchColumn();
    }
}
