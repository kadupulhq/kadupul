<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\AggregateCacheCursor;

dataset('cases', function (): iterable {
    foreach (['false','throw','late-state'] as $failure) {
        foreach (['owned','caller'] as $ownership) yield $failure . '-' . $ownership => [$failure,$ownership];
    }
});

test('real writes are rolled back when cursor close cannot be confirmed', function (string $failure, string $ownership): void {
    $process = proc_open(
        [PHP_BINARY,'-d','auto_prepend_file=',dirname(__DIR__) . '/Fixtures/aggregate-cache-cursor.php',$failure,$ownership],
        [1 => ['pipe','w'],2 => ['pipe','w']],
        $pipes
    );
    expect($process)->toBeResource();
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    expect(proc_close($process))->toBe(0, $error)
        ->and($error)->toBe('');
    $result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
    expect($result['saved'])->toBeFalse()
        ->and($result['rows_preserved'])->toBeTrue()
        ->and($result['independent_preserved'])->toBeTrue()
        ->and($result['caller_owned'])->toBeTrue();
    if ($ownership === 'caller') expect($result['prior_work'])->toBe('kept');
})->with('cases');
