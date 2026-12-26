<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\LegacyPollerOutputDrain;

use Kadupul\Graphing\Application\Port\PollerOutputDrainResult;
use Kadupul\Graphing\Infrastructure\Legacy\LegacyPollerOutputDrain;
use Kadupul\Platform\Contract\LegacyWorkerRunner;
use Symfony\Component\Process\Process;

/**
 * @param array<string, mixed> $answer
 * @param list<array<string, mixed>> $calls
 * @param list<array{string, string}> $printed what the worker printed, by Process stream
 */
function runner(array $answer, array &$calls, bool $ok = true, array $printed = []): LegacyWorkerRunner
{
    return new class ($answer, $calls, $ok, $printed) implements LegacyWorkerRunner {
        /**
         * @param array<string, mixed> $answer
         * @param list<array<string, mixed>> $calls
         * @param list<array{string, string}> $printed
         */
        public function __construct(private readonly array $answer, private array &$calls, private readonly bool $ok, private readonly array $printed) {}

        #[\Override]
        public function run(string $script, string $marker, array $command, ?float $timeout, ?\Closure $progress = null): array
        {
            $this->calls[] = ['script' => $script, 'marker' => $marker, 'timeout' => $timeout, 'command' => $command, 'progress' => $progress !== null];
            foreach ($this->printed as [$type, $text]) {
                if ($progress !== null) {
                    $progress($type, $text);
                }
            }

            return ['output' => '', 'errors' => '', 'ok' => $this->ok, 'result' => $this->answer];
        }
    };
}

test('it asks the worker for one pass with no timeout and returns the updates', function (): void {
    $calls = [];
    $result = (new LegacyPollerOutputDrain(runner(['status' => 'ok', 'updates' => 6], $calls)))->drain();

    expect($result->succeeded())->toBeTrue()
        ->and($result->updates)->toBe(6);
    // No timeout: the original ran until the queue was empty.
    expect($calls)->toBe([['script' => 'legacy-poller-output-empty.php', 'marker' => 'KADUPUL_POLLER_OUTPUT_EMPTY_RESULT', 'timeout' => null, 'command' => [], 'progress' => false]]);
});

test('what the worker prints is relayed by stream', function (): void {
    $calls = [];
    $seen = [];
    $drain = new LegacyPollerOutputDrain(runner(['status' => 'ok', 'updates' => 1], $calls, true, [[Process::OUT, "OK u:0.01\n"], [Process::ERR, 'oops']]));
    $drain->drain(static function (string $stream, string $text) use (&$seen): void {
        $seen[] = [$stream, $text];
    });

    expect($calls[0]['progress'])->toBeTrue()
        ->and($seen)->toBe([['out', "OK u:0.01\n"], ['err', 'oops']]);
});

dataset('endings', function (): iterable {
    yield 'rrdtool could not start' => [['status' => 'rrd_unavailable', 'updates' => 0], false, PollerOutputDrainResult::RRD_UNAVAILABLE];
    yield 'the queue could not be counted' => [['status' => 'count_unavailable', 'updates' => 0], false, PollerOutputDrainResult::COUNT_UNAVAILABLE];
    yield 'no progress' => [['status' => 'no_progress', 'updates' => 0], false, PollerOutputDrainResult::NO_PROGRESS];
    yield 'the worker said failed' => [['status' => 'failed', 'updates' => 0], false, PollerOutputDrainResult::FAILED];
    yield 'ok in the marker but the worker exited badly' => [['status' => 'ok', 'updates' => 4], false, PollerOutputDrainResult::FAILED];
    yield 'a refusal the worker exited cleanly on' => [['status' => 'no_progress', 'updates' => 0], true, PollerOutputDrainResult::FAILED];
});

test('a refusal is a status and never a success', function (array $answer, bool $ok, string $status): void {
    $calls = [];
    $result = (new LegacyPollerOutputDrain(runner($answer, $calls, $ok)))->drain();

    expect($result->succeeded())->toBeFalse()
        ->and([$result->status, $result->updates])->toBe([$status, 0]);
})->with('endings');

dataset('unknown', function (): iterable {
    yield 'no marker' => [[]];
    yield 'no status' => [['updates' => 1]];
    yield 'a status nobody defined' => [['status' => 'done', 'updates' => 1]];
    yield 'a status that is not text' => [['status' => 1, 'updates' => 1]];
    yield 'no updates' => [['status' => 'ok']];
    yield 'updates that are text' => [['status' => 'ok', 'updates' => '3']];
    yield 'negative updates' => [['status' => 'ok', 'updates' => -1]];
});

test('an answer it cannot read is an unknown outcome', function (array $answer): void {
    $calls = [];

    $this->expectExceptionObject(new \RuntimeException('The poller output outcome is unknown.'));
    (new LegacyPollerOutputDrain(runner($answer, $calls)))->drain();
})->with('unknown');
