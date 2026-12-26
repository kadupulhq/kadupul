<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\Telemetry\Identifiers;

use Kadupul\Telemetry\Contract\InvalidTelemetryValue;
use Kadupul\Telemetry\Contract\MetricId;
use Kadupul\Telemetry\Contract\ResourceId;

test('metric id is dotted lowercase', function (): void {
    $id = new MetricId('interface.in_octets');

    expect($id->toString())->toBe('interface.in_octets')
        ->and($id->equals(new MetricId('interface.in_octets')))->toBeTrue()
        ->and($id->equals(new MetricId('interface.out_octets')))->toBeFalse();
});

test('invalid metric id is rejected', function (string $text): void {
    $this->expectException(InvalidTelemetryValue::class);

    new MetricId($text);
})->with('invalid metric ids');

dataset('invalid metric ids', function (): iterable {
    yield 'empty' => [''];
    yield 'uppercase' => ['Interface.in_octets'];
    yield 'leading dot' => ['.in_octets'];
    yield 'trailing dot' => ['interface.'];
    yield 'double dot' => ['interface..in_octets'];
    yield 'space' => ['interface in_octets'];
    yield 'trailing newline' => ["interface.in_octets\n"];
});

test('resource id combines kind and identity', function (): void {
    $id = new ResourceId('interface', 'eth0');

    expect($id->toString())->toBe('interface/eth0')
        ->and($id->kind)->toBe('interface')
        ->and($id->identity)->toBe('eth0')
        ->and($id->equals(new ResourceId('interface', 'eth0')))->toBeTrue()
        ->and($id->equals(new ResourceId('interface', 'eth1')))->toBeFalse();
});

test('resource identity may contain slashes', function (): void {
    expect((new ResourceId('interface', 'GigabitEthernet0/0/1'))->toString())->toBe('interface/GigabitEthernet0/0/1');
});

test('resource id rejects bad kind and empty identity', function (): void {
    foreach ([['Interface', 'eth0'], ['', 'eth0'], ['interface', ''], ['interface', "eth0\0"]] as [$kind, $identity]) {
        expect(fn() => new ResourceId($kind, $identity))->toThrow(InvalidTelemetryValue::class, message: 'Expected rejection of ' . json_encode([$kind, $identity]));
    }
});
