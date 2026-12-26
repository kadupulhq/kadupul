<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-2.0-or-later

namespace Kadupul\Tests\NativeSessionPersistence;

use Kadupul\Tests\NativeSessionChildCoverage;
use Kadupul\Tests\NativeSessionCoverageRegistration;
use Symfony\Component\Process\Process;

require_once __DIR__ . '/NativeSessionChildCoverage.php';

dataset('fixtures', function (): iterable {
    yield 'lifecycle and actual facade' => ['session-store-native.php', 64];
    yield 'transaction failures and storage guards' => ['session-store-fault-native.php', 73];
    yield 'bounded SQL and native cache capacity' => ['session-store-budget-native.php', 10];
    yield 'concurrent table metadata and GC rollback' => ['session-store-metadata-lock-native.php', 17];
    yield 'registered native engine callbacks' => ['session-engine-native.php', 33];
});

test('real database persistence', function (string $fixture, int $checks): void {
    if (getenv('KADUPUL_TEST_MYSQL_DSN') === false) {
        $this->markTestSkipped('Set KADUPUL_TEST_MYSQL_DSN for isolated real-schema tests.');
    }
    $coverage = NativeSessionChildCoverage::start('persistence:' . $fixture, $fixture);
    try {
        $process = new Process([PHP_BINARY, ...($coverage?->arguments() ?? []), dirname(__DIR__) . '/Fixtures/' . $fixture, dirname(__DIR__, 2)], env: $coverage?->environment(), timeout: 60);
        $process->mustRun();
        expect($process->getErrorOutput())->toBe('');
        $result = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        expect($result)->toBeArray()
            ->and($result['checks'] ?? null)->toBe($checks);
        $coverage?->finish();
        if ($coverage !== null && $fixture === 'session-engine-native.php') {
            NativeSessionCoverageRegistration::requireMeasured(\PHPUnit\Runner\CodeCoverage::instance()->codeCoverage()->getData()->lineCoverage(), dirname(__DIR__, 2));
        }
    } finally {
        $coverage?->cleanup();
    }
})->with('fixtures');
