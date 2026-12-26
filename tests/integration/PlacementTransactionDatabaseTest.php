<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\Integration\PlacementTransactionDatabase;

use RuntimeException;

beforeEach(function (): void {
    if (!getenv('KADUPUL_TEST_MYSQL_DSN')) {
        $this->markTestSkipped('KADUPUL_TEST_MYSQL_DSN is required for database contracts');
    }
});

test('production placement wrappers own only their own transactions', function (string $kind, bool $caller, bool $missing, bool $throw): void {
    $state = runNative(compact('kind', 'caller', 'missing', 'throw'));
    expect((bool) $state['result'])->toBe(!$missing && !$throw, json_encode(compact('kind', 'caller', 'missing', 'throw')))
        ->and($state['failure'])->toBe($throw)
        ->and($state['active'])->toBe($caller)
        ->and($state['inside'])->toBe($missing || ($throw && !$caller) ? 0 : 1)
        ->and($state['after'])->toBe($missing || $throw || $caller ? 0 : 1)
        ->and($state['caller_work'])->toBe($caller ? 'caller work' : 'owned device')
        ->and($state['calls'])->toBe($caller ? ['begin' => 0, 'commit' => 0, 'rollback' => 0] : ['begin' => 1, 'commit' => $missing || $throw ? 0 : 1, 'rollback' => $missing || $throw ? 1 : 0]);
})->with('outcomes');

test('report denial precedes lookup and preserves caller transaction', function (): void {
    foreach ([false, true] as $caller) {
        $state = runNative(['kind' => 'report', 'caller' => $caller, 'missing' => false, 'throw' => false, 'authorized' => false]);
        expect($state['result'])->toBeFalse()
            ->and($state['failure'])->toBeFalse()
            ->and($state['active'])->toBe($caller)
            ->and($state['calls'])->toBe(['begin' => 0, 'commit' => 0, 'rollback' => 0])
            ->and($state['inside'])->toBe(0)
            ->and($state['after'])->toBe(0)
            ->and($state['caller_work'])->toBe($caller ? 'caller work' : 'owned device');
    }
});

dataset('outcomes', function (): array {
    $cases = [];
    foreach (['tree', 'report'] as $kind) {
        foreach ([false, true] as $caller) {
            foreach ([false, true] as $missing) {
                $cases[$kind . ($caller ? ' caller transaction' : ' owned transaction') . ($missing ? ' missing destination' : ' success')] = [$kind, $caller, $missing, false];
            }
            $cases[$kind . ($caller ? ' caller transaction' : ' owned transaction') . ' failure after write'] = [$kind, $caller, false, true];
        }
    }
    return $cases;
});

/** @param array{kind: string, caller: bool, missing: bool, throw: bool, authorized?: bool} $scenario
 * @return array<string, mixed>
 */
function runNative(array $scenario): array
{
    $process = proc_open([PHP_BINARY, '-d', 'error_reporting=' . error_reporting(), '-d', 'display_errors=stderr', '-d', 'log_errors=0', '-d', 'zend.exception_ignore_args=1', dirname(__DIR__) . '/Fixtures/placement-transaction-native.php', json_encode($scenario, JSON_THROW_ON_ERROR)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Placement transaction fixture did not start');
    }
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    expect(proc_close($process))->toBe(0, $error)
        ->and($error)->toBe('');
    return json_decode($output, true, 512, JSON_THROW_ON_ERROR);
}
