<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Domain;

use function preg_match;

/**
 * An exact unsigned 64-bit integer as a decimal string. The protobuf runtime
 * hands values above 2^63-1 back as negative PHP integers; this is the one
 * place that turns a wire integer into something application code may see.
 */
final class UnsignedDecimal
{
    /** The runtime gives a signed integer on 64-bit PHP and canonical decimal text on 32-bit; other text is refused. */
    public static function fromWire(int|string $raw): string
    {
        $value = preg_match('/\A(?:0|-?[1-9][0-9]{0,19})\z/D', (string) $raw) === 1 ? gmp_init((string) $raw, 10) : null;
        // Signed values from -2^63 are the upper half of the unsigned range; nothing below is a 64-bit value.
        if ($value === null || gmp_cmp($value, gmp_neg(gmp_pow(2, 63))) < 0 || gmp_cmp($value, gmp_sub(gmp_pow(2, 64), 1)) > 0) {
            throw new \RangeException('The value is not an unsigned 64-bit integer.');
        }

        return gmp_strval(gmp_sign($value) < 0 ? gmp_add($value, gmp_pow(2, 64)) : $value);
    }
}
