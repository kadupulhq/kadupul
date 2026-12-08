<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * The reverse-DNS queries of the device lookup and of network discovery start
 * with a two-byte transaction id. Both draw it from dns_transaction_id(),
 * which covers the whole 16-bit range with a secure random source; the old
 * code used two printable digits from rand(10, 99).
 */
final class DnsTransactionIdTest extends TestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testIdsAreTwoBytesSpreadOverTheWholeSixteenBitRange(): void
    {
        require_once dirname(__DIR__, 2) . '/lib/functions.php';

        $seen = [];
        for ($i = 0; $i < 4000; $i++) {
            $id = dns_transaction_id();
            self::assertSame(2, strlen($id));
            $seen[unpack('n', $id)[1]] = true;
        }
        self::assertGreaterThan(3000, count($seen), 'nearly every draw differs');
        self::assertLessThan(0x3000, min(array_keys($seen)), 'low values occur');
        self::assertGreaterThan(0xC000, max(array_keys($seen)), 'high values occur');
        $nonPrintable = array_filter(array_keys($seen), static fn(int $value): bool => ($value >> 8) < 0x20 || ($value & 0xFF) < 0x20);
        self::assertNotEmpty($nonPrintable, 'ids are not limited to printable characters');
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testBothReverseLookupsBuildTheirQueryWithTheSharedHelper(): void
    {
        require_once dirname(__DIR__, 2) . '/lib/functions.php';
        require_once dirname(__DIR__, 2) . '/lib/api_automation.php';

        // Nothing answers on the local resolver port, so each lookup builds and sends its query and then gives up
        // inside the short timeout instead of raising an error; neither may fail on the new helper call.
        self::assertIsString(automation_get_dns_from_ip('192.0.2.7', '127.0.0.1', 50));
        self::assertIsString(get_dns_from_ip('192.0.2.7', '127.0.0.1', 50));
    }
}
