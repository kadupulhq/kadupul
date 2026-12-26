<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DeviceEdit;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Inventory\Application\Command\EditDevice;
use Kadupul\Inventory\Application\Port\DeviceEditor;
use Kadupul\Inventory\Application\Query\InventoryAccessDenied;
use Kadupul\Inventory\Domain\Device;
use Kadupul\Inventory\Domain\DeviceEditConflict;

test('stale revision does not change the aggregate', function (): void {
    $device = new Device(7, 'Before', 'before.invalid', 'Original notes', true, '', '');
    try {
        $device->revise('After', 'after.invalid', '', false, '', '', str_repeat('0', 64));
        $this->fail('Expected conflict');
    } catch (DeviceEditConflict) {
        expect($device->description())->toBe('Before')
            ->and($device->notes())->toBe('Original notes');
    }
});

test('validation is atomic', function (string $name, string $hostname, string $notes): void {
    $device = new Device(7, 'Before', 'before.invalid', 'Original notes', true, '', '');
    $before = $device->revision();
    try {
        $device->revise($name, $hostname, $notes, false, '', '', $before);
        $this->fail('Expected validation error');
    } catch (\InvalidArgumentException) {
        expect($device->revision())->toBe($before);
    }
})->with('invalid changes');

dataset('invalid changes', function (): iterable {
    yield 'missing name' => ['', 'host.invalid', ''];
    yield 'long name' => [str_repeat('x', 151), 'host.invalid', ''];
    yield 'command delimiter' => ['Name', 'host;command', ''];
    yield 'missing host' => ['Name', '', ''];
    yield 'oversized field' => ['Name', 'host.invalid', str_repeat('x', 65536)];
    yield 'invalid UTF-8' => ['Name', 'host.invalid', "\xff"];
});

test('command passes actor and expected revision to write port', function (): void {
    $access = $this->createMock(ConsoleAccess::class);
    $access->method('consoleActor')->willReturn(new Actor(42, 'operator'));
    $access->method('canManageDevices')->willReturn(true);
    $device = new Device(7, 'Before', 'before.invalid', '', true, '', '');
    $revision = $device->revision();
    $port = $this->createMock(DeviceEditor::class);
    $port->expects($this->once())->method('findVisible')->with(42, 7)->willReturn($device);
    $port->expects($this->once())->method('save')->with(42, $this->callback(fn(Device $saved) => $saved->description() === 'After' && $saved->hostname() === 'after.invalid' && !$saved->enabled() && $saved->location() === 'Rack 2' && $saved->externalId() === 'asset-42'), $revision);
    (new EditDevice($access, $port))(7, 'After', 'after.invalid', 'Notes', false, 'Rack 2', 'asset-42', $revision);
});

test('polling change invalidates an older details form', function (): void {
    $device = new Device(7, 'Device', 'host.invalid', '', true, '', '');
    $original = $device->revision();
    $device->revise('Device', 'host.invalid', '', false, '', '', $original);
    expect($device->enabled())->toBeFalse()
        ->and($device->revision())->not->toBe($original);
    $this->expectException(DeviceEditConflict::class);
    $device->revise('Stale edit', 'host.invalid', '', true, '', '', $original);
});

test('disabled device can be enabled with current revision', function (): void {
    $device = new Device(7, 'Device', 'host.invalid', '', false, '', '');
    $device->revise('Device', 'host.invalid', '', true, '', '', $device->revision());
    expect($device->enabled())->toBeTrue();
});

test('metadata validation does not partially apply an edit', function (string $location, string $externalId): void {
    $device = new Device(7, 'Before', 'host.invalid', 'Notes', true, 'Rack 1', 'asset-7');
    $revision = $device->revision();
    try {
        $device->revise('After', 'other.invalid', '', false, $location, $externalId, $revision);
        $this->fail('Expected validation error');
    } catch (\InvalidArgumentException) {
        expect($device->revision())->toBe($revision);
    }
})->with('invalid metadata');

dataset('invalid metadata', function (): iterable {
    foreach ([str_repeat('界', 41), "\xff", "invalid\0text"] as $i => $invalid) {
        yield "location $i" => [$invalid, 'valid'];
        yield "external id $i" => ['valid', $invalid];
    }
});

test('metadata supports forty unicode characters and explicit clearing', function (): void {
    $device = new Device(7, 'Device', 'host.invalid', '', true, '', '');
    $value = str_repeat('界', 40);
    $device->revise('Device', 'host.invalid', '', true, $value, $value, $device->revision());
    expect($device->location())->toBe($value)
        ->and($device->externalId())->toBe($value);
    $device->revise('Device', 'host.invalid', '', true, '', '', $device->revision());
    expect($device->location())->toBe('')
        ->and($device->externalId())->toBe('');
});

test('metadata changes invalidate earlier forms', function (string $location, string $externalId): void {
    $device = new Device(7, 'Device', 'host.invalid', '', true, '', '');
    $revision = $device->revision();
    $device->revise('Device', 'host.invalid', '', true, $location, $externalId, $revision);
    $this->expectException(DeviceEditConflict::class);
    $device->revise('Stale', 'host.invalid', '', true, '', '', $revision);
})->with('metadata changes');

dataset('metadata changes', function (): iterable {
    yield ['Rack 1', ''];
    yield ['', 'asset-7'];
});

test('site assignment participates in revision and cannot partially mutate', function (): void {
    $device = new Device(7, 'Device', 'host.invalid', '', true, '', '', 12);
    $revision = $device->revision();
    try {
        $device->revise('Changed', 'host.invalid', '', true, '', '', $revision, -1);
        $this->fail('Invalid site accepted');
    } catch (\InvalidArgumentException) {
        expect($device->siteId())->toBe(12)
            ->and($device->revision())->toBe($revision);
    }
    $device->revise('Device', 'host.invalid', '', true, '', '', $revision, 0);
    expect($device->siteId())->toBe(0)
        ->and($device->revision())->not->toBe($revision);
    $this->expectException(DeviceEditConflict::class);
    $device->revise('Device', 'host.invalid', '', true, '', '', $revision, 12);
});

test('site catalog requires management authorization', function (): void {
    $access = $this->createMock(ConsoleAccess::class);
    $access->method('consoleActor')->willReturn(new Actor(42, 'viewer'));
    $catalog = $this->createMock(\Kadupul\Inventory\Application\Port\SiteAssignmentCatalog::class);
    $catalog->expects($this->never())->method('sites');
    $this->expectException(InventoryAccessDenied::class);
    (new \Kadupul\Inventory\Application\Query\ListAssignableSites($access, $catalog))();
});

test('unauthorized command cannot read or write device', function (): void {
    $access = $this->createMock(ConsoleAccess::class);
    $access->method('consoleActor')->willReturn(new Actor(42, 'viewer'));
    $access->method('canManageDevices')->willReturn(false);
    $port = $this->createMock(DeviceEditor::class);
    $port->expects($this->never())->method('findVisible');
    $port->expects($this->never())->method('save');
    $this->expectException(InventoryAccessDenied::class);
    (new EditDevice($access, $port))(7, 'After', 'after.invalid', '', false, '', '', 'untrusted');
});
