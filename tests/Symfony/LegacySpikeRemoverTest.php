<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\LegacySpikeRemover;

use Kadupul\Graphing\Application\Port\SpikeRemovalDenied;
use Kadupul\Graphing\Application\Port\SpikeRemovalNotStarted;
use Kadupul\Graphing\Domain\SpikeRemovalRequest;
use Kadupul\Graphing\Infrastructure\Legacy\LegacySpikeRemover;
use Kadupul\Platform\Contract\LegacyWorkerNotStarted;
use Kadupul\Platform\Contract\LegacyWorkerRunner;

beforeEach(function (): void {
    $this->runs = [];
});

test('the request is handed to the worker with a bounded run', function (): void {
    $remover = remover(['ok' => true, 'result' => ['status' => 'ok', 'results' => '<p>NOTE</p>']]);
    $request = new SpikeRemovalRequest(5, 'fill', true, 'last', '1700000000', '1700003600');

    expect($remover->remove(42, $request))->toBe('<p>NOTE</p>')
        ->and($this->runs)->toBe([['legacy-spike-removal.php', LegacySpikeRemover::MARKER, [
            'actor' => 42, 'graph' => 5, 'method' => 'fill', 'dryrun' => true,
            'avgnan' => 'last', 'outlier_start' => '1700000000', 'outlier_end' => '1700003600',
        ], 3600.0]]);
});

test('outcomes keep their meaning', function (): void {
    $request = new SpikeRemovalRequest(5, '', false, '', '', '');
    expect(fn() => remover(['ok' => false, 'result' => ['status' => 'denied', 'results' => '']])->remove(42, $request))->toThrow(SpikeRemovalDenied::class, message: 'A denial must be reported as a denial.');
    foreach ([['ok' => false, 'result' => ['status' => 'failed', 'results' => '']], ['ok' => true, 'result' => []], ['ok' => false, 'result' => []]] as $run) {
        try {
            remover($run)->remove(42, $request);
            $this->fail('An unconfirmed run must not be reported as done.');
        } catch (SpikeRemovalDenied | SpikeRemovalNotStarted) {
            $this->fail('An unconfirmed run is neither a denial nor a run that never started.');
        } catch (\RuntimeException $error) {
            expect($error->getMessage())->toBe('Spike removal outcome is unknown.');
        }
    }
    $this->expectException(SpikeRemovalNotStarted::class);
    remover(new LegacyWorkerNotStarted('The configured PHP interpreter is unavailable.'))->remove(42, $request);
});

/** @param array<string, mixed>|\Throwable $outcome */
function remover(array|\Throwable $outcome): LegacySpikeRemover
{
    $worker = test()->createMock(LegacyWorkerRunner::class);
    $worker->method('run')->willReturnCallback(function (string $script, string $marker, array $command, ?float $timeout) use ($outcome): array {
        test()->runs = [...test()->runs, [$script, $marker, $command, $timeout]];
        if ($outcome instanceof \Throwable) {
            throw $outcome;
        }
        return $outcome + ['output' => '', 'errors' => ''];
    });

    return new LegacySpikeRemover($worker);
}
