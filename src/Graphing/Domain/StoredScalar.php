<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Domain;

/** Coerces a driver's column value; the revision and the store must read a row the same way. */
final class StoredScalar
{
    public static function int(mixed $value): int
    {
        return is_int($value) || is_float($value) || is_string($value) || is_bool($value) ? (int) $value : 0;
    }

    public static function float(mixed $value): float
    {
        return is_float($value) || is_int($value) || is_string($value) || is_bool($value) ? (float) $value : 0.0;
    }

    public static function string(mixed $value): string
    {
        return is_string($value) || is_int($value) || is_float($value) || is_bool($value) ? (string) $value : '';
    }
}
