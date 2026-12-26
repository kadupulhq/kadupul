<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\Graphing\RrdtoolInspector;

use Kadupul\Graphing\Application\Port\RrdTarget;
use Kadupul\Graphing\Application\Port\StorageRejected;
use Kadupul\Graphing\Infrastructure\Rrd\RrdtoolInspector;
use Kadupul\Graphing\Infrastructure\Rrd\RrdtoolProcess;
use Kadupul\Telemetry\Contract\RejectionReason;
use Kadupul\Tests\Graphing\GraphingSamples;
use Kadupul\Tests\Graphing\TemporaryRrdRoot;

beforeEach(function (): void {
    $this->rrdtool = TemporaryRrdRoot::rrdtoolOrSkip($this);
    $this->root = TemporaryRrdRoot::create();
});

afterEach(function (): void {
    if (isset($this->root)) {
        $this->root->remove();
    }
});

test('it reports each data source type and the last update', function (): void {
    $file = $this->root->createRrd($this->rrdtool, 'mixed.rrd', [
        'DS:traffic_in:COUNTER:600:0:U',
        'DS:temp:GAUGE:600:U:U',
        'DS:delta:DERIVE:600:U:U',
        'DS:events:ABSOLUTE:600:0:U',
    ]);

    $info = inspector()->inspect(new RrdTarget($file));

    expect($info->lastUpdate)->toBe(GraphingSamples::EPOCH)
        ->and($info->dataSourceTypes)->toBe(['traffic_in' => 'COUNTER', 'temp' => 'GAUGE', 'delta' => 'DERIVE', 'events' => 'ABSOLUTE']);
});

test('a missing file is target missing', function (): void {
    assertRejected(RejectionReason::TargetMissing, $this->root->path . '/absent.rrd');
});

test('a file rrdtool cannot read is a storage failure without its path', function (): void {
    assertRejected(RejectionReason::StorageFailure, $this->root->write('garbage.rrd', 'not an rrd file'));
});

function inspector(): RrdtoolInspector
{
    return new RrdtoolInspector(new RrdtoolProcess(test()->rrdtool));
}

function assertRejected(RejectionReason $reason, string $file): void
{
    expect(fn() => inspector()->inspect(new RrdTarget($file)))->toThrow(function (StorageRejected $e) use (&$reason): void {
        expect($e->reason)->toBe($reason)
            ->and($e->getMessage())->not->toContain('/');
    }, message: 'The file was inspected.');
}
