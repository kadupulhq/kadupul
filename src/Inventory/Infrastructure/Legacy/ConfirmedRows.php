<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Infrastructure\Legacy;

use PDO;
use PDOStatement;
use RuntimeException;

/** Reads an executed statement to the end and closes it, failing on anything the driver did not confirm. */
final class ConfirmedRows
{
    /**
     * @return list<array<string, mixed>>
     * @throws RuntimeException With $failure when the fetch or the cursor close cannot be confirmed.
     */
    public static function of(PDOStatement $query, string $failure): array
    {
        $fetched = $query->fetchAll(PDO::FETCH_ASSOC);
        if ($query->errorCode() !== '00000' || !self::closed($query)) {
            throw new RuntimeException($failure);
        }
        return self::confirm($fetched, $failure);
    }

    /**
     * Accepts fetched values only when each one is a row.
     *
     * @param array<mixed> $fetched
     * @return list<array<string, mixed>>
     * @throws RuntimeException With $failure when a value is not a row.
     */
    public static function confirm(array $fetched, string $failure): array
    {
        $rows = [];
        foreach ($fetched as $row) {
            if (!is_array($row)) {
                throw new RuntimeException($failure);
            }
            /** @var array<string, mixed> $row */
            $rows[] = $row;
        }
        return $rows;
    }

    private static function closed(PDOStatement $query): bool
    {
        return $query->closeCursor() && $query->errorCode() === '00000';
    }
}
