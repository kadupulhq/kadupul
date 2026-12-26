<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\Graphing\RrdtoolUpdater;

use Kadupul\Graphing\Application\Port\RrdTarget;
use Kadupul\Graphing\Application\Port\StorageRejected;
use Kadupul\Graphing\Domain\RrdCommand;
use Kadupul\Graphing\Infrastructure\Rrd\RrdtoolProcess;
use Kadupul\Graphing\Infrastructure\Rrd\RrdtoolUpdater;
use Kadupul\Telemetry\Contract\RejectionReason;
use Kadupul\Tests\Graphing\GraphingSamples;
use Kadupul\Tests\Graphing\TemporaryRrdRoot;

const T = GraphingSamples::EPOCH;

beforeEach(function (): void {
    $this->rrdtool = TemporaryRrdRoot::rrdtoolOrSkip($this);
    $this->root = TemporaryRrdRoot::create();
    $this->file = $this->root->createRrd($this->rrdtool, 'traffic.rrd', ['DS:traffic_in:COUNTER:600:0:U', 'DS:traffic_out:COUNTER:600:0:U']);
});

afterEach(function (): void {
    if (isset($this->root)) {
        $this->root->remove();
    }
});

test('an update writes the templated rows', function (): void {
    update(['--template', 'traffic_out:traffic_in', '1000000300:20:10', '1000000600:40:U']);

    expect($this->root->lastUpdate($this->rrdtool, $this->file))->toBe([T + 600, ['traffic_in' => 'U', 'traffic_out' => '40']]);
});

test('a row at or before the last update is out of order without the path', function (): void {
    update(['--template', 'traffic_in', '1000000600:1']);

    $e = failure(['--template', 'traffic_in', '1000000600:2']);

    expect($e->reason)->toBe(RejectionReason::OutOfOrder)
        ->and($e->getMessage())->toBe('RRDtool refused second 1000000600 because the file already holds second 1000000600.');
});

test('any other rrdtool error is a storage failure without the path', function (): void {
    $e = failure(['--template', 'missing_ds', '1000000300:1']);

    expect($e->reason)->toBe(RejectionReason::StorageFailure)
        ->and($e->getMessage())->toContain('exited with status 1')
        ->and($e->getMessage())->toContain("unknown DS name 'missing_ds'")
        ->and($e->getMessage())->not->toContain('/');
});

test('a file rrdtool cannot open is a storage failure without the path', function (): void {
    $garbage = $this->root->write('garbage.rrd', 'not an rrd file');

    expect(fn() => (new RrdtoolUpdater(new RrdtoolProcess($this->rrdtool)))->update(new RrdTarget($garbage), new RrdCommand('update', ['--template', 'x', '1000000300:1'])))->toThrow(function (StorageRejected $e): void {
        expect($e->reason)->toBe(RejectionReason::StorageFailure)
            ->and($e->getMessage())->not->toContain($this->root->path)
            ->and($e->getMessage())->not->toContain('/');
    }, message: 'The update succeeded.');
});

test('only an update with option free rows is run', function (): void {
    $updater = new RrdtoolUpdater(new RrdtoolProcess($this->rrdtool));
    foreach ([new RrdCommand('create', ['--template', 'x', '1:1']), new RrdCommand('update', ['--template', 'traffic_in', '--daemon', '1000000300:1']), new RrdCommand('update', ['1000000300:1:2'])] as $command) {
        expect(fn() => $updater->update(new RrdTarget($this->file), $command))->toThrow(\InvalidArgumentException::class, message: 'Ran ' . json_encode($command->arguments));
    }
    expect($this->root->lastUpdate($this->rrdtool, $this->file)[0])->toBe(T);
});

/** @param list<string> $arguments */
function update(array $arguments): void
{
    (new RrdtoolUpdater(new RrdtoolProcess(test()->rrdtool)))->update(new RrdTarget(test()->file), new RrdCommand('update', $arguments));
}

/** @param list<string> $arguments */
function failure(array $arguments): StorageRejected
{
    try {
        update($arguments);
    } catch (StorageRejected $e) {
        return $e;
    }
    test()->fail('The update succeeded.');
}
