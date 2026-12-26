<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-2.0-or-later

namespace Kadupul\Tests\NativeSessionData;

use Kadupul\Tests\NativeSessionChildCoverage;
use Symfony\Component\Process\Process;

require_once __DIR__ . '/NativeSessionChildCoverage.php';

dataset('native cases', function (): iterable {
    foreach (['php', 'php_binary', 'php_serialize'] as $serializer) {
        foreach (['note', 'array', 'reference', 'objects', 'opaque', 'opaque-reference', 'nested', 'large', 'plugin-state'] as $scenario) {
            yield $serializer . '/' . $scenario => [$serializer, $scenario];
        }
    }
});

test('native serializer oracle', function (string $serializer, string $scenario): void {
    $coverage = NativeSessionChildCoverage::start('codec:' . $serializer . ':' . $scenario, 'session-data-native.php');
    try {
        $process = new Process([PHP_BINARY, ...($coverage?->arguments() ?? []), dirname(__DIR__) . '/Fixtures/session-data-native.php', $serializer, $scenario], env: $coverage?->environment());
        $process->mustRun();
        expect($process->getErrorOutput())->toBe('');
        $result = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        expect($result)->toBeArray()
            ->and($result['parser_awoken'])->toBe(0);
        if ($scenario === 'opaque-reference') {
            expect($result['refused'])->toBeTrue();
            $coverage?->finish();
            return;
        }
        expect($result['matches'])->toBeTrue()
            ->and($result['decoded'])->toBeTrue()
            ->and($result['decoded_activity'])->toBe(2000)
            ->and($result['note_preserved'])->toBeTrue();
        $coverage?->finish();
    } finally {
        $coverage?->cleanup();
    }
})->with('native cases');
