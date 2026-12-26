<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\WorkerIoCoverage;

use Kadupul\Tests\NativeCoverageStack;
use Kadupul\Tests\WorkerIoCoverage;
use Symfony\Component\Process\Process;

require_once __DIR__ . '/WorkerIoCoverage.php';

const WORKER = 'bin/legacy-poller-output-empty.php';

beforeEach(function (): void {
    $this->directory = null;
    if (!extension_loaded('pcov')) $this->markTestSkipped('The actual copied-worker collector requires PCOV.');
    $root = dirname(__DIR__, 2);
    $this->directory = realpath(sys_get_temp_dir()) . '/worker-io-evidence-' . bin2hex(random_bytes(8));
    foreach (['', '/bin', '/include', '/lib'] as $suffix) expect(mkdir($this->directory . $suffix, 0700))->toBeTrue();
    foreach ([WORKER, 'bin/worker-io.php'] as $file) expect(copy($root . '/' . $file, $this->directory . '/' . $file))->toBeTrue();
    foreach (['poller', 'data_query', 'dsstats', 'dsdebug', 'boost', 'rrd'] as $library) {
        expect(file_put_contents($this->directory . '/lib/' . $library . '.php', '<?php'))->not->toBeFalse();
    }
    expect(file_put_contents($this->directory . '/include/cli_check.php', '<?php require '
        . var_export($root . '/tests/Fixtures/drain-cli-bootstrap.php', true) . ';'))->not->toBeFalse();
});

afterEach(function (): void {
    if ($this->directory === null) return;
    $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) {
        if ($file->isDir() && !$file->isLink()) rmdir($file->getPathname());
        else unlink($file->getPathname());
    }
    rmdir($this->directory);
});

test('actual helper hits and both source bindings are required', function (): void {
    $root = dirname(__DIR__, 2);
    $report = admitted();
    $coverage = WorkerIoCoverage::load($report, $root, WORKER, 'success');
    foreach ([WORKER, 'bin/worker-io.php'] as $source) {
        expect(array_filter(
            $coverage->getData(true)->lineCoverage()[realpath($root . '/' . $source)],
            static fn(?array $hits): bool => $hits !== null && $hits !== []
        ))->not->toBeEmpty();
    }
    $original = file_get_contents($report . '.json');
    expect($original)->toBeString();
    foreach (['missing', 'stale'] as $fault) {
        $evidence = json_decode($original, true, 512, JSON_THROW_ON_ERROR);
        if ($fault === 'missing') unset($evidence['sources']['bin/worker-io.php']);
        else $evidence['sources']['bin/worker-io.php'] = str_repeat('0', 64);
        expect(file_put_contents($report . '.json', json_encode($evidence, JSON_THROW_ON_ERROR)))->not->toBeFalse();
        expect(fn() => WorkerIoCoverage::load($report, $root, WORKER, 'success'))->toThrow(function (\RuntimeException $error): void {
            expect($error->getMessage())->toContain('source is missing or stale: bin/worker-io.php');
        }, message: 'An unbound helper report was accepted.');
    }
    expect(file_put_contents($report . '.json', $original))->not->toBeFalse()
        ->and(\NativeChildCoverageEvidence::verifyRejections(
            $report,
            $root,
            WorkerIoCoverage::PRODUCER,
            'success',
            WorkerIoCoverage::sources(WORKER),
            [WorkerIoCoverage::MARKER],
            [WORKER, 'bin/worker-io.php'],
            'bin/worker-io.php',
            NativeCoverageStack::capture($root)
        ))->toBe(count(WorkerIoCoverage::sources(WORKER)) + 16);
});

test('a web refusal admits only the worker and never stands in for a helper run', function (): void {
    // The worker answers 404 before it loads its helper, so the collector
    // has no helper lines to map and the report must not satisfy a
    // scenario that requires them.
    $root = dirname(__DIR__, 2);
    $socket = stream_socket_server('tcp://127.0.0.1:0', $error, $message);
    expect($socket)->toBeResource($message);
    $address = stream_socket_get_name($socket, false);
    expect($address)->toBeString();
    fclose($socket);
    [$options, $environment] = WorkerIoCoverage::configuration($root, $this->directory, WORKER, 'cli-server');
    $server = new Process([PHP_BINARY, '-d', 'pcov.enabled=1', '-d', 'pcov.directory=/', '-d', 'pcov.exclude=~/(include/vendor|tests)/~',
        ...$options, '-S', $address, '-t', $this->directory], null, $environment);
    $server->start();
    try {
        $response = false;
        $deadline = microtime(true) + 10;
        do {
            $connection = @stream_socket_client('tcp://' . $address, $error, $message, 0.1);
            if (is_resource($connection)) {
                stream_set_timeout($connection, 5);
                fwrite($connection, 'GET /' . WORKER . " HTTP/1.0\r\nHost: localhost\r\n\r\n");
                $response = stream_get_contents($connection);
                fclose($connection);
                break;
            }
            usleep(10000);
        } while ($server->isRunning() && microtime(true) < $deadline);
    } finally {
        $server->stop();
    }
    expect($response)->toBeString($server->getErrorOutput())
        ->toStartWith('HTTP/1.0 404 Not Found');
    $reports = glob($this->directory . '/*.coverage');
    expect($reports)->toBeArray()
        ->toHaveCount(1, $server->getErrorOutput());

    $data = WorkerIoCoverage::load($reports[0], $root, WORKER, 'cli-server', false)->getData(true)->lineCoverage();
    expect(array_filter($data[realpath($root . '/' . WORKER)], static fn(?array $hits): bool => $hits !== null && $hits !== []))->not->toBeEmpty();
    \PHPUnit\Framework\Assert::assertArrayNotHasKey(realpath($root . '/bin/worker-io.php'), $data);
    expect(fn() => WorkerIoCoverage::load($reports[0], $root, WORKER, 'cli-server'))->toThrow(function (\RuntimeException $refused): void {
        expect($refused->getMessage())->toBe('Required native source was not executed: bin/worker-io.php');
    }, message: 'A report that never ran the helper was admitted as a helper run.');
});

test('every worker binds its own test and fixtures', function (): void {
    expect(WorkerIoCoverage::sources(WORKER))->toContain('tests/Unit/Core/Cli/PollerDrainNativeTest.php');
    $alerting = WorkerIoCoverage::sources('bin/legacy-alerting-deliver.php');
    foreach (['tests/Unit/Core/Cli/AlertingDeliveryWorkerNativeTest.php', 'tests/Fixtures/alerting-delivery-bootstrap.php',
        'tests/Fixtures/alerting-delivery-kernel.php', 'bin/legacy-alerting-deliver.php', 'bin/worker-io.php'] as $source) {
        expect($alerting)->toContain($source);
    }
    expect($alerting)->not->toContain('tests/Unit/Core/Cli/PollerDrainNativeTest.php');
    $sync = WorkerIoCoverage::sources('bin/legacy-collector-sync.php');
    foreach (['tests/Unit/Core/Cli/CollectorSyncWorkerNativeTest.php', 'bin/legacy-collector-sync.php', 'bin/worker-io.php'] as $source) {
        expect($sync)->toContain($source);
    }
    expect($sync)->not->toContain('tests/Unit/Core/Cli/AlertingDeliveryWorkerNativeTest.php');
    $this->expectExceptionMessage('Unknown copied worker coverage producer.');
    WorkerIoCoverage::sources('bin/legacy-unregistered.php');
});

test('missing stale and changed helper copies cannot publish coverage', function (string $fault): void {
    // First admit the same real worker, collector and library before injecting one fault.
    $report = admitted();
    unlink($report . '.json');
    unlink($report);
    $helper = $this->directory . '/bin/worker-io.php';
    if ($fault === 'missing') unlink($helper);
    elseif ($fault === 'stale') expect(file_put_contents($helper, "\n// Different copied source.\n", FILE_APPEND))->not->toBeFalse();
    else expect(file_put_contents(
        $this->directory . '/include/cli_check.php',
        'file_put_contents(' . var_export($helper, true) . ', "\\n// Changed during the worker.\\n", FILE_APPEND);',
        FILE_APPEND
    ))->not->toBeFalse();
    $child = child();
    expect($child->getExitCode())->not->toBe(0)
        ->and($child->getErrorOutput())->toInclude('Copied CLI changed while measuring coverage', $child->getOutput())
        ->and(glob($this->directory . '/*.coverage'))->toBe([])
        ->and(glob($this->directory . '/*.coverage.json'))->toBe([]);
})->with('copy faults');

dataset('copy faults', function (): iterable {
    yield 'missing helper' => ['missing'];
    yield 'stale helper before startup' => ['stale'];
    yield 'helper changed after startup' => ['changed'];
});

function admitted(): string
{
    $child = child();
    expect($child->getExitCode())->toBe(0, $child->getErrorOutput())
        ->and($child->getErrorOutput())->toBe('')
        ->and($child->getOutput())->toBe('KADUPUL_POLLER_OUTPUT_EMPTY_RESULT={"status":"ok","updates":1}' . PHP_EOL);
    $reports = glob(test()->directory . '/*.coverage');
    expect($reports)->toBeArray()
        ->toHaveCount(1);
    WorkerIoCoverage::load($reports[0], dirname(__DIR__, 2), WORKER, 'success');
    return $reports[0];
}

function child(): Process
{
    $root = dirname(__DIR__, 2);
    [$options, $environment] = WorkerIoCoverage::configuration($root, test()->directory, WORKER, 'success');
    $probe = new Process([PHP_BINARY, '-r', 'exit(extension_loaded("pcov") ? 0 : 1);']);
    $probe->run();
    $extension = $probe->isSuccessful() ? [] : ['-d', 'extension=pcov.so'];
    $child = new Process(
        [PHP_BINARY, ...$extension, '-d', 'display_errors=stderr', '-d', 'log_errors=0', '-d', 'pcov.enabled=1', '-d', 'pcov.directory=/',
            '-d', 'pcov.exclude=~/(include/vendor|tests)/~', ...$options, test()->directory . '/' . WORKER],
        null,
        $environment + ['DRAIN_FIXTURE' => test()->directory, 'DRAIN_MODE' => 'success'],
        timeout: 20
    );
    $child->setInput('[]');
    $child->run();
    return $child;
}
