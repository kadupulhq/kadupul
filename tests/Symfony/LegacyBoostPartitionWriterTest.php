<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\LegacyBoostPartitionWriter;

use Kadupul\Graphing\Domain\BoostArchiveSet;
use Kadupul\Graphing\Infrastructure\Legacy\LegacyBoostPartitionWriter;
use Kadupul\Platform\Contract\LegacyWorkerRunner;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

const RUN = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
const ARCHIVES = ['poller_output_boost_arch_10', 'poller_output_boost_arch_20'];

dataset('outcomes', function (): iterable {
    yield 'ok' => [true, ['status' => 'ok', 'rows' => 7], true, 7, ''];
    yield 'zero rows' => [true, ['status' => 'ok', 'rows' => 0], true, 0, ''];
    yield 'stale' => [false, ['status' => 'stale'], true, 0, 'stale'];
    yield 'failed' => [false, ['status' => 'failed'], false, 0, 'failed'];
    yield 'no marker' => [false, [], false, 0, 'failed'];
    yield 'ok without rows' => [true, ['status' => 'ok'], false, 0, 'failed'];
    yield 'negative rows' => [true, ['status' => 'ok', 'rows' => -1], false, 0, 'failed'];
    yield 'string rows' => [true, ['status' => 'ok', 'rows' => '7'], false, 0, 'failed'];
    yield 'ok marker, bad exit' => [false, ['status' => 'ok', 'rows' => 7], false, 0, 'failed'];
});

test('worker result is mapped', function (bool $workerOk, array $result, bool $ok, int $rows, string $detail): void {
    $worker = $this->createMock(LegacyWorkerRunner::class);
    $worker->expects($this->once())->method('run')
        ->with('legacy-boost-partition.php', 'BOOST_PARTITION', [
            'run' => RUN,
            'partition' => 3,
            'archives' => ARCHIVES,
            'total_rows' => 70,
            'data_sources' => 7,
        ], 12.5)
        ->willReturn(['output' => '', 'errors' => '', 'ok' => $workerOk, 'result' => $result]);

    $outcome = (new LegacyBoostPartitionWriter($worker))->flush(RUN, 3, new BoostArchiveSet(ARCHIVES), 70, 7, 12.5);

    expect([$outcome->ok, $outcome->rows, $outcome->detail])->toBe([$ok, $rows, $detail]);
})->with('outcomes');

test('timeout is a failure', function (): void {
    $worker = $this->createStub(LegacyWorkerRunner::class);
    $worker->method('run')->willThrowException(new ProcessTimedOutException(new Process(['true']), ProcessTimedOutException::TYPE_GENERAL));

    $outcome = (new LegacyBoostPartitionWriter($worker))->flush(RUN, 1, new BoostArchiveSet(ARCHIVES), 70, 7, 1.0);

    expect($outcome->ok)->toBeFalse()
        ->and($outcome->detail)->toBe('timeout');
});
