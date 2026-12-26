<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\LegacyAggregateSaveRefusal;

test('an aggregate whose items cannot be stored is neither generated nor reported as created', function (): void {
    $fixture = dirname(__DIR__) . '/Fixtures/aggregate-caller-save-refusal.php';
    $process = proc_open(
        [PHP_BINARY, '-d', 'auto_prepend_file=', $fixture],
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
    $trace = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
    expect($trace['items'])->toHaveCount(1)
        ->and($trace['items'][0]['table'])->toBe('aggregate_graphs_graph_item')
        ->and($trace['items'][0]['items'])->not->toBeEmpty()
        ->and($trace['items'][0]['items'][0]['graph_templates_item_id'])->toBe(7)
        ->and($trace['graph_creation_arguments'])->toBe([[0, '1', 'Aggregate', 0]])
        ->and($trace['generation'])->toBe(0)
        ->and($trace['mutation_results'])->toBe([false])
        ->and($trace['result'])->toBeFalse();
    expect($trace['local_graph_id'])->toBe(0);
});
