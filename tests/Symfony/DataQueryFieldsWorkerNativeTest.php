<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

require_once __DIR__ . '/ApplicationWorker.php';
require_once __DIR__ . '/UnremovableWorkerBuffer.php';

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Runs the unchanged bin/legacy-data-query-fields.php, with the real
 * include/global.php bootstrap and lib/data_query.php, against a schema loaded
 * from cacti.sql.
 */
final class DataQueryFieldsWorkerNativeTest extends TestCase
{
    use UnremovableWorkerBuffer;

    private static ?\PDO $administrator = null;
    private static string $candidate = '';
    private static string $directory = '';
    private static string $dsn = '';
    private ?\PDO $db = null;
    private string $schema = '';

    public static function setUpBeforeClass(): void
    {
        $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
        if (!is_string($dsn) || !str_starts_with($dsn, 'mysql:')) {
            return;
        }
        self::$dsn = $dsn;
        self::$administrator = new \PDO($dsn, getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root', getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: '', [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $root = dirname(__DIR__, 2);
        self::$directory = sys_get_temp_dir() . '/data-query-native-' . bin2hex(random_bytes(8));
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
        $filesystem->copy(self::$candidate . '/tests/Fixtures/data-query-runtime-config.php', self::$candidate . '/include/config.php', true);
        self::assertSame(hash_file('sha256', $root . '/bin/legacy-data-query-fields.php'), hash_file('sha256', self::$candidate . '/bin/legacy-data-query-fields.php'));
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$directory !== '') {
            (new Filesystem())->remove(self::$directory);
        }
        self::$administrator = null;
    }

    protected function setUp(): void
    {
        if (self::$administrator === null) {
            self::markTestSkipped('Native MySQL/MariaDB DSN is required.');
        }
        $this->schema = 'kadupul_data_query_' . bin2hex(random_bytes(8));
        self::$administrator->exec('CREATE DATABASE `' . $this->schema . '`');
        $this->db = new \PDO(
            preg_replace('/dbname=[^;]*/', '', self::$dsn) . ';dbname=' . $this->schema,
            getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root',
            getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: '',
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::MYSQL_ATTR_MULTI_STATEMENTS => true]
        );
        $this->db->exec("SET SESSION sql_mode = ''");
        foreach (self::statements((string) file_get_contents(dirname(__DIR__, 2) . '/cacti.sql')) as $statement) {
            $this->db->exec($statement);
        }
        $insert = $this->db->prepare('INSERT INTO snmp_query (id, hash, xml_path, name, description, graph_template_id, data_input_id) VALUES (?, ?, ?, ?, ?, 0, 2)');
        foreach ([
            [20, '<path_cacti>/resource/snmp_queries/interface.xml'],
            [21, '<path_cacti>/resource/snmp_queries/absent.xml'],
            [22, '/etc/hosts'],
            [23, '<path_cacti>/resource/snmp_queries/../../include/config.php'],
        ] as [$id, $path]) {
            $insert->execute([$id, str_repeat((string) ($id % 10), 32), $path, 'Fixture ' . $id, '']);
        }
    }

    protected function tearDown(): void
    {
        if ($this->schema !== '') {
            self::$administrator?->exec('DROP DATABASE IF EXISTS `' . $this->schema . '`');
        }
        $this->db = null;
    }

    public function testTheOutputColumnsOfAResourceXmlFileAreListed(): void
    {
        [$status, $answer] = $this->worker('{"snmp_query_id":20}');
        self::assertSame([0, 'ok', 'found'], [$status, $answer['status'], $answer['result']['xml']]);
        $fields = $answer['result']['fields'];
        // Output and input-output columns only, labelled as data_queries.php labelled them.
        self::assertSame('ifInOctets (Bytes In)', $fields['ifInOctets'] ?? null);
        self::assertSame('ifOperStatus (Status)', $fields['ifOperStatus'] ?? null);
        self::assertArrayNotHasKey('ifIndex', $fields);
        self::assertArrayNotHasKey('ifDescr', $fields);
    }

    public function testMissingAndOutsideFilesReadAsMissing(): void
    {
        foreach ([21, 22, 23, 99] as $id) {
            [$status, $answer] = $this->worker('{"snmp_query_id":' . $id . '}');
            self::assertSame([0, 'ok', ['xml' => 'missing', 'fields' => []]], [$status, $answer['status'], $answer['result']], (string) $id);
        }
    }

    public function testMalformedCommandsFail(): void
    {
        foreach (['', '[]', '{"snmp_query_id":"20"}', '{"snmp_query_id":0}', '{"snmp_query_id":20,"x":1}', '{'] as $command) {
            [$status, $answer] = $this->worker($command);
            self::assertSame([1, 'failed', []], [$status, $answer['status'], $answer['result']], $command);
        }
    }

    public function testOutputThatCannotBeDroppedLeavesNoAnswer(): void
    {
        $process = self::withUnremovableBuffer(fn(): Process => (new ApplicationWorker(self::$candidate, 'bin/legacy-data-query-fields.php'))->run('{"snmp_query_id":20}', ['KADUPUL_DATA_QUERY_TEST_SCHEMA' => $this->schema]));
        self::assertSame([1, '', ''], [$process->getExitCode(), $process->getOutput(), $process->getErrorOutput()]);
    }

    /** @return array{int, array<string, mixed>} */
    private function worker(string $command): array
    {
        $process = (new ApplicationWorker(self::$candidate, 'bin/legacy-data-query-fields.php'))->run(
            $command,
            ['KADUPUL_DATA_QUERY_TEST_SCHEMA' => $this->schema]
        );
        self::assertSame('', $process->getErrorOutput());
        self::assertSame(1, preg_match('/^KADUPUL_DATA_QUERY_FIELDS_RESULT=(\{[^\r\n]+\})\n\z/', $process->getOutput(), $match), $process->getOutput());

        return [(int) $process->getExitCode(), json_decode($match[1], true, 32, JSON_THROW_ON_ERROR)];
    }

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
}
