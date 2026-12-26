<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\Telemetry\CollectionProtocol;

use Kadupul\Monitoring\Domain\Capability;
use Kadupul\Telemetry\Contract\CollectionProtocol;
use Kadupul\Telemetry\Contract\InvalidTelemetryValue;

const PLAN_SCHEMA = __DIR__ . '/../../../docs/schemas/collection-plan.v2.schema.json';

test('cases match the protocols a collection plan target may name', function (): void {
    $schema = json_decode((string) file_get_contents(PLAN_SCHEMA), true, 512, JSON_THROW_ON_ERROR);
    $planned = $schema['$defs']['target']['properties']['protocol']['enum'];

    expect(values())->toBe($planned);
});

test('cases match the protocols monitoring discovers capabilities for', function (): void {
    expect(values())->toBe(Capability::PROTOCOLS);
});

test('from name accepts every planned protocol', function (): void {
    foreach (CollectionProtocol::cases() as $protocol) {
        expect(CollectionProtocol::fromName($protocol->value))->toBe($protocol);
    }
});

test('from name rejects an unknown protocol and lists the known ones', function (): void {
    $this->expectException(InvalidTelemetryValue::class);
    $this->expectExceptionMessage('Unknown collection protocol "SNMP"; expected one of snmp, gnmi, redfish, netconf, restconf.');

    CollectionProtocol::fromName('SNMP');
});

/** @return list<string> */
function values(): array
{
    return array_map(static fn(CollectionProtocol $p): string => $p->value, CollectionProtocol::cases());
}
