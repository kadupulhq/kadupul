<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use PHPUnit\Runner\CodeCoverage;
use Symfony\Component\Process\Process;

/**
 * A disposable legacy installation: a fresh cacti.sql schema on the test
 * server and a temporary tree whose bootstrap, bin/ and rra/ are its own, so
 * base_path and rra_path point into it. Everything else links to the checkout.
 */
trait NativeLegacyInstallation
{
    private ?\PDO $database = null;
    private string $schema = '';
    private string $directory = '';
    private static ?bool $childPcovLoaded = null;
    private static bool $coverageRejectionsVerified = false;

    /** Skips the test unless KADUPUL_TEST_MYSQL_DSN names a server. */
    private function installLegacy(string $prefix, array $workers): void
    {
        $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
        if (!is_string($dsn) || $dsn === '') {
            self::markTestSkipped('KADUPUL_TEST_MYSQL_DSN is required for a native legacy installation.');
        }
        $root = dirname(__DIR__, 2);
        $this->database = new \PDO($dsn, getenv('KADUPUL_TEST_MYSQL_ADMIN_USER') ?: 'root', getenv('KADUPUL_TEST_MYSQL_ADMIN_PASSWORD') ?: '', [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $this->schema = $prefix . '_' . bin2hex(random_bytes(8));
        $this->database->exec('CREATE DATABASE `' . $this->schema . '` CHARACTER SET utf8mb4');
        $this->database->exec('USE `' . $this->schema . '`');
        $this->database->exec("SET SESSION sql_mode = ''");
        $source = file_get_contents($root . '/cacti.sql');
        self::assertIsString($source);
        preg_match_all('/^CREATE TABLE `?([a-z_]+)`? \(/m', $source, $tables);
        self::assertGreaterThan(50, count($tables[1]));
        foreach ($tables[1] as $table) {
            self::assertSame(1, preg_match('/CREATE TABLE `?' . $table . '`? \([^;]*?\)\s+ENGINE\s*=[^;]*;/s', $source, $match), $table);
            $this->database->exec($match[0]);
        }
        $this->database->exec('INSERT INTO version (cacti) VALUES (' . $this->database->quote(trim((string) file_get_contents($root . '/include/cacti_version'))) . ')');

        $this->directory = (string) realpath(sys_get_temp_dir()) . '/' . $prefix . '-' . bin2hex(random_bytes(10));
        foreach (['', '/bin', '/include', '/rra', '/log'] as $folder) {
            self::assertTrue(mkdir($this->directory . $folder, 0700));
        }
        foreach ([...$workers, 'worker-io.php'] as $file) {
            self::assertTrue(copy($root . '/bin/' . $file, $this->directory . '/bin/' . $file));
        }
        foreach (new \DirectoryIterator($root . '/include') as $entry) {
            if ($entry->isDot() || $entry->getFilename() === 'config.php') {
                continue;
            }
            $target = $this->directory . '/include/' . $entry->getFilename();
            self::assertTrue($entry->isDir() ? symlink($entry->getPathname(), $target) : copy($entry->getPathname(), $target), $entry->getFilename());
        }
        foreach (['lib', 'src', 'locales', 'resource', 'scripts', 'mibs', 'cache', 'config'] as $folder) {
            if (file_exists($root . '/' . $folder)) {
                self::assertTrue(symlink($root . '/' . $folder, $this->directory . '/' . $folder));
            }
        }
        preg_match('/host=([^;]+)/', $dsn, $host);
        preg_match('/port=(\d+)/', $dsn, $port);
        $config = "<?php\n" . implode("\n", [
            '$database_type = \'mysql\';',
            '$database_default = ' . var_export($this->schema, true) . ';',
            '$database_hostname = ' . var_export($host[1] ?? '127.0.0.1', true) . ';',
            '$database_username = ' . var_export(getenv('KADUPUL_TEST_MYSQL_USER') ?: (getenv('KADUPUL_TEST_MYSQL_ADMIN_USER') ?: 'root'), true) . ';',
            '$database_password = ' . var_export(getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: (getenv('KADUPUL_TEST_MYSQL_ADMIN_PASSWORD') ?: ''), true) . ';',
            '$database_port = ' . var_export($port[1] ?? '3306', true) . ';',
            '$database_retries = 1;', '$database_ssl = false;', '$database_ssl_key = \'\';', '$database_ssl_cert = \'\';', '$database_ssl_ca = \'\';',
            '$database_persist = false;', '$poller_id = 1;', '$url_path = \'/\';', '$cacti_session_name = \'Cacti\';', '$cacti_db_session = false;',
        ]) . "\n";
        self::assertNotFalse(file_put_contents($this->directory . '/include/config.php', $config));
        $settings = $this->database->prepare('INSERT INTO settings (name, value) VALUES (?, ?)');
        foreach (['path_cactilog' => $this->directory . '/log/cacti.log', 'log_destination' => '1', 'log_verbosity' => '2',
            'auth_method' => '1', 'guest_user' => '0', 'storage_location' => '0'] as $name => $value) {
            self::assertTrue($settings->execute([$name, $value]));
        }
    }

    /** The DSN of the disposable schema, for a connection of the test's own. */
    private function installationDsn(): string
    {
        return preg_replace('/;dbname=[^;]*/', '', (string) getenv('KADUPUL_TEST_MYSQL_DSN')) . ';dbname=' . $this->schema;
    }

    private function runLegacyScript(string $script, string $stdin): Process
    {
        $process = new Process([PHP_BINARY, '-d', 'auto_prepend_file=', $this->directory . '/bin/' . $script], $this->directory, null, $stdin, 120);
        $process->run();

        return $process;
    }

    /**
     * Runs a worker RrdCleanerWorkerCoverageRegistration names. When this
     * PHPUnit run collects coverage, the worker copy is measured, and its
     * report is admitted only with the evidence that binds it to this run.
     */
    private function runMeasuredWorker(string $script, string $stdin): Process
    {
        $worker = 'bin/' . $script;
        $scenario = hash('sha256', json_encode([$worker, $stdin], JSON_THROW_ON_ERROR));
        [$options, $environment] = $this->workerCoverageOptions($worker, $scenario);
        $process = new Process([PHP_BINARY, ...$options, $this->directory . '/' . $worker], $this->directory, $environment, $stdin, 120);
        $process->run();
        $this->admitWorkerCoverage($worker, $scenario, $process->getErrorOutput());

        return $process;
    }

    /**
     * Requests a worker through PHP's built-in web server, as a browser
     * would reach it if the web server served bin/, and returns the raw
     * HTTP response. The worker must answer before it reads input or loads Cacti.
     * Only a worker that RrdCleanerWorkerCoverageRegistration names can be measured.
     */
    private function requestWorkerOverHttp(string $script, bool $measured = true): string
    {
        $worker = 'bin/' . $script;
        $scenario = hash('sha256', 'cli-server ' . $worker);
        $socket = stream_socket_server('tcp://127.0.0.1:0', $error, $message);
        self::assertIsResource($socket, $message);
        $address = stream_socket_get_name($socket, false);
        self::assertIsString($address);
        fclose($socket);
        [$options, $environment] = $measured ? $this->workerCoverageOptions($worker, $scenario) : [['-d', 'auto_prepend_file='], []];
        $server = new Process([PHP_BINARY, ...$options, '-S', $address, '-t', $this->directory], $this->directory, $environment);
        $server->start();
        $response = false;
        try {
            $deadline = microtime(true) + 30;
            do {
                $connection = @stream_socket_client('tcp://' . $address, $error, $message, 0.1);
                if (is_resource($connection)) {
                    stream_set_timeout($connection, 10);
                    fwrite($connection, 'GET /' . $worker . " HTTP/1.0\r\nHost: localhost\r\n\r\n");
                    $response = stream_get_contents($connection);
                    fclose($connection);
                    break;
                }
                usleep(10000);
            } while ($server->isRunning() && microtime(true) < $deadline);
        } finally {
            $server->stop();
        }
        self::assertIsString($response, $server->getErrorOutput());
        self::assertStringContainsString("\r\n\r\n", $response, $server->getErrorOutput());
        if ($measured) {
            $this->admitWorkerCoverage($worker, $scenario, $server->getErrorOutput());
        }

        return $response;
    }

    /** @return array{list<string>, array<string, string>} */
    private function workerCoverageOptions(string $worker, string $scenario): array
    {
        if (!CodeCoverage::instance()->isActive()) {
            return [['-d', 'auto_prepend_file='], []];
        }
        if (!is_dir($this->directory . '/coverage')) {
            self::assertTrue(mkdir($this->directory . '/coverage', 0700));
        }
        $options = ['-d', 'extension=pcov.so', '-d', 'pcov.enabled=1', '-d', 'pcov.directory=/',
            '-d', 'pcov.exclude=~/(include/vendor|tests)/~', '-d', 'auto_prepend_file=' . dirname(__DIR__) . '/Fixtures/rrd-cleaner-worker-coverage.php'];
        if (self::$childPcovLoaded === null) {
            $probe = new Process([PHP_BINARY, '-r', 'exit(extension_loaded("pcov") ? 0 : 1);'], timeout: 5);
            $probe->run();
            self::assertContains($probe->getExitCode(), [0, 1]);
            self::$childPcovLoaded = $probe->isSuccessful();
        }
        if (self::$childPcovLoaded) {
            array_splice($options, 0, 2);
        }

        return [$options, ['KADUPUL_RRD_WORKER_COVERAGE_FIXTURE' => $this->directory, 'KADUPUL_RRD_WORKER_COVERAGE_WORKER' => $worker,
            'KADUPUL_RRD_WORKER_COVERAGE_SCENARIO' => $scenario]];
    }

    private function admitWorkerCoverage(string $worker, string $scenario, string $errors): void
    {
        if (!CodeCoverage::instance()->isActive()) {
            return;
        }
        require_once dirname(__DIR__) . '/Helpers/NativeChildCoverageEvidence.php';
        require_once __DIR__ . '/RrdCleanerWorkerCoverageRegistration.php';
        $root = dirname(__DIR__, 2);
        $reports = glob($this->directory . '/coverage/*.coverage');
        self::assertIsArray($reports);
        self::assertCount(1, $reports, $errors);
        $r = RrdCleanerWorkerCoverageRegistration::class;
        $coverage = \NativeChildCoverageEvidence::load($reports[0], $root, $r::PRODUCER, $scenario, $r::SOURCES, $r::MARKERS, [$worker]);
        if (!self::$coverageRejectionsVerified) {
            self::assertSame(count($r::SOURCES) + count($r::MARKERS) + 10, \NativeChildCoverageEvidence::verifyRejections(
                $reports[0],
                $root,
                $r::PRODUCER,
                $scenario,
                $r::SOURCES,
                $r::MARKERS,
                [$worker],
                $worker
            ));
            self::$coverageRejectionsVerified = true;
        }
        CodeCoverage::instance()->codeCoverage()->merge($coverage);
        self::assertTrue(unlink($reports[0] . '.json'));
        self::assertTrue(unlink($reports[0]));
    }

    private function uninstallLegacy(array $extraDirectories = []): void
    {
        if ($this->database !== null && $this->schema !== '') {
            $this->database->exec('DROP DATABASE `' . $this->schema . '`');
        }
        foreach ([$this->directory, ...$extraDirectories] as $directory) {
            if ($directory === '' || !is_dir($directory)) {
                continue;
            }
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($files as $file) {
                $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($directory);
        }
    }
}
