<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\Monitoring\DiscoverDeviceCapabilities;

use Kadupul\Monitoring\Application\DiscoverDeviceCapabilities;
use Kadupul\Monitoring\Domain\Capability;
use Kadupul\Monitoring\Domain\CapabilityDiscoveryResult;
use Kadupul\Monitoring\Domain\CapabilityStatus;
use Kadupul\Monitoring\Domain\InvalidCapability;
use Kadupul\Monitoring\Domain\ModelReference;
use Kadupul\Monitoring\Infrastructure\Persistence\InMemoryDeviceCapabilityStore;
use Kadupul\Telemetry\Contract\CollectionErrorCode;
use Kadupul\Telemetry\Contract\CollectionStatus;
use Kadupul\Tests\Monitoring\Fakes\FakeOpenConfigCapabilityProvider;
use Kadupul\Tests\Monitoring\Fakes\FakeSnmpCapabilityProvider;
use Kadupul\Tests\Monitoring\RegistryFixture;

const DEVICE = 42;

beforeEach(function (): void {
    $this->gnmi = new FakeOpenConfigCapabilityProvider();
    $this->snmp = new FakeSnmpCapabilityProvider();
    $this->store = new InMemoryDeviceCapabilityStore();
    $this->discover = new DiscoverDeviceCapabilities([$this->gnmi, $this->snmp], $this->store, RegistryFixture::catalog());
});

test('results from every provider are merged with registry capabilities', function (): void {
    advertiseOpenConfig();
    $this->snmp->verify(DEVICE, RegistryFixture::IF_MIB_NS, 'IF-MIB', RegistryFixture::IF_MIB_REV);

    $result = ($this->discover)(DEVICE);

    expect($result->status())->toBe(CollectionStatus::Succeeded)
        ->and($result->errors)->toBe([]);
    $interfaces = only($result, 'openconfig-interfaces');
    expect($interfaces->status)->toBe(CapabilityStatus::Advertised)
        ->and($interfaces->source)->toBe('gnmi')
        ->and($interfaces->provides)->toBe(['openconfig-interfaces']);
    $ifMib = only($result, 'IF-MIB');
    expect($ifMib->status)->toBe(CapabilityStatus::Verified)
        ->and($ifMib->source)->toBe('snmp')
        ->and($ifMib->provides)->toBe(['snmp:if-mib'])
        ->and($this->store->capabilitiesFor(DEVICE))->toHaveCount(3);
});

test('repeating discovery yields an equal result and no duplicate records', function (): void {
    advertiseOpenConfig();
    $this->snmp->advertise(DEVICE, RegistryFixture::IF_MIB_NS, 'IF-MIB', RegistryFixture::IF_MIB_REV);

    $first = ($this->discover)(DEVICE);
    $stored = $this->store->capabilitiesFor(DEVICE);
    $second = ($this->discover)(DEVICE);

    expect($second)->toEqual($first)
        ->and($this->store->capabilitiesFor(DEVICE))->toEqual($stored)
        ->and($this->store->capabilitiesFor(DEVICE))->toHaveCount(3);
});

test('an advertisement does not weaken a stored verification outcome', function (): void {
    $this->snmp->verify(DEVICE, RegistryFixture::IF_MIB_NS, 'IF-MIB', RegistryFixture::IF_MIB_REV);
    $this->snmp->report(DEVICE, 'urn:example:ent', 'ENTITY-MIB', '2005-08-10', CapabilityStatus::Unsupported, 'entPhysicalTable returned noSuchObject');
    ($this->discover)(DEVICE);

    $this->snmp->advertise(DEVICE, RegistryFixture::IF_MIB_NS, 'IF-MIB', RegistryFixture::IF_MIB_REV);
    $this->snmp->report(DEVICE, 'urn:example:ent', 'ENTITY-MIB', '2005-08-10', CapabilityStatus::Unknown);
    ($this->discover)(DEVICE);

    $stored = storedByName();
    expect($stored['IF-MIB']->status)->toBe(CapabilityStatus::Verified)
        ->and($stored['ENTITY-MIB']->status)->toBe(CapabilityStatus::Unsupported)
        ->and($stored['ENTITY-MIB']->reason)->toBe('entPhysicalTable returned noSuchObject');
});

test('a new verification outcome replaces an earlier one', function (): void {
    $this->snmp->verify(DEVICE, RegistryFixture::IF_MIB_NS, 'IF-MIB', RegistryFixture::IF_MIB_REV);
    ($this->discover)(DEVICE);
    $this->snmp->report(DEVICE, RegistryFixture::IF_MIB_NS, 'IF-MIB', RegistryFixture::IF_MIB_REV, CapabilityStatus::Unsupported, 'ifXTable timed out');

    $result = ($this->discover)(DEVICE);

    expect(only($result, 'IF-MIB')->status)->toBe(CapabilityStatus::Unsupported)
        ->and(only($result, 'IF-MIB')->reason)->toBe('ifXTable timed out');
});

test('a failing provider is reported and does not abort the others', function (): void {
    $this->snmp->verify(DEVICE, RegistryFixture::IF_MIB_NS, 'IF-MIB', RegistryFixture::IF_MIB_REV);
    advertiseOpenConfig();
    ($this->discover)(DEVICE);
    $this->gnmi->failWith(new \RuntimeException('connection refused on port 9339'));

    $result = ($this->discover)(DEVICE);

    expect($this->snmp->calls)->toBe(2)
        ->and($result->status())->toBe(CollectionStatus::Partial)
        ->and($result->errors)->toHaveCount(1)
        ->and($result->errors[0]->code)->toBe(CollectionErrorCode::Unavailable)
        ->and($result->errors[0]->message)->toContain('gnmi')
        ->toContain('connection refused on port 9339');
    // The previous gNMI results stay as they were.
    expect(only($result, 'openconfig-interfaces')->status)->toBe(CapabilityStatus::Advertised)
        ->and(only($result, 'IF-MIB')->status)->toBe(CapabilityStatus::Verified);
});

test('every provider failing is a failed discovery', function (): void {
    $this->gnmi->failWith(new \RuntimeException('timeout'));
    $this->snmp->failWith(new \RuntimeException('no response from agent'));

    $result = ($this->discover)(DEVICE);

    expect($result->status())->toBe(CollectionStatus::Failed)
        ->and($result->errors)->toHaveCount(2);
});

test('a provider answering for another device is an error not data', function (): void {
    $this->snmp->verify(7, RegistryFixture::IF_MIB_NS, 'IF-MIB', RegistryFixture::IF_MIB_REV);
    $wrong = new class implements \Kadupul\Monitoring\Application\Port\CapabilityProvider {
        public function protocol(): string
        {
            return 'snmp';
        }

        public function discoverCapabilities(int $deviceId): CapabilityDiscoveryResult
        {
            return new CapabilityDiscoveryResult(7, []);
        }
    };
    $discover = new DiscoverDeviceCapabilities([$wrong], $this->store, RegistryFixture::catalog());

    $result = $discover(DEVICE);

    expect($result->status())->toBe(CollectionStatus::Failed)
        ->and($result->errors[0]->message)->toContain('device 7');
});

test('an unregistered model is unknown with a reason', function (): void {
    $this->gnmi->advertise(DEVICE, 'http://example.net/yang/vendor-qos', 'vendor-qos', '2023-01-01');

    $result = ($this->discover)(DEVICE);

    $qos = only($result, 'vendor-qos');
    expect($qos->status)->toBe(CapabilityStatus::Unknown)
        ->and($qos->provides)->toBe([])
        ->and((string) $qos->reason)->toContain('not registered');
    // The device's own claim is kept as it was reported.
    expect(storedByName()['vendor-qos']->status)->toBe(CapabilityStatus::Advertised);
});

test('an unregistered revision of a known model is unknown', function (): void {
    $this->gnmi->advertise(DEVICE, RegistryFixture::OC_INTERFACES_NS, 'openconfig-interfaces', '2015-01-01');

    $qos = only(($this->discover)(DEVICE), 'openconfig-interfaces');

    expect($qos->status)->toBe(CapabilityStatus::Unknown)
        ->and((string) $qos->reason)->toContain('2015-01-01');
});

test('a missing dependency makes the capability partial', function (): void {
    $this->gnmi->verify(DEVICE, RegistryFixture::OC_INTERFACES_NS, 'openconfig-interfaces', RegistryFixture::OC_INTERFACES_REV);

    $interfaces = only(($this->discover)(DEVICE), 'openconfig-interfaces');

    expect($interfaces->status)->toBe(CapabilityStatus::Partial)
        ->and((string) $interfaces->reason)->toContain('openconfig-types')
        ->and((string) $interfaces->reason)->toContain('does not advertise')
        ->and($interfaces->provides)->toBe(['openconfig-interfaces']);
    // Once the device advertises the dependency the assessment recovers; the
    // stored verification was never downgraded.
    $this->gnmi->advertise(DEVICE, RegistryFixture::OC_TYPES_NS, 'openconfig-types', RegistryFixture::OC_TYPES_REV);
    expect(only(($this->discover)(DEVICE), 'openconfig-interfaces')->status)->toBe(CapabilityStatus::Verified);
});

test('a dependency below the required revision makes the capability unsupported', function (): void {
    $this->gnmi->advertise(DEVICE, RegistryFixture::OC_INTERFACES_NS, 'openconfig-interfaces', RegistryFixture::OC_INTERFACES_REV);
    $this->gnmi->advertise(DEVICE, RegistryFixture::OC_TYPES_NS, 'openconfig-types', '2017-01-01');

    $interfaces = only(($this->discover)(DEVICE), 'openconfig-interfaces');

    expect($interfaces->status)->toBe(CapabilityStatus::Unsupported)
        ->and((string) $interfaces->reason)->toContain('2019-04-16')
        ->and((string) $interfaces->reason)->toContain('2017-01-01');
});

test('a withdrawn advertisement becomes unknown but a verified model is kept', function (): void {
    advertiseOpenConfig();
    $this->snmp->verify(DEVICE, RegistryFixture::IF_MIB_NS, 'IF-MIB', RegistryFixture::IF_MIB_REV);
    ($this->discover)(DEVICE);
    $this->gnmi->withdraw(DEVICE, RegistryFixture::OC_INTERFACES_NS, 'openconfig-interfaces');
    $this->snmp->withdraw(DEVICE, RegistryFixture::IF_MIB_NS, 'IF-MIB');

    $result = ($this->discover)(DEVICE);

    $interfaces = only($result, 'openconfig-interfaces');
    expect($interfaces->status)->toBe(CapabilityStatus::Unknown)
        ->and($interfaces->reason)->toBe('No longer advertised over gnmi.')
        ->and(only($result, 'IF-MIB')->status)->toBe(CapabilityStatus::Verified)
        ->and(array_map(static fn(Capability $c): string => $c->model->name, $result->notReported))->toBe(['IF-MIB']);
});

test('a provider may only report its own protocol', function (): void {
    $this->expectException(InvalidCapability::class);
    $this->expectExceptionMessage('protocol');

    new Capability(new ModelReference('yang', 'urn:x', 'x', '2020-01-01'), 'SNMP v2', CapabilityStatus::Advertised);
});

test('a model reference rejects an unknown family', function (): void {
    $this->expectException(InvalidCapability::class);

    new ModelReference('mib', 'urn:x', 'x', '1');
});

function advertiseOpenConfig(): void
{
    test()->gnmi->advertise(DEVICE, RegistryFixture::OC_INTERFACES_NS, 'openconfig-interfaces', RegistryFixture::OC_INTERFACES_REV);
    test()->gnmi->advertise(DEVICE, RegistryFixture::OC_TYPES_NS, 'openconfig-types', RegistryFixture::OC_TYPES_REV);
}

function only(CapabilityDiscoveryResult $result, string $name): Capability
{
    $matches = array_values(array_filter($result->capabilities, static fn(Capability $c): bool => $c->model->name === $name));
    expect($matches)->toHaveCount(1, $name);

    return $matches[0];
}

/** @return array<string, Capability> */
function storedByName(): array
{
    $byName = [];
    foreach (test()->store->capabilitiesFor(DEVICE) as $capability) {
        $byName[$capability->model->name] = $capability;
    }

    return $byName;
}
