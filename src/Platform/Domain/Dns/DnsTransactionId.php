<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Domain\Dns;

/**
 * The two-byte transaction id that starts a DNS query. A reply carries it back,
 * so it is drawn from the whole 16-bit range with a secure random source rather
 * than guessed from a short, predictable sequence.
 */
final class DnsTransactionId
{
    /**
     * @return string the id as two bytes in network order
     */
    public static function next(): string
    {
        return pack('n', random_int(0, 0xFFFF));
    }
}
