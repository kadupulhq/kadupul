<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Domain\Tree;

/** An opaque digest that makes an open form stale when what it shows has changed. */
final class TreeRevision
{
    /**
     * Order, lock and edit stamps are left out: reordering the list or
     * taking the lock must not invalidate an open editor.
     *
     * @param array<string, mixed> $row id, name, enabled and sort_type
     */
    public static function of(array $row): string
    {
        return hash('sha256', json_encode([
            self::integer($row['id']), self::text($row['name']), self::text($row['enabled']), self::integer($row['sort_type']),
        ], JSON_THROW_ON_ERROR));
    }

    private static function integer(mixed $value): int
    {
        return is_int($value) || is_string($value) ? (int) $value : 0;
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
