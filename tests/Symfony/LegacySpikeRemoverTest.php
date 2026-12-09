<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Graphing\Application\Port\SpikeRemovalDenied;
use Kadupul\Graphing\Application\Port\SpikeRemovalNotStarted;
use Kadupul\Graphing\Domain\SpikeRemovalRequest;
use Kadupul\Graphing\Infrastructure\Legacy\LegacySpikeRemover;
use Kadupul\Platform\Contract\LegacyWorkerNotStarted;
use Kadupul\Platform\Contract\LegacyWorkerRunner;
use PHPUnit\Framework\TestCase;

final class LegacySpikeRemoverTest extends TestCase
{
    /** @var list<array{string, string, array<string, mixed>, ?float}> */
    private array $runs = [];

    public function testTheRequestIsHandedToTheWorkerWithABoundedRun(): void
    {
        $remover = $this->remover(['ok' => true, 'result' => ['status' => 'ok', 'results' => '<p>NOTE</p>']]);
        $request = new SpikeRemovalRequest(5, 'fill', true, 'last', '1700000000', '1700003600');

        self::assertSame('<p>NOTE</p>', $remover->remove(42, $request));
        self::assertSame([['legacy-spike-removal.php', LegacySpikeRemover::MARKER, [
            'actor' => 42, 'graph' => 5, 'method' => 'fill', 'dryrun' => true,
            'avgnan' => 'last', 'outlier_start' => '1700000000', 'outlier_end' => '1700003600',
        ], 3600.0]], $this->runs);
    }

    public function testOutcomesKeepTheirMeaning(): void
    {
        $request = new SpikeRemovalRequest(5, '', false, '', '', '');
        try {
            $this->remover(['ok' => false, 'result' => ['status' => 'denied', 'results' => '']])->remove(42, $request);
            self::fail('A denial must be reported as a denial.');
        } catch (SpikeRemovalDenied) {
        }
        foreach ([['ok' => false, 'result' => ['status' => 'failed', 'results' => '']], ['ok' => true, 'result' => []], ['ok' => false, 'result' => []]] as $run) {
            try {
                $this->remover($run)->remove(42, $request);
                self::fail('An unconfirmed run must not be reported as done.');
            } catch (SpikeRemovalDenied | SpikeRemovalNotStarted) {
                self::fail('An unconfirmed run is neither a denial nor a run that never started.');
            } catch (\RuntimeException $error) {
                self::assertSame('Spike removal outcome is unknown.', $error->getMessage());
            }
        }
        $this->expectException(SpikeRemovalNotStarted::class);
        $this->remover(new LegacyWorkerNotStarted('The configured PHP interpreter is unavailable.'))->remove(42, $request);
    }

    /** @param array<string, mixed>|\Throwable $outcome */
    private function remover(array|\Throwable $outcome): LegacySpikeRemover
    {
        $worker = $this->createMock(LegacyWorkerRunner::class);
        $worker->method('run')->willReturnCallback(function (string $script, string $marker, array $command, ?float $timeout) use ($outcome): array {
            $this->runs[] = [$script, $marker, $command, $timeout];
            if ($outcome instanceof \Throwable) {
                throw $outcome;
            }
            return $outcome + ['output' => '', 'errors' => ''];
        });

        return new LegacySpikeRemover($worker);
    }
}
