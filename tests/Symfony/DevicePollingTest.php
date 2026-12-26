<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DevicePolling;

use Kadupul\Inventory\Domain\Device;
use Kadupul\Inventory\Domain\DeviceEditConflict;
use Kadupul\Inventory\Domain\DevicePolling;

test('legacy zero settings and partial creation defaults', function (): void {
    $fields = (new DevicePolling(array_replace(DevicePolling::DEFAULTS, ['ping_method' => '0', 'max_oids' => '0', 'snmp_port' => '0', 'ping_timeout' => '0'])))->fields;
    expect($fields['ping_method'])->toBe('0')
        ->and($fields['max_oids'])->toBe('0')
        ->and($fields['snmp_port'])->toBe('0')
        ->and($fields['ping_timeout'])->toBe('0');
    $created = new \Kadupul\Inventory\Domain\NewDevice(['description' => 'Partial', 'hostname' => 'partial.invalid']);
    expect(array_intersect_key($created->fields, DevicePolling::DEFAULTS))->toBe(DevicePolling::DEFAULTS);
});

dataset('invalid settings', function (): iterable {
    foreach (DevicePolling::RANGES as $key => [$minimum, $maximum]) {
        foreach ([$minimum - 1, $maximum + 1, '', '1e2', '1.5', true, [], ' 1'] as $invalid) {
            yield [$key, $invalid];
        }
    }
    foreach (['bulk_walk_size' => ['-2', '61'], 'availability_method' => ['7', '-1'], 'ping_method' => ['-1', '4', '6']] as $key => $values) {
        foreach ($values as $value) {
            yield [$key, $value];
        }
    }
});

test('invalid polling does not partially change device', function (string $key, mixed $value): void {
    $device = new Device(7, 'Before', 'host.invalid', '', true, '', '');
    $revision = $device->revision();
    try {
        $device->revise('After', 'host.invalid', '', true, '', '', $revision, 8, array_replace(DevicePolling::DEFAULTS, [$key => $value]));
        $this->fail('Invalid polling accepted');
    } catch (\InvalidArgumentException) {
        expect($device->description())->toBe('Before')
            ->and($device->siteId())->toBe(0)
            ->and($device->revision())->toBe($revision);
    }
})->with('invalid settings');

test('every polling field invalidates earlier forms', function (): void {
    foreach (DevicePolling::DEFAULTS as $key => $default) {
        $device = new Device(7, 'Device', 'host.invalid', '', true, '', '');
        $revision = $device->revision();
        $settings = DevicePolling::DEFAULTS;
        $settings[$key] = (string) ((int) $default + 1);
        $device->revise('Device', 'host.invalid', '', true, '', '', $revision, 0, $settings);
        expect($device->revision())->not->toBe($revision, $key);
        try {
            $device->revise('Stale', 'host.invalid', '', true, '', '', $revision, 0, DevicePolling::DEFAULTS);
            $this->fail('Stale polling accepted');
        } catch (DeviceEditConflict) {
            expect($device->description())->toBe('Device');
        }
    }
});

test('missing and extra fields are rejected', function (): void {
    foreach ([[], array_diff_key(DevicePolling::DEFAULTS, ['snmp_port' => true]), DevicePolling::DEFAULTS + ['snmp_password' => 'unexpected']] as $fields) {
        try {
            new DevicePolling($fields);
            $this->fail('Incomplete or extra polling fields accepted');
        } catch (\InvalidArgumentException) {
            expect(true)->toBeTrue();
        }
    }
});

test('supported boundary values and sentinel', function (): void {
    foreach ([0, 1] as $boundary) {
        $fields = DevicePolling::DEFAULTS;
        foreach (DevicePolling::RANGES as $key => $range) {
            $fields[$key] = $range[$boundary];
        }
        $fields['bulk_walk_size'] = '-1';
        $polling = new DevicePolling($fields);
        expect($polling->fields['bulk_walk_size'])->toBe('-1')
            ->and($polling->fields['ping_timeout'])->toBe((string) $fields['ping_timeout']);
    }
});
