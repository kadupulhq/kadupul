<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DeviceWorkerProbeBarrier;

use Symfony\Component\Process\Process;

require_once dirname(__DIR__) . '/Helpers/PhpSource.php';

test('only complete decisions release the worker', function (?string $initial, string $published, bool $expected, int $waits): void {
    $result = probe($initial, $published);

    expect($result)->toBe(['result' => $expected, 'waits' => $waits, 'queries' => [[11, 9, 'probe']], 'ready' => 'ready']);
})->with('decisions');

dataset('decisions', function (): iterable {
    yield 'missing decision' => [null, 'fail', false, 1];
    yield 'empty visible file' => ['', 'fail', false, 1];
    foreach (['f', 'fa', 'fai'] as $partial) {
        yield 'partial ' . $partial => [$partial, 'fail', false, 1];
    }
    foreach (['r', 'releas'] as $partial) {
        yield 'partial ' . $partial => [$partial, 'release', true, 1];
    }
    yield 'trailing newline is not a decision' => ["fail\n", 'fail', false, 1];
    yield 'unknown decision' => ['unexpected', 'release', true, 1];
    yield 'complete failure' => ['fail', 'fail', false, 0];
    yield 'complete success' => ['release', 'release', true, 0];
});

test('an incomplete decision times out instead of reporting success', function (): void {
    expect(probe('', null))->toBe(['error' => 'Owned probe barrier timed out', 'waits' => 1, 'queries' => [[11, 9, 'probe']], 'ready' => 'ready']);
});

/** @return array<string, mixed> */
function probe(?string $initial, ?string $published): array
{
    $root = dirname(__DIR__, 2);
    $source = file_get_contents($root . '/tests/Fixtures/device-worker-probe-bootstrap.php');
    expect($source)->not->toBeFalse();
    $function = \test_php_function_source($source, 'run_data_query');
    expect($function)->not->toBe('');
    $directory = sys_get_temp_dir() . '/worker-probe-barrier-' . bin2hex(random_bytes(8));
    expect(mkdir($directory, 0700))->toBeTrue();

    try {
        if ($initial !== null) {
            expect(file_put_contents($directory . '/release', $initial))->toBe(strlen($initial));
        }
        $program = <<<'PHP'
namespace WorkerProbeBarrier;
use RuntimeException;
$clock = 0.0;
$waits = 0;
$queries = [];
function microtime(bool $asFloat): float { return $GLOBALS['clock']; }
function db_execute_prepared(string $sql, array $parameters): bool {
    $GLOBALS['queries'][] = $parameters;
    return true;
}
// Publish only after the reader has rejected the incomplete decision. Advancing
// the clock instead lets the real timeout guard run without a wall-clock race.
function usleep(int $microseconds): void {
    ++$GLOBALS['waits'];
    $GLOBALS['clock'] += $GLOBALS['published'] === null ? 9.0 : 0.01;
    if ($GLOBALS['published'] !== null) {
        file_put_contents(getenv('KADUPUL_TEST_PROBE_RELEASE'), $GLOBALS['published']);
    }
}
PHP;
        $program .= "\n" . '$published = ' . var_export($published, true) . ';' . "\n" . $function . <<<'PHP'

try { $result = ['result' => run_data_query(11, 9)]; }
catch (RuntimeException $error) { $result = ['error' => $error->getMessage()]; }
echo json_encode($result + ['waits' => $waits, 'queries' => $queries, 'ready' => file_get_contents(getenv('KADUPUL_TEST_PROBE_READY'))], JSON_THROW_ON_ERROR);
PHP;
        $process = new Process([PHP_BINARY, '-r', $program], $root, [
            'KADUPUL_TEST_PROBE_READY' => $directory . '/ready',
            'KADUPUL_TEST_PROBE_RELEASE' => $directory . '/release',
        ]);
        $process->setTimeout(5);
        $process->run();
        expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
            ->and($process->getErrorOutput())->toBe('');

        return json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    } finally {
        foreach (['ready', 'release'] as $file) {
            if (is_file($directory . '/' . $file)) {
                unlink($directory . '/' . $file);
            }
        }
        rmdir($directory);
    }
}
