<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\LegacyDataSourceCreator;

use Kadupul\Graphing\Infrastructure\Legacy\LegacyDataSourceCreator;
use Kadupul\IdentityAccess\Contract\OperatorDatabase;
use Kadupul\Platform\Contract\LegacyWorkerRunner;

/**
 * @param array<string, mixed> $answer
 * @param list<array<string, mixed>> $commands
 */
function runner(array $answer, array &$commands, bool $ok = true): LegacyWorkerRunner
{
    return new class ($answer, $commands, $ok) implements LegacyWorkerRunner {
        /**
         * @param array<string, mixed> $answer
         * @param list<array<string, mixed>> $commands
         */
        public function __construct(private readonly array $answer, private array &$commands, private readonly bool $ok) {}

        #[\Override]
        public function run(string $script, string $marker, array $command, ?float $timeout, ?\Closure $progress = null): array
        {
            $this->commands[] = ['script' => $script, 'marker' => $marker, 'timeout' => $timeout, ...$command];

            return ['output' => '', 'errors' => '', 'ok' => $this->ok, 'result' => $this->answer];
        }
    };
}

test('it sends the worker the ids and returns the new id', function (): void {
    $commands = [];
    $creator = new LegacyDataSourceCreator(runner(['status' => 'ok', 'id' => 41], $commands));

    expect($creator->create(OperatorDatabase::Main, 7, 3, true))->toBe(41)
        ->and($creator->create(OperatorDatabase::Local, 0, 0, false))->toBe(41);
    // No timeout: stopping the template application half way would leave a half-built data source.
    expect([$commands[0]['script'], $commands[0]['marker'], $commands[0]['timeout'], $commands[0]['database'], $commands[0]['host_id'], $commands[0]['data_template_id'], $commands[0]['push_out']])->toBe(['legacy-data-source-add.php', 'KADUPUL_DATA_SOURCE_ADD_RESULT', null, 'main', 7, 3, true])
        ->and([$commands[1]['database'], $commands[1]['host_id'], $commands[1]['data_template_id'], $commands[1]['push_out']])->toBe(['local', 0, 0, false]);
});

dataset('failures', function (): iterable {
    yield 'the worker failed' => [['status' => 'failed', 'id' => 0], false];
    yield 'the worker reported a failure' => [['status' => 'failed', 'id' => 41], true];
    yield 'no status' => [['id' => 41], true];
    yield 'no id' => [['status' => 'ok'], true];
    yield 'an id of zero' => [['status' => 'ok', 'id' => 0], true];
    yield 'an id that is text' => [['status' => 'ok', 'id' => '41'], true];
});

test('an outcome that is not ok with an id is an error', function (array $answer, bool $ok): void {
    $commands = [];
    $creator = new LegacyDataSourceCreator(runner($answer, $commands, $ok));

    $this->expectExceptionObject(new \RuntimeException('The data source could not be added.'));
    $creator->create(OperatorDatabase::Local, 7, 3, true);
})->with('failures');
