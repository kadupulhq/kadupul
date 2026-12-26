<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DeviceMaintenance;

use Kadupul\Inventory\Domain\DeviceMaintenanceRequest;
use Kadupul\Inventory\Domain\DeviceMaintenanceState;
use Kadupul\Inventory\Domain\DeviceState;
use Kadupul\Inventory\Infrastructure\Legacy\DeviceDiagnosticText;

test('the validated revision state is passed unchanged to the worker adapter', function (): void {
    $actor = new \Kadupul\IdentityAccess\Contract\Actor(42, 'operator');
    $access = $this->createMock(\Kadupul\IdentityAccess\Contract\ConsoleAccess::class);
    $access->method('consoleActor')->willReturn($actor);
    $access->method('canManageDevices')->willReturn(true);
    $state = new DeviceMaintenanceState(new DeviceState(7, 'fixture', '192.0.2.1', true, 0, 3, 0), [3 => 'one', 5 => 'two'], [3 => 2, 5 => 2], false);
    $request = new DeviceMaintenanceRequest('reindex');
    $result = new \Kadupul\Inventory\Application\ReadModel\DeviceMaintenanceResult(true, 'completed');
    $port = $this->createMock(\Kadupul\Inventory\Application\Port\DeviceMaintenance::class);
    $port->expects($this->once())->method('findVisible')->with(42, 7)->willReturn($state);
    $port->expects($this->once())->method('execute')->with(42, 7, $request, $state->revision(), $this->identicalTo($state))->willReturn($result);
    expect((new \Kadupul\Inventory\Application\Command\MaintainDevice($access, $port))(7, $request, $state->revision()))->toBe($result);
});

test('authorization precedes maintenance reads and effects', function (): void {
    foreach ([null, new \Kadupul\IdentityAccess\Contract\Actor(42, 'operator')] as $actor) {
        $access = $this->createMock(\Kadupul\IdentityAccess\Contract\ConsoleAccess::class);
        $access->method('consoleActor')->willReturn($actor);
        $access->method('canManageDevices')->willReturn(false);
        $port = $this->createMock(\Kadupul\Inventory\Application\Port\DeviceMaintenance::class);
        $port->expects($this->never())->method('findVisible');
        $port->expects($this->never())->method('execute');
        expect(fn() => (new \Kadupul\Inventory\Application\Command\MaintainDevice($access, $port))(7, new DeviceMaintenanceRequest('enable-debug'), str_repeat('a', 64)))->toThrow(function (\Kadupul\Inventory\Application\Query\InventoryAccessDenied $error) use (&$actor): void {
            expect($error->unauthenticated)->toBe($actor === null);
        }, message: 'Unauthorized maintenance accepted');
    }
});

test('only bounded supported actions are accepted', function (): void {
    foreach ([['shell', 0], ['connectivity', 1], ['reload-query', 0], ['query-diagnostics', 16777216]] as [$operation, $query]) {
        try {
            new DeviceMaintenanceRequest($operation, $query);
            $this->fail('Invalid maintenance request accepted');
        } catch (\InvalidArgumentException) {
            expect(true)->toBeTrue();
        }
    }
});

test('reindex requires an enabled device', function (): void {
    $state = new DeviceMaintenanceState(new DeviceState(7, 'Router', 'router.invalid', false, 0, 1, 0), [], [], false);
    $this->expectException(\InvalidArgumentException::class);
    $state->assertRequest(new DeviceMaintenanceRequest('reindex'), $state->revision());
});

test('unassociated queries are rejected', function (): void {
    $state = new DeviceMaintenanceState(new DeviceState(7, 'Router', 'router.invalid', true, 0, 1, 0), [3 => 'Query'], [3 => 2], false);
    $this->expectException(\InvalidArgumentException::class);
    $state->assertRequest(new DeviceMaintenanceRequest('reload-query', 4), $state->revision());
});

test('quoted and remote credentials are redacted before markup is removed', function (): void {
    foreach (["quote'secret", 'quote"secret', 'tag<secret>', "line\nsecret"] as $secret) {
        $unix = "'" . str_replace("'", "'\\''", str_replace(["\n", "\r"], '', $secret)) . "'";
        $windows = '"' . str_replace('"', '\\"', $secret) . '"';
        foreach ([$secret, $unix, $windows] as $encoded) {
            $text = DeviceDiagnosticText::clean(htmlspecialchars($encoded, ENT_QUOTES, 'UTF-8'), ['snmp_password' => 'primary'], ['snmp_password' => $secret]);
            expect($text)->toContain('[redacted]')
                ->not->toContain('secret');
        }
    }
});

test('diagnostics are bounded plain text without credentials', function (): void {
    $text = DeviceDiagnosticText::clean('<b>Result</b><br>community=a&amp;b password=private' . "\0", ['snmp_community' => 'a&b', 'snmp_password' => 'private']);
    expect($text)->toBe("Result\ncommunity=[redacted] password=[redacted]");
    $text = DeviceDiagnosticText::clean(str_repeat('界', 30000), []);
    expect(strlen($text))->toBeLessThanOrEqual(65536)
        ->and(mb_check_encoding($text, 'UTF-8'))->toBeTrue();
});
