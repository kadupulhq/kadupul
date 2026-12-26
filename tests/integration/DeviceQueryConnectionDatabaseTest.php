<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Integration\DeviceQueryConnectionDatabase;

use Symfony\Component\Process\Process;

test('legacy refresh failure remains non throwing with the strict flag absent or false', function (): void {
    if (!getenv('KADUPUL_TEST_MYSQL_DSN')) {
        $this->markTestSkipped('KADUPUL_TEST_MYSQL_DSN is required for database contracts');
    }
    foreach (['add', 'change'] as $operation) {
        foreach (['absent', 'false-flag'] as $flag) {
            $process = new Process([PHP_BINARY, __DIR__ . '/../Fixtures/query-association-connection-native.php', $operation, 'local', 'commit', 'failed-refresh', $flag], dirname(__DIR__, 2));
            $process->mustRun();
            expect($process->getErrorOutput())->toBe('');
            $result = json_decode($process->getOutput(), true, 32, JSON_THROW_ON_ERROR);
            expect($result['reindexes'])->toBe([[7, 9]])
                ->and($result['rows'][0]['mapping'])->toBe(2);
        }
    }
});

test('legacy query apis reuse the worker connection and preserve its transaction', function (): void {
    if (!getenv('KADUPUL_TEST_MYSQL_DSN')) {
        $this->markTestSkipped('KADUPUL_TEST_MYSQL_DSN is required for database contracts');
    }
    foreach (['add', 'change', 'remove'] as $operation) {
        foreach (['local', 'remote'] as $location) {
            foreach (['commit', 'rollback'] as $outcome) {
                $process = new Process([PHP_BINARY, __DIR__ . '/../Fixtures/query-association-connection-native.php', $operation, $location, $outcome], dirname(__DIR__, 2));
                $process->mustRun();
                expect($process->getErrorOutput())->toBe('');
                $result = json_decode($process->getOutput(), true, 32, JSON_THROW_ON_ERROR);
                expect($result['same_connection'])->toBeTrue()
                    ->and($result['transactions'])->toBe([true, true])
                    ->and($result['connections'])->toBe($result['expected_connections'])
                    ->and($result['reindexes'])->toBe($operation === 'remove' ? [] : [[7, 9]]);
                foreach ($result['rows'] as $index => $row) {
                    $changed = $outcome === 'commit' && ($index === 0 || $location === 'remote');
                    expect($row['mapping'])->toBe($changed ? ($operation === 'remove' ? false : 2) : 1)
                        ->and($row['cache'])->toBe($changed && $operation === 'remove' ? 0 : 1)
                        ->and($row['reindex'])->toBe($changed && $operation !== 'add' ? 0 : 1)
                        ->and($row['unrelated'])->toBe(3);
                }
            }
        }
    }
});
