<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\LegacyRejectedSampleReplayer;

use Kadupul\Graphing\Application\Port\RejectedSampleReplayResult;
use Kadupul\Graphing\Infrastructure\Legacy\LegacyRejectedSampleReplayer;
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

test('it sends the worker the scope with no timeout and returns the count', function (): void {
    $calls = [];
    $replayer = new LegacyRejectedSampleReplayer(runner(['status' => 'ok', 'samples' => 5, 'reason' => ''], $calls));

    $one = $replayer->replay(7, false);
    $all = $replayer->replay(null, true);

    expect($one->succeeded())->toBeTrue()
        ->and($one->samples)->toBe(5)
        ->and($all->samples)->toBe(5);
    // No timeout: the move is one transaction and the original ran it to the end.
    expect([$calls[0]['script'], $calls[0]['marker'], $calls[0]['timeout'], $calls[0]['command']])->toBe(['legacy-rejected-samples-replay.php', 'KADUPUL_REJECTED_SAMPLES_REPLAY_RESULT', null, ['local_data_id' => 7, 'dry_run' => false]])
        ->and($calls[1]['command'])->toBe(['local_data_id' => null, 'dry_run' => true]);
});

test('what the worker prints is relayed by stream', function (): void {
    $calls = [];
    $seen = [];
    $replayer = new LegacyRejectedSampleReplayer(runner(['status' => 'ok', 'samples' => 1, 'reason' => ''], $calls, true, [[Process::OUT, "text\n"], [Process::ERR, 'oops']]));
    $replayer->replay(null, false, static function (string $stream, string $text) use (&$seen): void {
        $seen[] = [$stream, $text];
    });

    expect($calls[0]['progress'])->toBeTrue()
        ->and($seen)->toBe([['out', "text\n"], ['err', 'oops']]);
});

dataset('endings', function (): iterable {
    yield 'an online remote collector' => [['status' => 'remote_collector', 'samples' => 0, 'reason' => ''], false, RejectedSampleReplayResult::REMOTE_COLLECTOR, ''];
    yield 'a volatile queue' => [['status' => 'unsafe_queue', 'samples' => 0, 'reason' => 'Use InnoDB.'], false, RejectedSampleReplayResult::UNSAFE_QUEUE, 'Use InnoDB.'];
    yield 'a failed move' => [['status' => 'failed', 'samples' => 0, 'reason' => ''], false, RejectedSampleReplayResult::FAILED, ''];
    yield 'ok in the marker but the worker exited badly' => [['status' => 'ok', 'samples' => 4, 'reason' => ''], false, RejectedSampleReplayResult::FAILED, ''];
    yield 'a refusal the worker exited cleanly on' => [['status' => 'remote_collector', 'samples' => 0, 'reason' => ''], true, RejectedSampleReplayResult::FAILED, ''];
    yield 'a reason on a status that has none' => [['status' => 'failed', 'samples' => 0, 'reason' => 'noise'], false, RejectedSampleReplayResult::FAILED, ''];
});

test('a refusal is a status and never a success', function (array $answer, bool $ok, string $status, string $reason): void {
    $calls = [];
    $result = (new LegacyRejectedSampleReplayer(runner($answer, $calls, $ok)))->replay(null, false);

    expect($result->succeeded())->toBeFalse()
        ->and([$result->status, $result->samples, $result->reason])->toBe([$status, 0, $reason]);
})->with('endings');

dataset('unknown', function (): iterable {
    yield 'no marker' => [[]];
    yield 'no status' => [['samples' => 1, 'reason' => '']];
    yield 'a status nobody defined' => [['status' => 'done', 'samples' => 1, 'reason' => '']];
    yield 'a status that is not text' => [['status' => 1, 'samples' => 1, 'reason' => '']];
    yield 'no count' => [['status' => 'ok', 'reason' => '']];
    yield 'a count that is text' => [['status' => 'ok', 'samples' => '3', 'reason' => '']];
    yield 'a negative count' => [['status' => 'ok', 'samples' => -1, 'reason' => '']];
    yield 'no reason' => [['status' => 'ok', 'samples' => 1]];
    yield 'a reason that is not text' => [['status' => 'ok', 'samples' => 1, 'reason' => 1]];
});

test('an answer it cannot read is an unknown outcome', function (array $answer): void {
    $calls = [];

    $this->expectExceptionObject(new \RuntimeException('The rejected sample replay outcome is unknown.'));
    (new LegacyRejectedSampleReplayer(runner($answer, $calls)))->replay(null, false);
})->with('unknown');
