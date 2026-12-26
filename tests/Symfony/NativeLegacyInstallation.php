<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

require_once __DIR__ . '/ApplicationWorker.php';

use Symfony\Component\Process\Process;

/**
 * A disposable legacy installation: a fresh cacti.sql schema on the test
 * server and a temporary tree whose bootstrap, bin/ and rra/ are its own, so
 * base_path and rra_path point into it. Everything else links to the checkout.
 */
trait NativeLegacyInstallation
{
    protected ?\PDO $database = null;
    protected string $schema = '';
    protected string $directory = '';

    /** Skips the test unless KADUPUL_TEST_MYSQL_DSN names a server. */
    protected function installLegacy(string $prefix, array $workers): void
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
    protected function installationDsn(): string
    {
        return preg_replace('/;dbname=[^;]*/', '', (string) getenv('KADUPUL_TEST_MYSQL_DSN')) . ';dbname=' . $this->schema;
    }

    /** Runs PHP that the test itself wrote into the copy, which is nothing to measure. */
    protected function runProbe(string $script, string $stdin = ''): Process
    {
        $process = new Process([PHP_BINARY, '-d', 'auto_prepend_file=', $this->directory . '/bin/' . $script], $this->directory, null, $stdin, 120);
        $process->run();

        return $process;
    }

    protected function runLegacyScript(string $script, string $stdin): Process
    {
        return (new ApplicationWorker($this->directory, 'bin/' . $script))->run($stdin);
    }

    protected function requestWorkerOverHttp(string $script): string
    {
        return (new ApplicationWorker($this->directory, 'bin/' . $script))->request();
    }

    protected function uninstallLegacy(array $extraDirectories = []): void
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
