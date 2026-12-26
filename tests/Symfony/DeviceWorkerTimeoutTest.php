<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DeviceWorkerTimeout;

use Kadupul\Inventory\Domain\DeviceMaintenanceRequest;
use Kadupul\Inventory\Domain\DeviceMaintenanceState;
use Kadupul\Inventory\Domain\DeviceState;
use Kadupul\Inventory\Infrastructure\Legacy\DeviceWorkerTimeout;

test('remote reindex budgets every associated query and keeps the local margin', function (): void {
    $remote = new DeviceMaintenanceState(new DeviceState(7, 'fixture', '192.0.2.1', true, 0, 3, 0), [1 => 'one', 2 => 'two', 3 => 'three'], [1 => 2, 2 => 2, 3 => 2], false);
    $local = new DeviceMaintenanceState(new DeviceState(8, 'fixture', '192.0.2.2', true, 0, 1, 0), [1 => 'one'], [1 => 2], false);
    foreach (['reindex' => 1020, 'reload-query' => 420, 'query-diagnostics' => 420, 'connectivity' => 420, 'refresh-cache' => 120, 'enable-debug' => 120, 'disable-debug' => 120] as $operation => $expected) {
        $request = new DeviceMaintenanceRequest($operation, in_array($operation, ['reload-query', 'query-diagnostics'], true) ? 1 : 0);
        expect(DeviceWorkerTimeout::maintenance($remote, $request))->toBe($expected)
            ->and(DeviceWorkerTimeout::maintenance($local, $request))->toBe(120);
    }
    $empty = new DeviceMaintenanceState($remote->device, [], [], false);
    expect(DeviceWorkerTimeout::maintenance($empty, new DeviceMaintenanceRequest('reindex')))->toBe(120);
    $single = new DeviceMaintenanceState($remote->device, [4 => 'four'], [4 => 2], false);
    expect(DeviceWorkerTimeout::maintenance($single, new DeviceMaintenanceRequest('reindex')))->toBe(420);
});

test('query association add and change have time for the allowed remote request', function (): void {
    foreach (['add' => 420, 'change' => 420, 'remove' => 120] as $operation => $expected) {
        expect(DeviceWorkerTimeout::assignment('associations', ['kind' => 'query', 'operation' => $operation]))->toBe($expected)
            ->and(DeviceWorkerTimeout::assignment('associations', ['kind' => 'graph', 'operation' => $operation]))->toBe(120)
            ->and(DeviceWorkerTimeout::assignment('template', ['kind' => 'query', 'operation' => $operation]))->toBe(120);
    }
    foreach ([1, 30, 120, 300] as $configuredTimeout) {
        expect(DeviceWorkerTimeout::forRemoteCalls(3))->toBeGreaterThanOrEqual($configuredTimeout * 3 + 120);
    }
});

test('negative counts are rejected', function (): void {
    $this->expectException(\InvalidArgumentException::class);
    DeviceWorkerTimeout::forRemoteCalls(-1);
});
