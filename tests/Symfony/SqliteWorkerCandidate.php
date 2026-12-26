<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

require_once __DIR__ . '/NativeWorkerCandidate.php';
require_once dirname(__DIR__) . '/Helpers/PhpSource.php';

use Symfony\Component\Filesystem\Filesystem;

/**
 * Runs an unchanged bin/legacy-*.php worker where no database server is needed:
 * for what the worker itself decides, such as who may do what and which values
 * it stores. The library functions a case is about are the shipped ones; the
 * rest answers from a SQLite file or from the test's stand-ins. How MySQL and
 * MariaDB run the worker belongs in the *WorkerNativeTest classes.
 */
trait SqliteWorkerCandidate
{
    use NativeWorkerCandidate;

    /**
     * @param array<string, list<string>> $libraries the shipped functions each lib/<name>.php keeps; every library the worker loads is listed
     * @param array<string, list<string>> $bootstrap shipped functions, by file, that a worker's bootstrap loads
     * @param string $standIns PHP source of the functions the test answers for
     */
    protected static function prepareSqliteCandidate(string $worker, array $libraries, array $bootstrap, string $standIns): void
    {
        $root = dirname(__DIR__, 2);
        self::$directory = (string) realpath(sys_get_temp_dir()) . '/sqlite-worker-' . bin2hex(random_bytes(8));
        self::$candidate = self::$directory;
        $filesystem = new Filesystem();
        $filesystem->mkdir([self::$candidate . '/include', self::$candidate . '/lib', self::$candidate . '/rra'], 0700);
        $shared = array_map(static fn(string $file): string => 'bin/' . basename($file), glob($root . '/bin/worker-*.php') ?: []);
        foreach (['bin/' . $worker, 'lib/data_input_worker.php', ...$shared] as $file) {
            $filesystem->copy($root . '/' . $file, self::$candidate . '/' . $file);
        }
        self::$reducedLibraries = array_map(static fn(string $library): string => "lib/$library.php", array_keys($libraries));
        foreach ($libraries as $library => $functions) {
            $filesystem->dumpFile(self::$candidate . "/lib/$library.php", "<?php\n" . self::shipped("lib/$library.php", $functions));
        }
        $shipped = '';
        foreach ($bootstrap as $file => $functions) {
            $shipped .= self::shipped($file, $functions);
        }
        $filesystem->dumpFile(
            self::$candidate . '/include/cli_check.php',
            "<?php\n\$fixtureRoot = " . var_export($root, true) . ";\n\$fixtureCandidate = dirname(__DIR__);\nrequire \$fixtureRoot . '/tests/Fixtures/sqlite-worker-bootstrap.php';\n" . $shipped . $standIns,
        );
    }

    /** @param list<string> $functions */
    protected static function shipped(string $file, array $functions): string
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/' . $file);

        return implode('', array_map(static fn(string $function): string => \test_php_function_source($source, $function) . "\n", $functions));
    }

    /** Starts the test on an empty database holding $schema. */
    protected function createSqliteDatabase(string $schema): void
    {
        $this->schema = self::$candidate . '/' . bin2hex(random_bytes(8)) . '.sqlite';
        $this->db = new \PDO('sqlite:' . $this->schema, options: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_STRINGIFY_FETCHES => true]);
        $this->db->exec($schema);
    }

    /** @return list<array<string, ?string>> */
    protected function rows(string $sql): array
    {
        return $this->db->query($sql)->fetchAll(\PDO::FETCH_ASSOC);
    }
}
