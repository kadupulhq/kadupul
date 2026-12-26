<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Platform\DnsTransactionId;

use Kadupul\Platform\Domain\Dns\DnsTransactionId;

use function Kadupul\Tests\isolated;

// The reverse-DNS queries of the device lookup and of network discovery start
// with a two-byte transaction id. Both draw it from DnsTransactionId, which
// covers the whole 16-bit range with a secure random source; the old code used
// two printable digits from rand(10, 99).

test('ids are two bytes spread over the whole sixteen bit range', function (): void {
    $seen = [];
    for ($i = 0; $i < 4000; $i++) {
        $id = DnsTransactionId::next();
        expect(strlen($id))->toBe(2);
        $seen[unpack('n', $id)[1]] = true;
    }
    expect(count($seen))->toBeGreaterThan(3000, 'nearly every draw differs')
        ->and(min(array_keys($seen)))->toBeLessThan(0x3000, 'low values occur')
        ->and(max(array_keys($seen)))->toBeGreaterThan(0xC000, 'high values occur');
    $nonPrintable = array_filter(array_keys($seen), static fn(int $value): bool => ($value >> 8) < 0x20 || ($value & 0xFF) < 0x20);
    expect($nonPrintable)->not->toBeEmpty('ids are not limited to printable characters');
});

test('both reverse lookups build their query with the shared helper', function (): void {
    isolated(function (): void {
        require_once dirname(__DIR__, 3) . '/lib/functions.php';
        require_once dirname(__DIR__, 3) . '/lib/api_automation.php';

        // Nothing answers on the local resolver port, so each lookup builds and sends its query and then gives up
        // inside the short timeout instead of raising an error; neither may fail on the new helper call.
        expect(automation_get_dns_from_ip('192.0.2.7', '127.0.0.1', 50))->toBeString()
            ->and(get_dns_from_ip('192.0.2.7', '127.0.0.1', 50))->toBeString();
    });
});
