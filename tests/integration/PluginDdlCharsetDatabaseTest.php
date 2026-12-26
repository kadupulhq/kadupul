<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\Integration\PluginDdlCharsetDatabase;

beforeEach(function (): void {
    if (!getenv('KADUPUL_TEST_MYSQL_DSN')) {
        $this->markTestSkipped('KADUPUL_TEST_MYSQL_DSN is required for database contracts');
    }
});

test('core creates columns using the requested character set', function (): void {
    assertNativeCharset('core', 0);
});

test('plugin creates columns using the requested character set', function (): void {
    assertNativeCharset('plugin', 1);
});

function assertNativeCharset(string $mode, int $journalRows): void
{
    $fixture = dirname(__DIR__) . '/Fixtures/plugin-ddl-charset-native.php';
    $pipes = [];
    $process = proc_open([PHP_BINARY, '-d', 'zend.exception_ignore_args=1', $fixture, $mode], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    expect($process)->toBeResource();
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    expect(proc_close($process))->toBe(0, $stderr . $stdout)
        ->and($stderr)->toBe('');
    $result = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
    expect($result['column'])->toBe(['CHARACTER_SET_NAME' => 'utf8mb4', 'COLLATION_NAME' => 'utf8mb4_unicode_ci'])
        ->and($result['insert_error'])->toBeNull()
        ->and($result['round_trip'])->toBe('F09F9880')
        ->and($result['journal_rows'])->toBe($journalRows);
}
