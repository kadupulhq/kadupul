<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\LegacyDataQueryAssociator;

use Kadupul\Graphing\Domain\ReindexMethod;
use Kadupul\Graphing\Infrastructure\Legacy\LegacyDataQueryAssociator;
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

test('it sends the worker the ids and the method as typed', function (): void {
    $commands = [];
    $associator = new LegacyDataQueryAssociator(runner(['status' => 'ok'], $commands));
    $associator->associate(OperatorDatabase::Main, 7, 3, ReindexMethod::parse('uptime') ?? throw new \LogicException('parses'));
    $associator->associate(OperatorDatabase::Local, 8, 4, ReindexMethod::parse('1.5') ?? throw new \LogicException('parses'));

    // No timeout: the original ran the query to its end.
    expect([$commands[0]['script'], $commands[0]['marker'], $commands[0]['timeout'], $commands[0]['database'], $commands[0]['host_id'], $commands[0]['data_query_id'], $commands[0]['reindex_method']])->toBe(['legacy-data-query-associate.php', 'KADUPUL_DATA_QUERY_ASSOCIATE_RESULT', null, 'main', 7, 3, 1])
        ->and([$commands[1]['database'], $commands[1]['host_id'], $commands[1]['data_query_id'], $commands[1]['reindex_method']])->toBe(['local', 8, 4, '1.5']);
});

dataset('failures', function (): iterable {
    yield 'the worker failed' => [['status' => 'failed'], false];
    yield 'the worker reported a failed query run' => [['status' => 'failed'], true];
    yield 'no status' => [[], true];
    yield 'a status that is not ok' => [['status' => true], true];
});

test('an outcome that is not ok is an error', function (array $answer, bool $ok): void {
    $commands = [];
    $associator = new LegacyDataQueryAssociator(runner($answer, $commands, $ok));

    $this->expectExceptionObject(new \RuntimeException('The data query could not be associated.'));
    $associator->associate(OperatorDatabase::Local, 7, 3, ReindexMethod::parse('1') ?? throw new \LogicException('parses'));
})->with('failures');
