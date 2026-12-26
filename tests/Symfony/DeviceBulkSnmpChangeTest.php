<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DeviceBulkSnmpChange;

use Kadupul\Inventory\Domain\DeviceBulkSnmpChange;

function stored(): array
{
    return ['snmp_version' => '3', 'snmp_auth_protocol' => 'SHA', 'snmp_priv_protocol' => 'AES', 'snmp_context' => 'original', 'snmp_engine_id' => 'original-engine', 'snmp_community' => 'original-community', 'snmp_username' => 'original-user', 'snmp_password' => 'original-password', 'snmp_priv_passphrase' => 'original-privacy'];
}

test('partial update preserves every unchecked setting and secret', function (): void {
    $stored = stored();
    foreach ([true, false] as $value) {
        $change = new DeviceBulkSnmpChange(['keep_credentials' => $value, 'snmp_context' => 'new-context']);
        expect($change->resolve($stored))->toBe(array_replace($stored, ['snmp_context' => 'new-context']));
    }
    $change = new DeviceBulkSnmpChange(['keep_credentials' => false, 'snmp_password' => 'replacement-password']);
    expect($change->resolve($stored))->toBe(array_replace($stored, ['snmp_password' => 'replacement-password']));
});

test('explicit version change retains unchecked stored credentials', function (): void {
    foreach (['0', '1', '2'] as $version) {
        $stored = stored();
        $change = new DeviceBulkSnmpChange(['keep_credentials' => true, 'snmp_version' => $version]);
        expect($change->resolve($stored))->toBe(array_replace($stored, ['snmp_version' => $version]));
    }
});

test('selected protocol uses the devices actual version and credentials', function (): void {
    $change = new DeviceBulkSnmpChange(['keep_credentials' => true, 'snmp_priv_protocol' => 'AES256']);
    expect($change->resolve(stored())['snmp_priv_protocol'])->toBe('AES256');
    $this->expectException(\InvalidArgumentException::class);
    $change->resolve(array_replace(stored(), ['snmp_auth_protocol' => '[None]']));
});

test('untouched submission cannot construct a write command', function (): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('Select at least one supported SNMP setting.');
    new DeviceBulkSnmpChange(['keep_credentials' => true]);
});

test('invalid selected inputs fail before resolving secrets', function (): void {
    foreach ([['snmp_version' => null], ['snmp_version' => '4'], ['snmp_auth_protocol' => 'bogus'], ['snmp_context' => str_repeat('x', 65)], ['snmp_password' => "bad\0text"], ['extra' => 'ignored'], ['snmp_context' => []]] as $fields) {
        try {
            new DeviceBulkSnmpChange(['keep_credentials' => false] + $fields);
            $this->fail('Invalid selected setting accepted');
        } catch (\InvalidArgumentException) {
            expect(true)->toBeTrue();
        }
    }
});
