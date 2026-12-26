<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DeviceSnmpChange;

use Kadupul\Inventory\Domain\Device;
use Kadupul\Inventory\Domain\DeviceSnmpChange;
use Kadupul\Inventory\Domain\DeviceSnmpConfiguration as Snmp;

function fields(array $overrides = []): array
{
    return array_replace(['keep_credentials' => true] + Snmp::PUBLIC_DEFAULTS + Snmp::CREDENTIAL_DEFAULTS, $overrides);
}

test('keep resolves current credentials without putting them in public settings', function (): void {
    $change = new DeviceSnmpChange(fields());
    expect($change->fields['snmp_community'])->toBe('')
        ->and($change->resolve(['snmp_community' => 'rotated-secret'])['snmp_community'])->toBe('rotated-secret');
    \PHPUnit\Framework\Assert::assertArrayNotHasKey('snmp_community', $change->publicSettings());
});

test('explicit replacement and version downgrade', function (): void {
    $change = new DeviceSnmpChange(fields(['keep_credentials' => false, 'snmp_version' => '3', 'snmp_username' => 'operator', 'snmp_auth_protocol' => 'SHA384', 'snmp_password' => 'password-new', 'snmp_priv_protocol' => 'AES', 'snmp_priv_passphrase' => 'privacy-new']));
    expect($change->resolve(['snmp_password' => 'old'])['snmp_password'])->toBe('password-new');
    $downgrade = new DeviceSnmpChange(array_replace($change->fields, ['snmp_version' => '2', 'snmp_context' => 'old-context']));
    expect($downgrade->publicSettings()['snmp_auth_protocol'])->toBe('[None]')
        ->and($downgrade->publicSettings()['snmp_context'])->toBe('');
});

test('invalid settings do not partially mutate device', function (): void {
    foreach ([['keep_credentials' => null], ['keep_credentials' => 'keep'], ['snmp_version' => '4'], ['snmp_password' => 'unwanted'], ['keep_credentials' => false, 'snmp_version' => '3'], ['snmp_auth_protocol' => 'bogus'], ['snmp_context' => str_repeat('x', 65)], ['snmp_context' => "bad\0text"], ['extra' => 'ignored']] as $override) {
        $device = new Device(1, 'Before', 'router.invalid', '', true, '', '');
        $revision = $device->revision();
        try {
            $device->revise('After', 'router.invalid', '', true, '', '', $revision, 0, null, fields($override));
            $this->fail('Invalid SNMP accepted');
        } catch (\InvalidArgumentException) {
            expect($device->revision())->toBe($revision)
                ->and($device->description())->toBe('Before');
        }
    }
});

test('credential values cannot enter public configuration or revision', function (): void {
    $first = new Device(1, 'Device', 'router.invalid', '', true, '', '', 0, [], ['snmp_password' => 'first-secret']);
    $second = new Device(1, 'Device', 'router.invalid', '', true, '', '', 0, [], ['snmp_password' => 'second-secret']);
    expect($first->snmp())->toBe(Snmp::PUBLIC_DEFAULTS)
        ->and($second->revision())->toBe($first->revision());
    $revision = $first->revision();
    $first->revise('Device', 'router.invalid', '', true, '', '', $revision, 0, null, fields(['keep_credentials' => false, 'snmp_community' => 'replacement-secret']));
    expect($first->revision())->toBe($revision)
        ->and($first->snmpChange()->resolve([])['snmp_community'])->toBe('replacement-secret');
});

test('public settings invalidate old revision', function (): void {
    $device = new Device(1, 'Device', 'router.invalid', '', true, '', '');
    $revision = $device->revision();
    $device->revise('Device', 'router.invalid', '', true, '', '', $revision, 0, null, fields(['snmp_version' => '1']));
    expect($device->revision())->not->toBe($revision);
});

test('v3 protocol and passphrase requirements', function (): void {
    $valid = fields(['keep_credentials' => false, 'snmp_version' => '3', 'snmp_username' => 'operator', 'snmp_auth_protocol' => 'SHA384', 'snmp_password' => 'password-eight', 'snmp_priv_protocol' => 'AES', 'snmp_priv_passphrase' => 'privacy-eight']);
    foreach ([['snmp_auth_protocol' => '[None]'], ['snmp_password' => 'short'], ['snmp_priv_passphrase' => 'short'], ['snmp_priv_protocol' => 'unsupported']] as $override) {
        try {
            new DeviceSnmpChange(array_replace($valid, $override));
            $this->fail('Invalid SNMPv3 combination accepted');
        } catch (\InvalidArgumentException $error) {
            expect($error->getMessage())->not->toContain('password-eight')
                ->and($error->getMessage())->not->toContain('privacy-eight');
        }
    }
    foreach (array_keys(Snmp::PUBLIC_DEFAULTS + Snmp::CREDENTIAL_DEFAULTS) as $key) {
        $missing = $valid;
        unset($missing[$key]);
        expect(fn() => new DeviceSnmpChange($missing))->toThrow(function (\InvalidArgumentException $error): void {
            expect($error->getMessage())->toBe('Submit all SNMP settings.');
        }, message: 'Missing SNMP field accepted: ' . $key);
    }
});

test('non v3 resolution clears v3 secrets before calling legacy persistence', function (): void {
    foreach (['0', '1', '2'] as $version) {
        foreach ([true, false] as $keep) {
            $credentials = ['snmp_community' => 'community', 'snmp_username' => 'user', 'snmp_password' => 'auth-secret', 'snmp_priv_passphrase' => 'privacy-secret'];
            $fields = fields(['snmp_version' => $version, 'keep_credentials' => $keep]);
            if (!$keep) {
                $fields = array_replace($fields, $credentials);
            }
            $resolved = (new DeviceSnmpChange($fields))->resolve($credentials);
            expect($resolved['snmp_community'])->toBe('community');
            foreach (['snmp_username', 'snmp_password', 'snmp_priv_passphrase'] as $key) {
                expect($resolved[$key])->toBe('');
            }
        }
    }
});

test('stored credentials are validated after resolution', function (): void {
    $change = new DeviceSnmpChange(fields(['snmp_version' => '3', 'snmp_auth_protocol' => 'SHA', 'snmp_priv_protocol' => 'AES']));
    $this->expectException(\InvalidArgumentException::class);
    $change->resolve(['snmp_username' => 'user', 'snmp_password' => 'short', 'snmp_priv_passphrase' => 'short']);
});
