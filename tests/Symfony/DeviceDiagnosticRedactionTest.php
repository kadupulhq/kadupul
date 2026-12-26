<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DeviceDiagnosticRedaction;

use Kadupul\Inventory\Infrastructure\Legacy\DeviceDiagnosticScope;
use Kadupul\Inventory\Infrastructure\Legacy\DeviceDiagnosticText;

test('legacy credential representations are redacted', function (string $secret, string $rendered): void {
    expect(DeviceDiagnosticText::clean('command -A ' . $rendered . ' done', ['snmp_password' => $secret]))->toBe('command -A [redacted] done');
})->with('representations');

dataset('representations', function (): iterable {
    yield 'literal' => ['fixture-secret', 'fixture-secret'];
    yield 'Unix apostrophe' => ["fixture'quoted", "'fixture'\\''quoted'"];
    yield 'Windows quote' => ['fixture"quoted', '"fixture\\"quoted"'];
    yield 'Unix CRLF normalization' => ["fixture\r\n'quoted", "'fixture'\\''quoted'"];
    yield 'HTML-encoded Unix command' => ["fixture'quoted", '&#039;fixture&#039;\\&#039;&#039;quoted&#039;'];
    yield 'markup-like credential' => ['fixture<tag>secret', 'fixture<tag>secret'];
    yield 'HTML-encoded markup credential' => ['fixture<tag>secret', 'fixture&lt;tag&gt;secret'];
    yield 'numeric-encoded markup credential' => ['fixture<tag>secret', 'fixture&#60;tag&#62;secret'];
    yield 'encoded markup and Unix quote' => ["fixture<tag>'secret", '&#039;fixture&lt;tag&gt;&#039;\\&#039;&#039;secret&#039;'];
});

test('collector scope redacts every credential used during rotation and clears state', function (): void {
    DeviceDiagnosticScope::begin();
    DeviceDiagnosticScope::remember(['snmp_password' => 'old-secret']);
    DeviceDiagnosticScope::remember(['snmp_password' => 'rotated-secret']);
    expect(DeviceDiagnosticScope::finish(['result' => true, 'data_query' => ['old-secret rotated-secret']]))->toBe(['result' => true, 'data_query' => ['[redacted] [redacted]']]);
    DeviceDiagnosticScope::remember(['snmp_password' => 'ignored-outside-scope']);
    DeviceDiagnosticScope::begin();
    expect(DeviceDiagnosticScope::finish(['output' => 'old-secret ignored-outside-scope']))->toBe(['output' => 'old-secret ignored-outside-scope']);
    $this->expectException(\LogicException::class);
    DeviceDiagnosticScope::finish([]);
});

test('collector scope fails closed when too many credentials are used', function (): void {
    DeviceDiagnosticScope::begin();
    try {
        $this->expectException(\RuntimeException::class);
        for ($i = 0; $i <= 512; ++$i) {
            DeviceDiagnosticScope::remember(['snmp_password' => 'secret-' . $i]);
        }
    } finally {
        DeviceDiagnosticScope::discard();
    }
});

test('overlapping credentials are replaced in one pass', function (): void {
    expect(DeviceDiagnosticText::clean('abc-long abc', ['snmp_community' => 'abc', 'snmp_password' => 'abc-long']))->toBe('[redacted] [redacted]');
});
