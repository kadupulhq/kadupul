<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DiscoveryContinuation;

use Symfony\Component\Process\Process;

test('production discovery processes the next device after automation returns false', function (): void {
    foreach (['failed-first-device', 'success'] as $mode) {
        $process = new Process([PHP_BINARY, __DIR__ . '/../Fixtures/discovery-continuation-native.php', $mode]);
        $process->mustRun();
        expect($process->getErrorOutput())->toBe('');
        $result = json_decode($process->getOutput(), true, 32, JSON_THROW_ON_ERROR);
        expect($result['result'])->toBeTrue()
            ->and($result['finished'])->toBeTrue()
            ->and($result['templates'])->toBe([[7, 5], [8, 5]])
            ->and($result['trees'])->toBe($mode === 'success' ? [7, 8] : [8])
            ->and($result['hosts'])->toBe([7, 8])
            ->and($result['graphs'])->toBe($mode === 'success' ? [7, 8] : [8])
            ->and($result['done'])->toBe([1, 1]);
    }
});
