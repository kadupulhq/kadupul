<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

require_once dirname(__DIR__) . '/Helpers/NativeChildCoverageEvidence.php';

use PHPUnit\Framework\Assert;
use PHPUnit\Runner\CodeCoverage;
use Symfony\Component\Process\Process;

/**
 * One start of a bin/ worker in a disposable copy of the application. When this
 * PHPUnit run collects coverage, the child measures the worker and the libraries
 * below, and its report is admitted only with the evidence that binds it to this
 * start. Without coverage it is an ordinary process.
 */
final class ApplicationWorker
{
    public const string PRODUCER = 'tests/Fixtures/application-worker-coverage.php';
    public const array MARKERS = ['native-application-worker-completed'];
    /** Measured besides the worker: what the migrated pages reach through their workers alone. */
    public const array LIBRARIES = [
        'bin/automation-rule-preview.php', 'bin/worker-graph-access.php', 'bin/worker-graph-parameters.php', 'bin/worker-identity.php',
        'bin/worker-io.php', 'bin/worker-main-database.php', 'lib/aggregate.php', 'lib/api_automation.php', 'lib/api_data_source.php',
        'lib/api_tree.php', 'lib/auth_profile.php', 'lib/automation_rule_preview.php', 'lib/graph_data_removal.php', 'lib/graph_item_editor.php',
        'lib/graphs.php', 'lib/html_graph.php', 'lib/html_tree.php', 'lib/reports.php', 'lib/user_group_admin.php',
    ];
    private const array SOURCES = [
        'composer.lock', 'tests/composer.lock', 'cacti.sql', 'include/cacti_version', 'include/cli_check.php', 'include/global.php',
        'lib/auth.php', 'lib/database.php', 'lib/functions.php', self::PRODUCER, 'tests/Symfony/ApplicationWorker.php',
        'tests/Fixtures/rrd-process-coverage.php', 'tests/Helpers/NativeChildCoverageEvidence.php', ...self::LIBRARIES,
    ];

    private static bool $rejectionsVerified = false;
    private static ?bool $childPcovLoaded = null;
    private string $reports = '';
    private string $scenario = '';

    /**
     * @param string $worker path below the application, such as bin/legacy-graph-editor.php
     * @param list<string> $reduced libraries of which the application holds only some functions: their lines are not those of the original, so they are not measured
     */
    public function __construct(private readonly string $application, private readonly string $worker, private readonly array $reduced = []) {}

    /** @return list<string> */
    public static function sources(string $worker): array
    {
        if (preg_match('~\Abin/[a-z][a-z0-9-]*\.php\z~', $worker) !== 1) {
            throw new \RuntimeException('Not a worker of the application: ' . $worker);
        }

        return [...self::SOURCES, $worker];
    }

    /** @param array<string, string> $environment */
    public function run(string $stdin, array $environment = [], float $timeout = 120): Process
    {
        $process = $this->process($stdin, $environment, $timeout);
        $process->run();
        $this->admit($process->getErrorOutput());

        return $process;
    }

    /**
     * A worker that is not started yet, for a test that acts while it runs.
     * Such a test calls admit() after the worker has ended.
     *
     * @param array<string, string> $environment
     */
    public function process(string $stdin, array $environment = [], float $timeout = 120): Process
    {
        [$options, $measuring] = $this->measuring(json_encode([$this->worker, $environment, $stdin], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));

        // Warnings reach the error output, whatever php.ini the host has.
        return new Process(
            [PHP_BINARY, ...$options, '-d', 'log_errors=1', '-d', 'error_log=', $this->application . '/' . $this->worker],
            $this->application,
            [...$environment, ...$measuring],
            $stdin,
            $timeout
        );
    }

    /**
     * Requests the worker through PHP's built-in web server, as a browser would
     * reach it if the web server served bin/, and returns the raw HTTP response.
     * The worker must refuse before it reads input or loads the application.
     */
    public function request(): string
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $error, $message);
        Assert::assertIsResource($socket, $message);
        $address = stream_socket_get_name($socket, false);
        Assert::assertIsString($address);
        fclose($socket);
        [$options, $measuring] = $this->measuring('cli-server ' . $this->worker);
        $server = new Process([PHP_BINARY, ...$options, '-S', $address, '-t', $this->application], $this->application, $measuring);
        $server->start();
        $response = false;
        try {
            $deadline = microtime(true) + 30;
            do {
                $connection = @stream_socket_client('tcp://' . $address, $error, $message, 0.1);
                if (is_resource($connection)) {
                    stream_set_timeout($connection, 10);
                    fwrite($connection, 'GET /' . $this->worker . " HTTP/1.0\r\nHost: localhost\r\n\r\n");
                    $response = stream_get_contents($connection);
                    fclose($connection);
                    break;
                }
                usleep(10000);
            } while ($server->isRunning() && microtime(true) < $deadline);
        } finally {
            $server->stop();
        }
        Assert::assertIsString($response, $server->getErrorOutput());
        Assert::assertStringContainsString("\r\n\r\n", $response, $server->getErrorOutput());
        $this->admit($server->getErrorOutput());

        return $response;
    }

    /** Adds what the ended worker measured to this run's coverage. */
    public function admit(string $errors = ''): void
    {
        if (!CodeCoverage::instance()->isActive()) {
            return;
        }
        $root = dirname(__DIR__, 2);
        $reports = glob($this->reports . '/*.coverage');
        Assert::assertIsArray($reports);
        Assert::assertCount(1, $reports, $errors);
        $evidence = [$reports[0], $root, self::PRODUCER, $this->scenario, self::sources($this->worker), self::MARKERS, [$this->worker]];
        $coverage = \NativeChildCoverageEvidence::load(...$evidence);
        if (!self::$rejectionsVerified) {
            Assert::assertSame(
                count(self::sources($this->worker)) + count(self::MARKERS) + 10,
                \NativeChildCoverageEvidence::verifyRejections(...$evidence, unexecutedSource: $this->worker)
            );
            self::$rejectionsVerified = true;
        }
        CodeCoverage::instance()->codeCoverage()->merge($coverage);
        Assert::assertTrue(unlink($reports[0] . '.json'));
        Assert::assertTrue(unlink($reports[0]));
    }

    /** @return array{list<string>, array<string, string>} options and environment */
    private function measuring(string $scenario): array
    {
        if (!CodeCoverage::instance()->isActive()) {
            return [['-d', 'auto_prepend_file='], []];
        }
        // Two workers of one copy may run at the same time.
        $this->reports = $this->application . '/coverage/' . bin2hex(random_bytes(8));
        Assert::assertTrue(mkdir($this->reports, 0700, true));
        $this->scenario = hash('sha256', $scenario);
        if (self::$childPcovLoaded === null) {
            $probe = new Process([PHP_BINARY, '-r', 'exit(extension_loaded("pcov") ? 0 : 1);'], timeout: 5);
            $probe->run();
            Assert::assertContains($probe->getExitCode(), [0, 1]);
            self::$childPcovLoaded = $probe->isSuccessful();
        }

        return [
            [...(self::$childPcovLoaded ? [] : ['-d', 'extension=pcov.so']), '-d', 'pcov.enabled=1', '-d', 'pcov.directory=/',
                '-d', 'pcov.exclude=~/(include/vendor|tests)/~', '-d', 'auto_prepend_file=' . dirname(__DIR__, 2) . '/' . self::PRODUCER],
            ['KADUPUL_WORKER_COVERAGE_APPLICATION' => $this->application, 'KADUPUL_WORKER_COVERAGE_REPORTS' => $this->reports,
                'KADUPUL_WORKER_COVERAGE_WORKER' => $this->worker, 'KADUPUL_WORKER_COVERAGE_SCENARIO' => $this->scenario,
                'KADUPUL_WORKER_COVERAGE_REDUCED' => json_encode($this->reduced, JSON_THROW_ON_ERROR)],
        ];
    }
}
