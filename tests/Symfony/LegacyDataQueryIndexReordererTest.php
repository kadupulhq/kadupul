<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\LegacyDataQueryIndexReorderer;

use Kadupul\Graphing\Application\Port\DataQueryIndexItem;
use Kadupul\Graphing\Infrastructure\Legacy\LegacyDataQueryIndexReorderer;
use Kadupul\IdentityAccess\Contract\OperatorDatabase;
use Kadupul\Platform\Contract\LegacyWorkerRunner;

/** @return list<DataQueryIndexItem> */
function items(int $count, string $index = '3'): array
{
    return array_map(static fn(int $id): DataQueryIndexItem => new DataQueryIndexItem(7, 11, $index, $id, '4'), range(1, $count));
}

/**
 * @param \Closure(array<string, mixed>): array<string, mixed> $answer the marker JSON for a worker command
 * @param list<array<string, mixed>> $commands
 */
function runner(\Closure $answer, array &$commands, bool $ok = true): LegacyWorkerRunner
{
    return new class ($answer, $commands, $ok) implements LegacyWorkerRunner {
        /** @param list<array<string, mixed>> $commands */
        public function __construct(private readonly \Closure $answer, private array &$commands, private readonly bool $ok) {}

        #[\Override]
        public function run(string $script, string $marker, array $command, ?float $timeout, ?\Closure $progress = null): array
        {
            $this->commands[] = ['script' => $script, 'marker' => $marker, 'timeout' => $timeout, ...$command];

            return ['output' => '', 'errors' => '', 'ok' => $this->ok, 'result' => ($this->answer)($command)];
        }
    };
}

test('it sends each worker a limited payload and joins the results', function (): void {
    $commands = [];
    $reorderer = new LegacyDataQueryIndexReorderer(runner(
        static fn(array $command): array => ['status' => 'ok', 'unresolved' => false, 'index_on' => array_map(static fn(array $item): string => 'f' . $item[3], $command['items'])],
        $commands,
    ));
    // An index near the 255 character column limit keeps each item near 290 bytes.
    $result = $reorderer->reorder(OperatorDatabase::Main, items(150, str_repeat('x', 250)));

    expect(count($commands))->toBeGreaterThan(1);
    foreach ($commands as $command) {
        expect(strlen(json_encode($command['items'], JSON_THROW_ON_ERROR)))->toBeLessThanOrEqual(19000)
            ->and([$command['script'], $command['marker'], $command['timeout'], $command['database']])->toBe(['legacy-data-query-reorder.php', LegacyDataQueryIndexReorderer::MARKER, null, 'main']);
    }
    expect($result->indexOn)->toBe(array_map(static fn(int $id): string => 'f' . $id, range(1, 150)))
        ->and($result->unresolved)->toBeFalse();
});

test('it stops at the first unresolved item without starting another worker', function (): void {
    $commands = [];
    $reorderer = new LegacyDataQueryIndexReorderer(runner(
        static fn(array $command): array => ['status' => 'ok', 'unresolved' => true, 'index_on' => ['a']],
        $commands,
    ));
    $result = $reorderer->reorder(OperatorDatabase::Local, items(150, str_repeat('x', 250)));

    expect($commands)->toHaveCount(1)
        ->and([$result->indexOn, $result->unresolved])->toBe([['a'], true]);
});

dataset('unknown', function (): iterable {
    yield 'the worker failed' => [['status' => 'failed', 'unresolved' => false, 'index_on' => []], false];
    yield 'no list' => [['status' => 'ok', 'unresolved' => false], true];
    yield 'a short run that is not marked unresolved' => [['status' => 'ok', 'unresolved' => false, 'index_on' => ['a']], true];
    yield 'more fields than items' => [['status' => 'ok', 'unresolved' => false, 'index_on' => ['a', 'b', 'c']], true];
    yield 'a field that is not text' => [['status' => 'ok', 'unresolved' => false, 'index_on' => [0, 1]], true];
    yield 'an unresolved flag that is not boolean' => [['status' => 'ok', 'unresolved' => 'yes', 'index_on' => ['a', 'b']], true];
});

test('an outcome it cannot trust is an error', function (array $answer, bool $ok): void {
    $commands = [];
    $reorderer = new LegacyDataQueryIndexReorderer(runner(static fn(): array => $answer, $commands, $ok));

    $this->expectExceptionObject(new \RuntimeException('Data query reorder outcome is unknown.'));
    $reorderer->reorder(OperatorDatabase::Local, items(2));
})->with('unknown');
