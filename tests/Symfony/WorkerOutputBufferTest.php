<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

require_once __DIR__ . '/WorkerIoCoverage.php';

/**
 * Runs byte-identical copies of the single-purpose workers beside a stand-in
 * bootstrap, once with ordinary output buffers and once with a buffer that
 * cannot be removed. Each worker used to retry that buffer for ever; the short
 * process timeout turns such a regression into an error, not a stalled run.
 */
final class WorkerOutputBufferTest extends TestCase
{
    private const string LEAKED = 'bootstrap outputunremovable output';

    private const array STUBS = ['include/cli_check.php', 'install/installer-bootstrap.php', 'config/bootstrap.php', 'lib/api_automation.php',
        'lib/api_automation_tools.php', 'lib/api_data_source.php', 'lib/api_device.php', 'lib/api_graph.php', 'lib/api_tree.php', 'lib/auth.php',
        'lib/data_input_worker.php', 'lib/data_query.php', 'lib/poller.php', 'lib/rrd.php', 'lib/snmp.php', 'lib/sort.php', 'lib/template.php', 'lib/utility.php'];

    private string $root;

    private string $directory;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
        $this->directory = (string) realpath(sys_get_temp_dir()) . '/worker-output-buffer-' . bin2hex(random_bytes(8));
        foreach (['', '/bin', '/include', '/install', '/config', '/lib'] as $folder) {
            self::assertTrue(mkdir($this->directory . $folder, 0700));
        }
        foreach (['bin/worker-io.php', 'bin/legacy-assignment-bootstrap.php'] as $file) {
            self::assertTrue(copy($this->root . '/' . $file, $this->directory . '/' . $file));
        }
        foreach (self::STUBS as $stub) {
            $body = match ($stub) {
                'include/cli_check.php' => '<?php require ' . var_export($this->root . '/tests/Fixtures/worker-output-buffer-bootstrap.php', true) . ';',
                'config/bootstrap.php' => '<?php return worker_output_buffer_kernel();',
                default => '<?php',
            };
            self::assertNotFalse(file_put_contents($this->directory . '/' . $stub, $body));
        }
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->directory);
    }

    /** @return iterable<string, array{string, string, string, int}> */
    public static function ordinaryBuffers(): iterable
    {
        foreach (self::workers() as $name => [$worker, $command, $stdout, $exit]) {
            yield $name => [$worker, $command, $stdout, $exit];
        }
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function unremovableBuffers(): iterable
    {
        foreach (self::workers() as $name => [$worker, $command, , , $stdout]) {
            yield $name => [$worker, $command, $stdout];
        }
    }

    /** @return iterable<string, array{string, string, string, int, string}> */
    private static function workers(): iterable
    {
        $status = static fn(string $status): string => '{"status":"' . $status . '"}';
        $data = static fn(string $status): string => '{"actor":0,"action":"","request_id":0,"nonce":"","status":"' . $status . '","result":{"message":"Invalid command."}}';
        $query = static fn(string $status): string => '{"actor":0,"action":"","request_id":0,"nonce":"","status":"' . $status . '","result":{"message":"Invalid command.","parameters":[],"field":null}}';
        $maintenance = static fn(string $status): string => '{"status":"' . $status . '","completed":false,"message":"","output":""}';
        // worker, command, result line and exit status with ordinary buffers,
        // then everything the worker prints when a buffer cannot be removed.
        yield 'device maintenance' => ['bin/legacy-device-maintenance.php', '[]', 'KADUPUL_MAINTENANCE_RESULT=' . $maintenance('invalid') . "\n", 1,
            self::LEAKED . 'KADUPUL_MAINTENANCE_RESULT=' . $maintenance('failed') . "\n"];
        foreach (['collector' => 'COLLECTOR', 'template' => 'TEMPLATE', 'associations' => 'ASSOCIATIONS'] as $name => $marker) {
            yield 'device ' . $name => ['bin/legacy-device-' . $name . '.php', '[]', 'KADUPUL_' . $marker . '_RESULT=' . $status('invalid') . "\n", 1,
                self::LEAKED . 'KADUPUL_' . $marker . '_RESULT=' . $status('failed') . "\n"];
        }
        foreach (['placement' => 'PLACEMENT', 'state' => 'STATE', 'remove' => 'REMOVE', 'edit' => 'EDIT'] as $name => $marker) {
            yield 'device ' . $name => ['bin/legacy-device-' . $name . '.php', '[]', 'KADUPUL_' . $marker . '_RESULT=' . $status('failed') . "\n", 1,
                self::LEAKED . 'KADUPUL_' . $marker . '_RESULT=' . $status('failed') . "\n"];
        }
        yield 'device create' => ['bin/legacy-device-create.php', '[]', 'KADUPUL_CREATE_RESULT={"status":"invalid","id":null}' . "\n", 1,
            self::LEAKED . 'KADUPUL_CREATE_RESULT={"status":"failed","id":null}' . "\n"];
        // The installer's own outer buffer discards everything after a failed
        // drain, so the runner sees no result line at all.
        yield 'installer' => ['bin/legacy-installer.php', '{"action":"status","options":[],"retry":false,"discovery_confirmed":false}',
            'KADUPUL_INSTALLER_RESULT={"status":"ok","data":{"state":"ready"}}' . "\n", 0, ''];
        // The receipt is written to STDOUT directly, past every buffer.
        yield 'installer verification' => ['bin/legacy-installer-verification.php', '{"confirmed":true,"graph_ids":[]}',
            'KADUPUL_OPERATIONAL_RESULT={"status":"ok","data":{"state":"ready"}}' . "\n", 0,
            'KADUPUL_OPERATIONAL_RESULT={"status":"failed","data":{"state":"ready"}}' . "\n"];
        yield 'data input' => ['bin/legacy-data-input.php', '[]', 'KADUPUL_DATA_INPUT_RESULT=' . $data('invalid') . "\n", 1,
            self::LEAKED . 'KADUPUL_DATA_INPUT_RESULT=' . $data('failed') . "\n"];
        // A handoff that is not confirmed is always a partial outcome.
        $handoff = 'KADUPUL_DATA_INPUT_HANDOFF_RESULT={"actor":0,"id":0,"nonce":"","phase":"propagate","status":"partial"}' . "\n";
        yield 'data input handoff' => ['bin/legacy-data-input-handoff.php', '[]', $handoff, 1, self::LEAKED . $handoff];
        yield 'data query' => ['bin/legacy-data-query.php', '[]', 'KADUPUL_DATA_QUERY_RESULT=' . $query('invalid') . "\n", 1,
            self::LEAKED . 'KADUPUL_DATA_QUERY_RESULT=' . $query('failed') . "\n"];
        // Output passes through this worker, so the buffer is flushed with the
        // result line still last.
        $cache = 'KADUPUL_POLLER_CACHE_RESULT={"status":"failed","newline":true}' . "\n";
        yield 'poller cache rebuild' => ['bin/legacy-poller-cache-rebuild.php', '[]', $cache, 1, self::LEAKED . $cache];
    }

    #[DataProvider('ordinaryBuffers')]
    public function testAnOrdinaryBufferKeepsTheWorkerResult(string $worker, string $command, string $stdout, int $exit): void
    {
        $run = $this->worker($worker, $command, false);

        self::assertSame('', $run['stderr']);
        self::assertSame($stdout, $run['stdout']);
        self::assertSame($exit, $run['exit']);
    }

    #[DataProvider('unremovableBuffers')]
    public function testAnUnremovableBufferEndsTheWorkerWithoutSuccess(string $worker, string $command, string $stdout): void
    {
        $run = $this->worker($worker, $command, true);

        self::assertSame('', $run['stderr']);
        self::assertSame($stdout, $run['stdout']);
        self::assertSame(1, $run['exit']);
    }

    /** @return array{exit: ?int, stdout: string, stderr: string} */
    private function worker(string $worker, string $command, bool $unremovable): array
    {
        self::assertTrue(copy($this->root . '/' . $worker, $this->directory . '/' . $worker));
        $scenario = $unremovable ? 'unremovable-output-buffer' : 'removable-output-buffer';
        $coverage = \PHPUnit\Runner\CodeCoverage::instance()->isActive();
        [$options, $environment] = $coverage
            ? WorkerIoCoverage::configuration($this->root, $this->directory, $worker, $scenario)
            : [['-d', 'auto_prepend_file='], []];
        $process = new Process(
            [PHP_BINARY, '-d', 'pcov.directory=/', '-d', 'pcov.exclude=~/(include/vendor|tests)/~', ...$options, $this->directory . '/' . $worker],
            $this->directory,
            ['KADUPUL_OUTPUT_BUFFER_FIXTURE' => $this->directory, 'KADUPUL_OUTPUT_BUFFER_UNREMOVABLE' => $unremovable ? '1' : '0'] + $environment
        );
        $process->setInput($command);
        $process->setTimeout(10);
        $process->run();
        if ($coverage) {
            $reports = glob($this->directory . '/*.coverage') ?: [];
            self::assertCount(1, $reports);
            \PHPUnit\Runner\CodeCoverage::instance()->codeCoverage()->merge(WorkerIoCoverage::load($reports[0], $this->root, $worker, $scenario));
        }

        return ['exit' => $process->getExitCode(), 'stdout' => $process->getOutput(), 'stderr' => $process->getErrorOutput()];
    }
}
