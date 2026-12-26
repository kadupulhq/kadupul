<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DeviceCollectorTransferFailure;

use Symfony\Component\Process\Process;

test('explicit transfer failure stops before graph replication', function (): void {
    $process = new Process([PHP_BINARY, dirname(__DIR__) . '/Fixtures/collector-transfer-failure-native.php', 'single']);
    $process->mustRun();
    expect($process->getErrorOutput())->toBe('');
    $result = json_decode($process->getOutput(), true, 16, JSON_THROW_ON_ERROR);
    expect($result['error'])->toBe('Collector replication failed')
        ->and($result['calls'])->toBe([[7, 3]])
        ->and($result['primary_queries'])->toHaveCount(1)
        ->and($result['remote_queries'])->toHaveCount(1);
    foreach ([$result['primary_queries'][0], $result['remote_queries'][0]] as $query) {
        expect($query)->toStartWith('DELETE FROM poller_command');
    }
    expect($result['transaction_active'])->toBeTrue();
});
