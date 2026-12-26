<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DeviceBulkAssignment;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Inventory\Application\Command\AssignDevices;
use Kadupul\Inventory\Application\Port\DeviceBulkAssignments;
use Kadupul\Inventory\Application\Query\InventoryAccessDenied;
use Kadupul\Inventory\Domain\DeviceSelection;

test('authorized assignment preserves selection and actor', function (): void {
    $access = $this->createMock(ConsoleAccess::class);
    $access->method('consoleActor')->willReturn(new Actor(42, 'operator'));
    $access->method('canManageDevices')->willReturn(true);
    $selection = new DeviceSelection([7 => str_repeat('a', 64)]);
    $port = $this->createMock(DeviceBulkAssignments::class);
    $port->expects($this->once())->method('assign')->with(42, $selection, $this->callback(fn($change) => $change->kind === 'site' && $change->targetId === 3));
    (new AssignDevices($access, $port))($selection, new \Kadupul\Inventory\Domain\DeviceBulkAssignment('site', 3));
});

test('authorization precedes assignment', function (): void {
    foreach ([null, new Actor(42, 'operator')] as $actor) {
        $access = $this->createMock(ConsoleAccess::class);
        $access->method('consoleActor')->willReturn($actor);
        $access->method('canManageDevices')->willReturn(false);
        $port = $this->createMock(DeviceBulkAssignments::class);
        $port->expects($this->never())->method('assign');
        expect(fn() => (new AssignDevices($access, $port))(new DeviceSelection([7 => str_repeat('a', 64)]), new \Kadupul\Inventory\Domain\DeviceBulkAssignment('site', 3)))->toThrow(function (InventoryAccessDenied $error) use (&$actor): void {
            expect($error->unauthenticated)->toBe($actor === null);
        }, message: 'Unauthorized assignment accepted');
    }
});

test('only valid assignments are accepted', function (): void {
    foreach ([['site', 0], ['site', 4294967295], ['template', 0], ['collector', 1]] as [$kind, $id]) {
        $assignment = new \Kadupul\Inventory\Domain\DeviceBulkAssignment($kind, $id);
        expect($assignment->targetId)->toBe($id);
    }
    foreach ([['site', -1], ['site', 4294967296], ['template', 16777216], ['collector', 0], ['snmp', 1]] as [$kind, $id]) {
        try {
            new \Kadupul\Inventory\Domain\DeviceBulkAssignment($kind, $id);
            $this->fail('Invalid assignment accepted');
        } catch (\InvalidArgumentException) {
            expect(true)->toBeTrue();
        }
    }
});

test('unchanged collector does not require a full replication snapshot', function (): void {
    $row = ['site_id' => 0, 'poller_id' => 2, 'host_template_id' => 0, 'disabled' => ''];
    $identity = $this->createMock(\PDOStatement::class);
    $identity->method('execute')->willReturn(true);
    $identity->method('fetch')->willReturn($row);
    $ownership = $this->createMock(\PDOStatement::class);
    $ownership->method('execute')->willReturn(true);
    $ownership->method('fetchColumn')->willReturn(0);
    $primary = $this->createMock(\PDO::class);
    $primary->expects($this->exactly(2))->method('prepare')->willReturnCallback(static fn($sql) => str_starts_with($sql, 'SELECT poller_id') ? $identity : $ownership);
    $primary->expects($this->never())->method('query');
    $remote = $this->createMock(\PDO::class);
    $remote->expects($this->once())->method('prepare')->with($this->stringStartsWith('SELECT poller_id'))->willReturn($identity);
    $remote->expects($this->never())->method('query');
    (new \Kadupul\Inventory\Infrastructure\Legacy\DeviceBulkAssignmentWriter(new \Kadupul\Platform\Infrastructure\Legacy\NativeReferenceWriteTransactionRunner()))->verify($primary, [2 => $remote], new \Kadupul\Inventory\Domain\DeviceState(7, 'Router', 'router.invalid', true, 0, 2, 0), new \Kadupul\Inventory\Domain\DeviceBulkAssignment('collector', 2));
});
