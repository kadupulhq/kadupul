<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\Graphing\RrdStorageFactory;

use Kadupul\Graphing\Application\Port\RrdTarget;
use Kadupul\Graphing\Application\Port\StorageRejected;
use Kadupul\Graphing\Domain\RrdCommand;
use Kadupul\Graphing\Infrastructure\Rrd\ConfiguredRootTargetLocator;
use Kadupul\Graphing\Infrastructure\Rrd\InvalidRrdConfiguration;
use Kadupul\Graphing\Infrastructure\Rrd\RrdStorageFactory;
use Kadupul\Graphing\Infrastructure\Rrd\RrdtoolInspector;
use Kadupul\Graphing\Infrastructure\Rrd\RrdtoolUpdater;
use Kadupul\Graphing\Infrastructure\Rrd\UnconfiguredRrdStorage;
use Kadupul\Monitoring\Contract\StorageReference;
use Kadupul\Telemetry\Contract\RejectionReason;

test('empty settings give the refusing stand in', function (): void {
    $factory = new RrdStorageFactory();

    expect($factory->locator('', []))->toBeInstanceOf(UnconfiguredRrdStorage::class)
        ->and($factory->inspector(''))->toBeInstanceOf(UnconfiguredRrdStorage::class)
        ->and($factory->updater(''))->toBeInstanceOf(UnconfiguredRrdStorage::class);
});

test('the stand in refuses every storage call', function (): void {
    $storage = new UnconfiguredRrdStorage();
    $target = new RrdTarget('/nowhere/x.rrd');
    $calls = [
        static fn() => $storage->locate(new StorageReference('local-data:7')),
        static fn() => $storage->inspect($target),
        static fn() => $storage->update($target, new RrdCommand('update', ['--template', 'a', '1:2'])),
    ];
    foreach ($calls as $call) {
        expect(fn() => $call())->toThrow(function (StorageRejected $e): void {
            expect($e->reason)->toBe(RejectionReason::StorageFailure)
                ->and($e->getMessage())->toContain('not configured')
                ->and($e->getMessage())->not->toContain('/');
        }, message: 'Unconfigured storage must refuse.');
    }
});

test('configured settings give the real adapters', function (): void {
    $root = sys_get_temp_dir();
    $binary = PHP_BINARY;
    $factory = new RrdStorageFactory();

    expect($factory->locator($root, []))->toBeInstanceOf(ConfiguredRootTargetLocator::class)
        ->and($factory->inspector($binary))->toBeInstanceOf(RrdtoolInspector::class)
        ->and($factory->updater($binary))->toBeInstanceOf(RrdtoolUpdater::class);
});

test('an invalid non empty setting fails loudly instead of disabling storage', function (): void {
    $this->expectException(InvalidRrdConfiguration::class);
    (new RrdStorageFactory())->inspector('rrdtool');
});
