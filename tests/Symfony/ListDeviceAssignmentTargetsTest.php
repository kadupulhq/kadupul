<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\ListDeviceAssignmentTargets;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Inventory\Application\Port\DeviceCollectorAssignments;
use Kadupul\Inventory\Application\Port\DeviceTemplateAssignments;
use Kadupul\Inventory\Application\Port\SiteAssignmentCatalog;
use Kadupul\Inventory\Application\Query\InventoryAccessDenied;
use Kadupul\Inventory\Application\Query\ListDeviceAssignmentTargets;

test('authorization precedes every catalog read', function (): void {
    foreach ([null, new Actor(7, 'operator')] as $actor) {
        $access = $this->createMock(ConsoleAccess::class);
        $access->method('consoleActor')->willReturn($actor);
        $access->expects($actor === null ? $this->never() : $this->once())->method('canManageDevices')->willReturn(false);
        $collectors = $this->createMock(DeviceCollectorAssignments::class);
        $templates = $this->createMock(DeviceTemplateAssignments::class);
        $sites = $this->createMock(SiteAssignmentCatalog::class);
        $collectors->expects($this->never())->method('collectors');
        $templates->expects($this->never())->method('templates');
        $sites->expects($this->never())->method('sites');
        expect(fn() => (new ListDeviceAssignmentTargets($access, $collectors, $templates, $sites))('site'))->toThrow(function (InventoryAccessDenied $error) use (&$actor): void {
            expect($error->unauthenticated)->toBe($actor === null);
        }, message: 'Unauthorized catalog read succeeded');
    }
});

test('each kind reads only its own catalog', function (): void {
    foreach (['site', 'template', 'collector', 'unknown'] as $kind) {
        $access = $this->createMock(ConsoleAccess::class);
        $access->method('consoleActor')->willReturn(new Actor(7, 'operator'));
        $access->method('canManageDevices')->willReturn(true);
        $collectors = $this->createMock(DeviceCollectorAssignments::class);
        $templates = $this->createMock(DeviceTemplateAssignments::class);
        $sites = $this->createMock(SiteAssignmentCatalog::class);
        foreach ([['collector', $collectors, 'collectors'], ['template', $templates, 'templates'], ['site', $sites, 'sites']] as [$candidate, $port, $method]) {
            $port->expects($candidate === $kind ? $this->once() : $this->never())->method($method)->willReturn([9 => $candidate]);
        }
        try {
            expect((new ListDeviceAssignmentTargets($access, $collectors, $templates, $sites))($kind))->toBe([9 => $kind])
                ->and($kind)->not->toBe('unknown');
        } catch (\InvalidArgumentException) {
            expect($kind)->toBe('unknown');
        }
    }
});
