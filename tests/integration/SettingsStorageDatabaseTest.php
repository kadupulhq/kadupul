<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\Integration\SettingsStorageDatabase;

use RuntimeException;

// The settings functions moved from the db_* helpers to DBAL adapters. Each
// statement must do on the supported engines what the helper call it replaced
// did: same answer, same rows, same db_error(), same log lines. The fixture
// runs the real lib/database.php in a database of its own.

beforeEach(function (): void {
    if (!getenv('KADUPUL_TEST_MYSQL_DSN')) {
        $this->markTestSkipped('KADUPUL_TEST_MYSQL_DSN is required for database contracts');
    }
});

test('each statement answers and writes as the helper did', function (): void {
    $parity = runNative('contract')['parity'];
    expect($parity)->toHaveCount(37);
    foreach ($parity as $case => $sides) {
        expect($sides['storage'])->toBe($sides['helper'], $case)
            ->and($sides['storage']['thrown'])->toBeNull($case);
    }
    // The cases cover what they say they cover.
    expect($parity['row_accent_folded']['storage']['returns'])->toBe("array (\n  'value' => '300',\n)")
        ->and($parity['row_miss']['storage']['returns'])->toBe("array (\n)")
        ->and($parity['values']['storage']['returns'])->toBe("array (\n  'empty' => '',\n  'poller_interval' => '300',\n)")
        ->and($parity['user_row_non_numeric_id']['storage']['returns'])->toBe("array (\n  'value' => 'anon',\n)");
    // The legacy session counts found rows, so an unchanged upsert reports 1.
    expect([$parity['write_insert']['storage']['affected'], $parity['write_update']['storage']['affected'], $parity['write_unchanged']['storage']['affected']])->toBe([1, 2, 1])
        ->and(strlen((string) hex2bin(array_column($parity['write_value_4097']['storage']['tables']['settings'], 1, 0)[bin2hex('new')])))->toBe(4096)
        ->and($parity['write_null_value']['storage']['returns'])->toBe('false')
        ->and($parity['write_null_value']['storage']['db_error'])->toContain('1048');
    foreach ($parity as $case => $sides) {
        expect($sides['storage']['counted'])->toBe(1, $case);
    }
});

test('failures are reported as the helper reported them', function (): void {
    $failure = runNative('contract')['failure'];
    expect($failure)->toHaveCount(9);
    foreach ($failure as $case => $places) {
        foreach ($places as $place => $sides) {
            expect($sides['storage'])->toBe($sides['helper'], $case . ' ' . $place);
            // settingValues() reads a failure as no rows; the rest return false.
            expect($sides['storage']['returns'])->toBe($case === 'values' ? "array (\n)" : 'false', $case . ' ' . $place)
                ->and($sides['storage']['db_error'])->toInclude('1146', $case . ' ' . $place);
        }
        // Logged outside a transaction, quiet inside one.
        expect($places['transaction']['storage']['logs'])->toBe([], $case);
        $expected = $case === 'row_quiet' ? 0 : 3;
        expect($places['outside']['storage']['logs'])->toHaveCount($expected, $case);
    }
});

test('storage runs on the legacy session inside its transaction', function (): void {
    $share = runNative('contract')['share'];
    expect(array_diff_key($share, ['session' => true]))->toBe(['write' => true, 'legacy_sees_write' => 'in-transaction', 'observer_sees_write' => 0, 'storage_sees_legacy_write' => ['value' => 'uncommitted'], 'observer_sees_legacy_write' => 0, 'rollback' => true, 'after_rollback' => ['storage' => [], 'observer' => 0]])
        ->and($share['session']['observer'])->not->toBe($share['session']['legacy']);
});

test('a lock wait is retried only outside a transaction', function (): void {
    $lock = runNative('contract')['lock'];
    expect($lock['outside']['returns'])->toBe('true')
        ->and($lock['outside']['pauses'])->toBe([200000])
        ->and($lock['outside']['logs'])->toBe([])
        ->and($lock['outside']['stored'])->toBe('outside');

    expect($lock['inside']['returns'])->toBe('false')
        ->and($lock['inside']['pauses'])->toBe([])
        ->and($lock['inside']['logs'])->toBe([])
        ->and($lock['inside']['db_error'])->toContain('1205')
        ->and($lock['inside']['still_in_transaction'])->toBeTrue();
    // The earlier write committed; the refused one left no trace.
    expect($lock['inside']['stored'])->toBe('outside');
});

test('strict mode throws without logging as the helper does', function (): void {
    foreach (runNative('strict')['strict'] as $case => $sides) {
        expect($sides['storage'])->toBe($sides['helper'], $case)
            ->and($sides['storage']['thrown'])->toBe(['Error', 'Database operation failed.'], $case)
            ->and($sides['storage']['logs'])->toBe([], $case);
    }
});

// include/global.php reads settings before it loads Composer's
// autoloader. There the helpers still run, and nothing from Composer or
// Doctrine is loaded ahead of the CSRF boundary.
test('before composer the helpers run and nothing is autoloaded', function (): void {
    $boot = runNative('bootstrap')['bootstrap'];
    expect($boot)->toBe([
        'composer_loaded_before' => false,
        'write' => true,
        'read' => ['value' => 'x'],
        'dbal_loaded' => false,
        'storage_classes' => ['Kadupul\Platform\Infrastructure\Legacy\LegacyConnectionRegistry', 'Kadupul\Platform\Infrastructure\Legacy\LegacyDatabaseFailureScope', 'Kadupul\Platform\Infrastructure\Legacy\LegacyLockRetry', 'Kadupul\Platform\Infrastructure\Legacy\LegacySettingsStorage'],
        'composer_init' => [],
        'vendor_functions' => [],
    ]);
});

/** @return array<string, mixed> */
function runNative(string $scenario): array
{
    static $runs = [];
    if (isset($runs[$scenario])) {
        return $runs[$scenario];
    }
    // Arguments stay out of traces: db_connect_real() takes the password.
    $process = proc_open([PHP_BINARY, '-d', 'error_reporting=' . error_reporting(), '-d', 'display_errors=stderr', '-d', 'log_errors=0', '-d', 'zend.exception_ignore_args=1', dirname(__DIR__) . '/Fixtures/settings-storage-native.php', $scenario], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Settings storage fixture did not start');
    }
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    expect(proc_close($process))->toBe(0, $error . $output)
        ->and($error)->toBe('');

    return $runs[$scenario] = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
}
