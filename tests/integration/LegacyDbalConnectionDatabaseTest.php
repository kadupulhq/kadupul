<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\Integration\LegacyDbalConnectionDatabase;

use RuntimeException;

// DBAL on the legacy PDO must be the same server session as the db_* helpers,
// leave the handle as the helpers expect it, and report failure the way the
// helpers it replaces do. The fixture runs the real lib/database.php.

const SILENT = '0';

beforeEach(function (): void {
    if (!getenv('KADUPUL_TEST_MYSQL_DSN')) {
        $this->markTestSkipped('KADUPUL_TEST_MYSQL_DSN is required for database contracts');
    }
});

test('dbal shares the legacy session and its transactions', function (): void {
    $state = runNative('contract');
    expect($state['connection_id']['bridge'])->toBe($state['connection_id']['legacy'])
        ->and($state['connection_id']['observer'])->not->toBe($state['connection_id']['legacy']);

    expect($state['legacy_write'])->toBe(['bridge_before_commit' => 1, 'observer_before_commit' => 0, 'rollback' => true, 'bridge_after_rollback' => 0, 'observer_after_rollback' => 0])
        ->and($state['dbal_write'])->toBe(['legacy_before_rollback' => 1, 'observer_before_rollback' => 0, 'rollback' => true, 'legacy_after_rollback' => 0, 'observer_before_commit' => 0, 'commit' => true, 'observer_after_commit' => 1]);
    foreach (['rollback' => 0, 'commit' => 1] as $end => $kept) {
        expect($state['reverse'][$end])->toBe(['legacy_sees_transaction' => true, 'write' => true, 'bridge_before_end' => 1, 'observer_before_end' => 0, 'legacy_transaction_after_end' => false, 'legacy_after_end' => $kept, 'observer_after_end' => $kept], $end);
    }
    // DBAL refuses to nest inside the legacy transaction instead of
    // committing or discarding the caller's work.
    expect($state['nested'])->toBe(['refused' => 'Doctrine\DBAL\Exception\DriverException', 'legacy_transaction' => true, 'legacy_sees_write' => 1]);
});

test('the legacy handle keeps its error mode', function (): void {
    $modes = runNative('contract')['errmode'];
    foreach (['before', 'after_success', 'after_failure_query', 'after_failure_statement', 'after_failure_exec', 'after_failure_commit', 'after_legacy_failure'] as $point) {
        expect($modes[$point])->toBe((int) SILENT, $point);
    }
    expect($modes['failure_query'])->toBe('Doctrine\DBAL\Exception\TableNotFoundException')
        ->and($modes['failure_statement'])->toBe('Doctrine\DBAL\Exception\TableNotFoundException')
        ->and($modes['failure_exec'])->toBe('Doctrine\DBAL\Exception\TableNotFoundException')
        ->and($modes['failure_commit'])->toBe('Doctrine\DBAL\Exception\NoActiveTransaction')
        ->and($modes['legacy_failure_returns'])->toBe('false')
        ->and($modes['legacy_failure_logged'])->toBeTrue()
        ->and($modes['warning_restored'])->toBeTrue()
        ->and($modes['inside_operation'])->toBe(['mode' => (int) SILENT, 'legacy_failure' => 'false']);
});

test('failures translate to the helper return values and log lines', function (): void {
    $state = runNative('contract');
    $sql = ['cell' => 'SELECT name FROM dbalbr_missing WHERE id = ?', 'row' => 'SELECT name FROM dbalbr_missing WHERE id = ?', 'assoc' => 'SELECT name FROM dbalbr_missing WHERE id = ?', 'execute' => 'UPDATE dbalbr_missing SET name = ? WHERE id = ?'];
    parse_str(str_replace(';', '&', substr((string) getenv('KADUPUL_TEST_MYSQL_DSN'), strlen('mysql:'))), $dsn);
    $missing = "Table '" . $dsn['dbname'] . ".dbalbr_missing' doesn't exist";
    $names = ['cell' => 'Cell', 'row' => 'Row', 'assoc' => 'Row', 'execute' => 'Exec'];
    foreach ($state['failure'] as $shape => $modes) {
        $name = $names[$shape];
        $first = ['ERROR: A DB ' . $name . ' Failed!, Error: 1146, SQL: \'' . $sql[$shape] . '\'', false, 'DBCALL', 5];
        $logged = [
            $first,
            ['ERROR: A DB ' . $name . ' Failed!, Error: ' . $missing, false, 'DBCALL', ''],
            ['backtrace', 'SQL', false, true, 0, 1],
        ];
        $error = 'DB ' . $name . ' Failed!, Error 1146: ' . $missing;
        // What the helpers do, measured; any change here is a contract change.
        expect($modes['log']['legacy'])->toBe(['returns' => 'false', 'db_error' => $error, 'logs' => $logged, 'errmode' => 0], $shape)
            ->and($modes['quiet']['legacy'])->toBe(['returns' => 'false', 'db_error' => $error, 'logs' => [], 'errmode' => 0], $shape)
            ->and($modes['transaction']['legacy'])->toBe(['returns' => 'false', 'db_error' => $error, 'logs' => [], 'errmode' => 0], $shape);
        // The bridge matches them, but never fails without a log line.
        expect($modes['log']['bridge'])->toBe($modes['log']['legacy'], $shape)
            ->and($modes['quiet']['bridge'])->toBe(['returns' => 'false', 'db_error' => $error, 'logs' => [$first], 'errmode' => 0], $shape)
            ->and($modes['transaction']['bridge'])->toBe(['returns' => 'false', 'db_error' => $error, 'logs' => $logged, 'errmode' => 0], $shape);
    }
    foreach ($state['success'] as $case => $shapes) {
        foreach ($shapes as $shape => [$legacy, $bridge]) {
            expect($bridge)->toBe($legacy, $case . ' ' . $shape);
        }
    }
    expect(array_map(static fn(array $pair): string => $pair[0], $state['success']['empty']))->toBe(['cell' => 'false', 'row' => "array (\n)", 'assoc' => "array (\n)"])
        ->and($state['affected'])->toBe(['legacy_returns' => true, 'legacy' => 2, 'bridge_returns' => true, 'bridge' => 2])
        ->and($state['no_connection']['select'])->toBeTrue()
        ->and($state['no_connection']['legacy'])->toBe(['returns' => 'false', 'db_error' => 'DB Cell -- No connection found', 'logs' => [], 'errmode' => 0])
        ->and($state['no_connection']['bridge'])->toBe(['returns' => 'false', 'db_error' => 'DB Cell -- No connection found', 'logs' => [['ERROR: A DB Cell Failed!, Error: No connection found', false, 'DBCALL', 5]], 'errmode' => 0]);
});

test('strict workers still stop on failure', function (): void {
    $state = runNative('strict');
    expect($state['legacy'])->toBe(['thrown' => 'Error', 'message' => 'Database operation failed.', 'previous' => true, 'logs' => 0, 'errmode' => 0])
        ->and($state['bridge'])->toBe(['thrown' => 'Error', 'message' => 'Database operation failed.', 'previous' => true, 'logs' => 2, 'errmode' => 0]);
});

// The legacy session is utf8 (utf8mb3), so DBAL on it sees what the
// helpers see: characters outside the BMP read back as '?' and are
// stored as '?' without an error under the legacy sql_mode. The
// utf8mb4 Doctrine connections round-trip them.
test('the bridge inherits the legacy charset', function (): void {
    $charset = runNative('contract')['charset'];
    foreach (['two_byte', 'three_byte'] as $case) {
        $read = $charset['read'][$case];
        expect([$read['observer'], $read['bridge'], $read['legacy']])->toBe([$read['stored'], $read['stored'], $read['stored']], $case);
    }
    $four = $charset['read']['four_byte'];
    expect($four['observer'])->toBe('f09f9880')
        ->and($four['bridge'])->toBe('3f')
        ->toBe($four['legacy'])
        ->and($charset['write'])->toBe(['bridge_returns' => true, 'observer' => bin2hex('bridge-????'), 'logs' => 0])
        ->and(['utf8', 'utf8mb3'])->toContain($charset['session']['bridge']['connection'])
        ->and($charset['session']['observer'])->toBe(['client' => 'utf8mb4', 'connection' => 'utf8mb4', 'results' => 'utf8mb4']);
});

test('the bridge opens no session and reads no credentials', function (): void {
    $state = runNative('contract');
    expect($state['native_is_legacy'])->toBeTrue()
        ->and($state['sessions_held'])->toBe($state['sessions_before'])
        ->and($state['sessions_after'])->toBe($state['sessions_before'])
        ->and($state['sessions_before'])->toContain($state['legacy_session'])
        ->and($state['config_read'])->toBeFalse()
        ->and($state['final_errmode'])->toBe(0);
});

/** @return array<string, mixed> */
function runNative(string $scenario): array
{
    static $runs = [];
    if (isset($runs[$scenario])) {
        return $runs[$scenario];
    }
    // Arguments stay out of traces: db_connect_real() takes the password.
    $process = proc_open([PHP_BINARY, '-d', 'error_reporting=' . error_reporting(), '-d', 'display_errors=stderr', '-d', 'log_errors=0', '-d', 'zend.exception_ignore_args=1', dirname(__DIR__) . '/Fixtures/legacy-dbal-connection-native.php', $scenario], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Legacy DBAL fixture did not start');
    }
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    expect(proc_close($process))->toBe(0, $error)
        ->and($error)->toBe('');

    return $runs[$scenario] = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
}
