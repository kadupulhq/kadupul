<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Domain;

/**
 * An exact unsigned 64-bit integer as a decimal string. The protobuf runtime
 * hands values above 2^63-1 back as negative PHP integers; this is the one
 * place that turns a wire integer into something application code may see.
 */
final class UnsignedDecimal
{
    public static function fromWire(int|string $raw): string
    {
        $value = gmp_init((string) $raw, 10);
        if (gmp_sign($value) < 0) {
            $value = gmp_add($value, gmp_pow(2, 64));
        }
        if (gmp_sign($value) < 0 || gmp_cmp($value, gmp_sub(gmp_pow(2, 64), 1)) > 0) {
            throw new \RangeException('The value is not an unsigned 64-bit integer.');
        }

        return gmp_strval($value);
    }

    private function __construct() {}
}
