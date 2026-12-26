<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DeviceOptions;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Inventory\Application\Command\ChangeDeviceOptions;
use Kadupul\Inventory\Application\Port\DeviceOptions;
use Kadupul\Inventory\Application\Query\InventoryAccessDenied;
use Kadupul\Inventory\Domain\DeviceSelection;

test('authorized options change preserves selection and actor', function (): void {
    $access = $this->createMock(ConsoleAccess::class);
    $access->method('consoleActor')->willReturn(new Actor(42, 'operator'));
    $access->method('canManageDevices')->willReturn(true);
    $selection = new DeviceSelection([7 => str_repeat('a', 64)]);
    $port = $this->createMock(DeviceOptions::class);
    $port->expects($this->once())->method('changeOptions')->with(42, $selection, $this->callback(fn($change) => $change->fields === ['location' => 'Rack']));
    (new ChangeDeviceOptions($access, $port))($selection, new \Kadupul\Inventory\Domain\DeviceOptionsChange(['location' => 'Rack']));
});

test('authorization precedes options change', function (): void {
    foreach ([null, new Actor(42, 'operator')] as $actor) {
        $access = $this->createMock(ConsoleAccess::class);
        $access->method('consoleActor')->willReturn($actor);
        $access->method('canManageDevices')->willReturn(false);
        $port = $this->createMock(DeviceOptions::class);
        $port->expects($this->never())->method('changeOptions');
        expect(fn() => (new ChangeDeviceOptions($access, $port))(new DeviceSelection([7 => str_repeat('a', 64)]), new \Kadupul\Inventory\Domain\DeviceOptionsChange(['location' => 'Rack'])))->toThrow(function (InventoryAccessDenied $error) use (&$actor): void {
            expect($error->unauthenticated)->toBe($actor === null);
        }, message: 'Unauthorized options change accepted');
    }
});

test('only explicit valid options are accepted', function (): void {
    $change = new \Kadupul\Inventory\Domain\DeviceOptionsChange(['location' => '', 'snmp_timeout' => '0500']);
    expect($change->fields)->toBe(['snmp_timeout' => '500', 'location' => ''])
        ->and((new \Kadupul\Inventory\Domain\DeviceOptionsChange(['bulk_walk_size' => '-1']))->fields)->toBe(['bulk_walk_size' => '-1']);
    foreach ([[], ['poller_id' => 2], ['snmp_community' => 'secret'], ['location' => []], ['location' => str_repeat('x', 41)], ['location' => "bad\0value"], ['location' => "\xC3\x28"], ['snmp_timeout' => '0'], ['ping_method' => '4'], ['max_oids' => '61']] as $fields) {
        try {
            new \Kadupul\Inventory\Domain\DeviceOptionsChange($fields);
            $this->fail('Invalid options accepted');
        } catch (\InvalidArgumentException) {
            expect(true)->toBeTrue();
        }
    }
});

test('location length uses utf8 regardless of internal encoding', function (): void {
    $encoding = mb_internal_encoding();
    try {
        mb_internal_encoding('ISO-8859-1');
        $location = str_repeat('🌏', 40);
        $change = new \Kadupul\Inventory\Domain\DeviceOptionsChange(['location' => $location]);
        expect($change->fields['location'])->toBe($location);
        $this->expectException(\InvalidArgumentException::class);
        new \Kadupul\Inventory\Domain\DeviceOptionsChange(['location' => $location . '🌏']);
    } finally {
        mb_internal_encoding($encoding);
    }
});

test('changed options invalidate bulk confirmation', function (): void {
    $before = new \Kadupul\Inventory\Domain\DeviceState(1, 'Device', 'device.invalid', true, 0, 1, 0, ['location' => 'A']);
    $after = new \Kadupul\Inventory\Domain\DeviceState(1, 'Device', 'device.invalid', true, 0, 1, 0, ['location' => 'B']);
    $this->expectException(\Kadupul\Inventory\Domain\DeviceEditConflict::class);
    $after->assertRevision($before->revision());
});
