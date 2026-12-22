<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * What a test of an unchanged bin/legacy-*.php worker needs: a copy of the
 * checkout configured for the test server, a random schema loaded from cacti.sql
 * for each test, and the worker's one command and one marked answer.
 */
trait NativeWorkerCandidate
{
    private static ?\PDO $administrator = null;
    private static string $candidate = '';
    private static string $directory = '';
    private static string $dsn = '';
    private ?\PDO $db = null;
    private string $schema = '';

    private static function prepareCandidate(string $name, string $worker): void
    {
        $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
        if (!is_string($dsn) || !str_starts_with($dsn, 'mysql:')) {
            return;
        }
        self::$dsn = $dsn;
        self::$administrator = new \PDO($dsn, getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root', getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: '', [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $root = dirname(__DIR__, 2);
        self::$directory = sys_get_temp_dir() . '/' . $name . '-native-' . bin2hex(random_bytes(8));
        self::$candidate = self::$directory . '/source';
        $filesystem = new Filesystem();
        $tracked = new Process(['git', 'ls-files', '-z', '--cached', '--others', '--exclude-standard'], $root);
        self::assertSame(0, $tracked->run(), $tracked->getErrorOutput());
        foreach (explode("\0", trim($tracked->getOutput(), "\0")) as $path) {
            if (is_file($root . '/' . $path) && !is_link($root . '/' . $path)) {
                $filesystem->copy($root . '/' . $path, self::$candidate . '/' . $path, true);
            }
        }
        // The worker resolves include/ and lib/ through __DIR__, so they are
        // copies; the vendored classes are the same source either way.
        $filesystem->symlink($root . '/include/vendor', self::$candidate . '/include/vendor');
        $filesystem->mkdir([self::$candidate . '/log', self::$candidate . '/cache', self::$candidate . '/rra'], 0700);
        $filesystem->copy(self::$candidate . '/tests/Fixtures/native-worker-runtime-config.php', self::$candidate . '/include/config.php', true);
        self::assertSame(hash_file('sha256', $root . '/' . $worker), hash_file('sha256', self::$candidate . '/' . $worker));
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$directory !== '') {
            (new Filesystem())->remove(self::$directory);
        }
        self::$administrator = null;
    }

    private function createSchema(string $prefix): void
    {
        if (self::$administrator === null) {
            self::markTestSkipped('Native MySQL/MariaDB DSN is required.');
        }
        $this->schema = $prefix . bin2hex(random_bytes(8));
        self::$administrator->exec('CREATE DATABASE `' . $this->schema . '`');
        $this->db = new \PDO(
            rtrim((string) preg_replace('/dbname=[^;]*/', '', self::$dsn), ';') . ';dbname=' . $this->schema,
            getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root',
            getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: '',
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::MYSQL_ATTR_MULTI_STATEMENTS => true, \PDO::ATTR_STRINGIFY_FETCHES => true]
        );
        // Legacy install DDL contains historical zero timestamp defaults.
        $this->db->exec("SET SESSION sql_mode = ''");
        foreach (self::statements((string) file_get_contents(dirname(__DIR__, 2) . '/cacti.sql')) as $statement) {
            $this->db->exec($statement);
        }
    }

    protected function tearDown(): void
    {
        if ($this->schema !== '') {
            self::$administrator?->exec('DROP DATABASE IF EXISTS `' . $this->schema . '`');
        }
        $this->db = null;
    }

    /**
     * Splits an install script the way the mysql client does, honouring its
     * DELIMITER lines, which the server itself does not understand.
     *
     * @return list<string>
     */
    private static function statements(string $script): array
    {
        $statements = [];
        $delimiter = ';';
        $buffer = '';
        foreach (preg_split('/\R/', $script) ?: [] as $line) {
            if (preg_match('/^\s*DELIMITER\s+(\S+)\s*$/i', $line, $match) === 1) {
                $delimiter = $match[1];
                continue;
            }
            $buffer .= $line . "\n";
            if (str_ends_with(rtrim($line), $delimiter)) {
                $statement = trim(substr(rtrim($buffer), 0, -strlen($delimiter)));
                if ($statement !== '') {
                    $statements[] = $statement;
                }
                $buffer = '';
            }
        }
        if (trim($buffer) !== '') {
            $statements[] = trim($buffer);
        }

        return $statements;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{int, array<string, mixed>}
     */
    private function runWorker(string $worker, string $marker, int $actor, string $action, array $payload, int $id = 0, string $poller = '1'): array
    {
        $nonce = bin2hex(random_bytes(16));
        $process = new Process(
            // Warnings reach the error output, which must stay empty, whatever php.ini the host has.
            [PHP_BINARY, '-d', 'auto_prepend_file=', '-d', 'log_errors=1', '-d', 'error_log=', self::$candidate . '/' . $worker],
            self::$candidate,
            ['KADUPUL_NATIVE_WORKER_TEST_SCHEMA' => $this->schema, 'KADUPUL_NATIVE_WORKER_TEST_POLLER' => $poller],
            json_encode(['actor' => $actor, 'action' => $action, 'id' => $id, 'nonce' => $nonce, 'payload' => $payload], JSON_THROW_ON_ERROR),
            300
        );
        $process->run();
        self::assertSame('', $process->getErrorOutput());
        self::assertSame(1, preg_match('/^' . $marker . '=(\{[^\r\n]+\})\n\z/', $process->getOutput(), $match), $process->getOutput());
        $answer = json_decode($match[1], true, 32, JSON_THROW_ON_ERROR);
        self::assertSame([$actor, $action, $id, $nonce], [$answer['actor'], $answer['action'], $answer['request_id'], $answer['nonce']]);

        return [(int) $process->getExitCode(), $answer];
    }
}
