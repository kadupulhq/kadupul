<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\AggregateItemTransaction;

dataset('failures', function (): iterable {
    yield ['prepare'];
    yield ['delete'];
    yield ['later-insert'];
    yield ['caller-failure'];
    yield ['mixed-owners'];
    foreach (['sql', 'array', 'boolean', 'null', 'zero', 'negative', 'overflow', 'structured'] as $case) {
        yield ['invalid-' . $case];
    }
});

function runFixture(string $case): array
{
    $process = proc_open(
        [PHP_BINARY, '-d', 'auto_prepend_file=', dirname(__DIR__) . '/Fixtures/aggregate-items-transaction.php', $case],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes
    );
    expect($process)->toBeResource();
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    expect(proc_close($process))->toBe(0, $error)
        ->and($error)->toBe('');
    return json_decode($output, true, 512, JSON_THROW_ON_ERROR);
}

test('real failure preserves cache and error handler', function (string $case): void {
    $result = runFixture($case);
    expect($result['reached'])->toBeTrue('The real PDO failure or validation boundary must be reached.')
        ->and($result['saved'])->toBeFalse()
        ->and($result['handler_preserved'])->toBeTrue();
    if ($case !== 'prepare') {
        expect($result['rows'])->toBe($result['before']);
    }
    expect($result['transaction'])->toBe($case === 'caller-failure');
    if ($case === 'caller-failure') {
        expect($result['caller_work'])->toBe('preserve')
            ->and($result['after_caller_rollback'])->toBe($result['before']);
    }
})->with('failures');

test('success respects caller commit boundary', function (): void {
    $result = runFixture('caller-success');
    expect($result['saved'])->toBeTrue()
        ->and($result['transaction'])->toBeTrue()
        ->and($result['caller_work'])->toBe('preserve')
        ->and(array_column($result['rows'], 'graph_templates_item_id'))->toBe([11, 12, 200])
        ->and($result['after_caller_rollback'])->toBe($result['before'])
        ->and($result['handler_preserved'])->toBeTrue();
});

test('large replacement uses bounded prepared batches', function (): void {
    $result = runFixture('large');
    expect($result['saved'])->toBeTrue()
        ->and($result['row_count'])->toBe(7001)
        ->and($result['max_parameters'])->toBe(10000)
        ->and($result['prepared_queries'])->toBe(8)
        ->and($result['transaction'])->toBeFalse();
});
