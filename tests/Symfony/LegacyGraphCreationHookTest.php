<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\LegacyGraphCreationHook;

use Symfony\Component\Process\Process;

test('production graph creator preserves legacy and strict worker contracts', function (string $mode, string $outcome): void {
    $process = new Process([PHP_BINARY, __DIR__ . '/../Fixtures/automation-graph-hook-native.php', $mode, $outcome], dirname(__DIR__, 2));
    $process->mustRun();
    expect($process->getErrorOutput())->toBe('');
    $result = json_decode($process->getOutput(), true, 32, JSON_THROW_ON_ERROR);
    $failure = in_array($outcome, ['failure', 'exception'], true);
    $rolledBack = $mode === 'strict' && $failure;
    expect($result['error'])->toBe($rolledBack ? ($outcome === 'exception' ? 'Tree node save failed' : 'Graph tree automation failed') : null)
        ->and($result['graphs'])->toBe($rolledBack ? 0 : 2)
        ->and($result['data'])->toBe($rolledBack ? 0 : 2)
        ->and($result['links'])->toBe($rolledBack ? 0 : 2)
        ->and($result['tree'])->toBe($outcome === 'success' ? 2 : 0)
        ->and($result['plugins'])->toHaveCount($rolledBack ? 0 : 2)
        ->and($result['errors'])->toHaveCount($mode !== 'strict' && $failure ? 2 : 0)
        ->and($result['transaction'])->toBeFalse();
    if (!$rolledBack) {
        expect(array_column($result['results'], 'local_graph_id'))->toBe([1, 2])
            ->and(array_column(array_column($result['plugins'], 'data'), 'id'))->toBe([1, 2])
            ->and(array_column(array_column($result['plugins'], 'data'), 'host_id'))->toBe([7, 7]);
    }
})->with('outcomes');

dataset('outcomes', function (): iterable {
    foreach (['legacy', 'legacy-false-flag', 'strict'] as $mode) {
        foreach (['success', 'failure', 'exception', 'disabled'] as $outcome) {
            yield $mode . ' ' . $outcome => [$mode, $outcome];
        }
    }
});
