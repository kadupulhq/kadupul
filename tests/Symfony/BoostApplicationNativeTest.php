<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Process;

// The SQL splitter lives beside the data query worker test; the database job
// installs the application without its autoload-dev test namespace.
require_once __DIR__ . '/DataQueryWorkerNativeTest.php';

/**
 * Runs the unchanged Boost entry points (poller_boost.php, bin/console
 * kadupul:boost:run, a real Messenger consumer and cli/upgrade_database.php)
 * as processes, with the real include/global.php bootstrap, against a schema
 * loaded from cacti.sql and RRD files written by a real RRDtool.
 */
final class BoostApplicationNativeTest extends TestCase
{
    private const int STEP = 300;
    private const array SOURCES = [11, 12, 13, 14];

    private static ?\PDO $administrator = null;
    private static string $candidate = '';
    private static string $directory = '';
    private static string $dsn = '';
    private static string $rrdtool = '';
    private ?\PDO $db = null;
    private string $schema = '';
    private int $start = 0;

    public static function setUpBeforeClass(): void
    {
        $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
        $rrdtool = getenv('RRDTOOL_TEST_BINARY') ?: (is_executable('/usr/bin/rrdtool') ? '/usr/bin/rrdtool' : '/opt/homebrew/bin/rrdtool');
        if (!is_string($dsn) || !str_starts_with($dsn, 'mysql:') || !is_executable($rrdtool)) {
            return;
        }
        self::$dsn = $dsn;
        self::$rrdtool = $rrdtool;
        self::$administrator = new \PDO($dsn, getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root', getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: '', [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $root = dirname(__DIR__, 2);
        self::$directory = sys_get_temp_dir() . '/boost-application-' . bin2hex(random_bytes(8));
        self::$candidate = self::$directory . '/source';
        $filesystem = new Filesystem();
        $tracked = new Process(['git', 'ls-files', '-z', '--cached', '--others', '--exclude-standard'], $root);
        self::assertSame(0, $tracked->run(), $tracked->getErrorOutput());
        foreach (explode("\0", trim($tracked->getOutput(), "\0")) as $path) {
            if (is_file($root . '/' . $path) && !is_link($root . '/' . $path)) {
                $filesystem->copy($root . '/' . $path, self::$candidate . '/' . $path, true);
            }
        }
        // Composer resolves Kadupul\ classes, and so the kernel's project
        // directory, from its own location: copy the autoloader and link only
        // the packages, so bin/console and its workers stay in the candidate.
        foreach (scandir($root . '/include/vendor') ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if ($entry === 'composer') {
                $filesystem->mirror($root . '/include/vendor/composer', self::$candidate . '/include/vendor/composer');
            } elseif ($entry === 'autoload.php') {
                $filesystem->copy($root . '/include/vendor/autoload.php', self::$candidate . '/include/vendor/autoload.php', true);
            } elseif (!file_exists(self::$candidate . '/include/vendor/' . $entry)) {
                $filesystem->symlink($root . '/include/vendor/' . $entry, self::$candidate . '/include/vendor/' . $entry);
            }
        }
        $filesystem->mkdir([self::$candidate . '/log', self::$candidate . '/cache', self::$candidate . '/rra', self::$candidate . '/var'], 0755);
        $filesystem->copy(self::$candidate . '/tests/Fixtures/boost-application-runtime-config.php', self::$candidate . '/include/config.php', true);
        // While the marker exists, an update pipe performs its first command
        // with the real RRDtool, acknowledges it, records its pid and then
        // holds, so a run can be killed after one source was written.
        $real = escapeshellarg($rrdtool);
        $held = escapeshellarg(self::$directory . '/held');
        file_put_contents(self::$directory . '/rrdtool', "#!/bin/sh\n"
            . 'if [ "$1" = - ] && [ -f ' . escapeshellarg(self::$directory . '/hold') . " ]; then\n"
            // Pipe commands end in CRLF; the carriage return is not part of the last value.
            . "  IFS= read -r command\n"
            . "  command=\$(printf '%s' \"\$command\" | tr -d '\\r')\n"
            . "  eval \"$real \$command\" >/dev/null || exit 1\n"
            . "  echo 'OK u:0.00 s:0.00 r:0.00'\n"
            . "  echo \$\$ >> $held\n"
            . "  exec sleep 300\n"
            . "fi\n"
            . "exec $real \"\$@\"\n");
        chmod(self::$directory . '/rrdtool', 0755);
        foreach (['poller_boost.php', 'lib/boost.php', 'bin/legacy-boost-partition.php', 'bin/legacy-boost-master.php', 'install/upgrades/1_2_42.php', 'cli/upgrade_database.php'] as $path) {
            self::assertSame(hash_file('sha256', $root . '/' . $path), hash_file('sha256', self::$candidate . '/' . $path), $path);
        }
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
            self::markTestSkipped('A native MySQL/MariaDB DSN and RRDtool are required.');
        }
        $this->schema = 'kadupul_boost_app_' . bin2hex(random_bytes(8));
        self::$administrator->exec('CREATE DATABASE `' . $this->schema . '`');
        $this->db = new \PDO(
            preg_replace('/dbname=[^;]*/', '', self::$dsn) . ';dbname=' . $this->schema,
            getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root',
            getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: '',
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::MYSQL_ATTR_MULTI_STATEMENTS => true, \PDO::ATTR_STRINGIFY_FETCHES => true]
        );
        // Legacy install DDL contains historical zero timestamp defaults.
        $this->db->exec("SET SESSION sql_mode = ''");
        foreach (DataQueryWorkerNativeTest::statements((string) file_get_contents(dirname(__DIR__, 2) . '/cacti.sql')) as $statement) {
            $this->db->exec($statement);
        }
        $this->db->exec("SET SESSION sql_mode = DEFAULT");
        (new Filesystem())->remove([...glob(self::$candidate . '/rra/*') ?: [], self::$directory . '/hold', self::$directory . '/held']);
        $this->start = intdiv(time(), self::STEP) * self::STEP - 12 * self::STEP;
    }

    protected function tearDown(): void
    {
        if ($this->schema !== '') {
            self::$administrator?->exec('DROP DATABASE IF EXISTS `' . $this->schema . '`');
        }
        $this->db = null;
    }

    public function testForkedChildrenWriteEverySampleOnceThroughTheConsoleCommand(): void
    {
        $this->installSources(2, 'children');
        $this->queue(1, 3);
        // An orphaned source (no poller item) is dropped with the archive.
        $this->db->exec("INSERT INTO poller_output_boost VALUES (99, 'value', FROM_UNIXTIME({$this->start}), '1')");

        $run = $this->process(['bin/console', 'kadupul:boost:run', '--force', '--json']);
        self::assertSame(0, $run->getExitCode(), $run->getOutput() . $run->getErrorOutput());
        self::assertSame(['status' => 'ok'], json_decode(trim($run->getOutput()), true));

        $this->assertCompletedRun(2, 3);
    }

    public function testQueueModeRunsItsPartitionsThroughARealMessengerConsumer(): void
    {
        $this->installSources(2, 'queue');
        $this->queue(1, 3);
        $consumer = new Process(
            [PHP_BINARY, '-d', 'auto_prepend_file=', 'bin/console', 'messenger:consume', 'boost', '--limit=2', '--time-limit=240', '--no-interaction'],
            self::$candidate,
            $this->environment(),
            null,
            300
        );
        $consumer->start();
        try {
            $master = $this->process(['poller_boost.php', '--force']);
            self::assertSame(0, $master->getExitCode(), $master->getOutput() . $master->getErrorOutput());
            $consumer->wait();
            self::assertSame(0, $consumer->getExitCode(), $consumer->getOutput() . $consumer->getErrorOutput());
        } finally {
            $consumer->stop(5);
        }

        $this->assertCompletedRun(2, 3);
        self::assertSame('0', $this->db->query('SELECT COUNT(*) FROM kadupul_messenger_messages')->fetchColumn());
    }

    public function testAKilledRunKeepsItsArchivesAndTheNextRunWritesEverySample(): void
    {
        $this->installSources(2, 'children', self::$directory . '/rrdtool');
        $this->queue(1, 2);
        touch(self::$directory . '/hold');

        $master = new Process([PHP_BINARY, '-d', 'auto_prepend_file=', 'poller_boost.php', '--force'], self::$candidate, $this->environment(), null, 300);
        $master->start();
        $pids = [];
        try {
            $deadline = microtime(true) + 120;
            while (!is_file(self::$directory . '/held') && $master->isRunning() && microtime(true) < $deadline) {
                usleep(100000);
            }
            self::assertFileExists(self::$directory . '/held', $master->getOutput() . $master->getErrorOutput());
            // The run has claimed its archives and a child wrote one source: kill every Boost process.
            $pids = $this->db->query("SELECT pid FROM processes WHERE tasktype = 'boost'")->fetchAll(\PDO::FETCH_COLUMN);
            self::assertNotEmpty($pids);
        } finally {
            // The master's whole tree (children it has not registered yet
            // included), the registered Boost processes and every holding
            // wrapper, also when an assertion failed. The hold stays until
            // they are gone, so no late child writes its sources.
            $victims = [...$this->processTree((int) $master->getPid()), ...array_map('intval', $pids)];
            if (is_file(self::$directory . '/held')) {
                $victims = [...$victims, ...array_map('intval', file(self::$directory . '/held', FILE_IGNORE_NEW_LINES) ?: [])];
            }
            $victims = array_values(array_unique(array_filter($victims, static fn(int $pid): bool => $pid > 0)));
            foreach ($victims as $pid) {
                posix_kill($pid, SIGKILL);
            }
            try {
                $master->wait();
            } catch (ProcessSignaledException) {
                // The master was one of the processes killed.
            }
            $deadline = microtime(true) + 10;
            while (array_filter($victims, static fn(int $pid): bool => posix_kill($pid, 0)) !== [] && microtime(true) < $deadline) {
                usleep(50000);
            }
            unlink(self::$directory . '/hold');
        }
        // Each child wrote at most its first source before it was held.
        $written = $this->sourcesWritten();
        self::assertGreaterThanOrEqual(1, $written);
        self::assertLessThan(count(self::SOURCES), $written);

        $retained = $this->archives();
        self::assertCount(1, $retained);
        // The assignment survives the kill; workers delete none of it.
        self::assertSame((string) count(self::SOURCES), $this->db->query('SELECT COUNT(*) FROM poller_output_boost_local_data_ids')->fetchColumn());
        self::assertStringStartsWith('running', $this->setting('boost_poller_status'));

        // New samples arrive before the next run, which claims the retained archive and a new rotation.
        $this->queue(3, 3);
        $rerun = $this->process(['poller_boost.php', '--force']);
        self::assertSame(0, $rerun->getExitCode(), $rerun->getOutput() . $rerun->getErrorOutput());
        // The written source's samples are sent again and RRDtool skips them, so only the stored values are exact.
        $this->assertCompletedRun(2, 3, false);
    }

    public function testABacklogLargerThanOneRunsBudgetDrainsAcrossConsecutiveRuns(): void
    {
        $this->installSources(2, 'children');
        // One step of every source is exactly one run's row budget.
        $this->db->exec("REPLACE INTO settings (name, value) VALUES ('boost_rrd_update_max_records', '" . count(self::SOURCES) . "')");
        // Three archives retained by earlier runs, oldest first, and a fourth step still live.
        // Rotation copies the shipped zero timestamp default, as the legacy session mode allows.
        $this->db->exec("SET SESSION sql_mode = ''");
        foreach ([1, 2, 3] as $step) {
            $this->queue($step, $step);
            $archive = 'poller_output_boost_arch_' . (1600000000 + $step);
            $this->db->exec('RENAME TABLE poller_output_boost TO ' . $archive);
            $this->db->exec('CREATE TABLE poller_output_boost LIKE ' . $archive);
        }
        $this->db->exec('SET SESSION sql_mode = DEFAULT');
        $this->queue(4, 4);

        foreach ([1, 2, 3, 4] as $run) {
            $master = $this->process(['poller_boost.php', '--force']);
            self::assertSame(0, $master->getExitCode(), 'run ' . $run . ': ' . $master->getOutput() . $master->getErrorOutput());
            self::assertStringStartsWith('complete', $this->setting('boost_poller_status'), 'run ' . $run);
            // The run claimed one table: it wrote one sample per source, and only that step.
            $written = array_sum(array_map('intval', $this->db->query('SELECT status FROM poller_output_boost_processes')->fetchAll(\PDO::FETCH_COLUMN)));
            self::assertSame(count(self::SOURCES), $written, 'run ' . $run);
            $queued = 0;
            foreach ($this->archives() as $archive) {
                $queued += (int) $this->db->query('SELECT COUNT(*) FROM `' . $archive . '`')->fetchColumn();
            }
            self::assertSame(count(self::SOURCES) * (4 - $run), $queued, 'rows left after run ' . $run);
            foreach (self::SOURCES as $id) {
                $expected = [];
                foreach (range(1, $run) as $step) {
                    $expected[$this->start + $step * self::STEP] = (float) $this->value($id, $step);
                }
                self::assertSame($expected, $this->stored($id, $run), 'source ' . $id . ' after run ' . $run);
            }
        }

        // Later rotations of the empty live table are claimed together and dropped.
        self::assertNotSame([], $this->archives());
        $master = $this->process(['poller_boost.php', '--force']);
        self::assertSame(0, $master->getExitCode(), $master->getOutput() . $master->getErrorOutput());
        self::assertSame([], $this->archives());
        foreach (self::SOURCES as $id) {
            self::assertCount(4, $this->stored($id, 4));
        }
    }

    public function testTheCliUpgradeConvertsAMemoryAssignmentTableAndKeepsItsRows(): void
    {
        $this->db->exec("DROP TABLE poller_output_boost_local_data_ids;
            CREATE TABLE poller_output_boost_local_data_ids (
              local_data_id int(10) unsigned NOT NULL default '0',
              process_handler int(10) unsigned DEFAULT '0',
              PRIMARY KEY (local_data_id),
              KEY process_handler (process_handler)
            ) ENGINE=MEMORY;
            INSERT INTO poller_output_boost_local_data_ids VALUES (7, 1), (8, NULL), (9, 2);
            UPDATE version SET cacti = '1.2.41'");

        $upgrade = $this->process(['cli/upgrade_database.php']);
        self::assertSame(0, $upgrade->getExitCode(), $upgrade->getOutput() . $upgrade->getErrorOutput());
        self::assertSame('1.2.43', $this->db->query('SELECT cacti FROM version')->fetchColumn());
        self::assertSame(['InnoDB'], $this->db->query("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'poller_output_boost_local_data_ids'")->fetchAll(\PDO::FETCH_COLUMN));
        self::assertSame(['process_handler', 'local_data_id'], $this->db->query("SELECT COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'poller_output_boost_local_data_ids' AND INDEX_NAME = 'PRIMARY' ORDER BY SEQ_IN_INDEX")->fetchAll(\PDO::FETCH_COLUMN));
        self::assertSame(['7' => '1', '8' => '0', '9' => '2'], $this->db->query('SELECT local_data_id, process_handler FROM poller_output_boost_local_data_ids ORDER BY local_data_id')->fetchAll(\PDO::FETCH_KEY_PAIR));

        $again = $this->process(['cli/upgrade_database.php']);
        self::assertSame(0, $again->getExitCode(), $again->getOutput() . $again->getErrorOutput());
        self::assertStringContainsString('already up to date', $again->getOutput());
    }

    public function testTheCliUpgradeStopsOnAnUnrecognisedTableWithoutWritingTheVersion(): void
    {
        $this->db->exec("ALTER TABLE poller_output_boost_local_data_ids ENGINE=MEMORY, DROP PRIMARY KEY, ADD PRIMARY KEY (process_handler);
            INSERT INTO poller_output_boost_local_data_ids VALUES (7, 1), (8, 2);
            UPDATE version SET cacti = '1.2.41'");

        $upgrade = $this->process(['cli/upgrade_database.php']);
        self::assertNotSame(0, $upgrade->getExitCode(), $upgrade->getOutput());
        self::assertStringContainsString('poller_output_boost_local_data_ids', $upgrade->getOutput() . $upgrade->getErrorOutput());
        self::assertSame('1.2.41', $this->db->query('SELECT cacti FROM version')->fetchColumn());
        self::assertSame(['7' => '1', '8' => '2'], $this->db->query('SELECT local_data_id, process_handler FROM poller_output_boost_local_data_ids ORDER BY local_data_id')->fetchAll(\PDO::FETCH_KEY_PAIR));
    }

    /** Graphed data sources without a template, with poller items and real RRD files. */
    private function installSources(int $partitions, string $mode, ?string $rrdtool = null): void
    {
        foreach (self::SOURCES as $id) {
            $path = self::$candidate . '/rra/source_' . $id . '.rrd';
            $create = new Process([self::$rrdtool, 'create', $path, '--start', (string) $this->start, '--step', (string) self::STEP, 'DS:value:GAUGE:600:U:U', 'RRA:LAST:0.5:1:100']);
            self::assertSame(0, $create->run(), $create->getErrorOutput());
            $this->db->exec("INSERT INTO data_local (id, data_template_id, host_id) VALUES ($id, 0, 0);
                INSERT INTO data_template_rrd (id, local_data_id, data_source_name) VALUES ($id, $id, 'value');
                INSERT INTO graph_templates_item (local_graph_id, task_item_id) VALUES ($id, $id);
                INSERT INTO poller_item (local_data_id, poller_id, host_id, action, rrd_name, rrd_path, arg1) VALUES ($id, 1, 0, 1, 'value', " . $this->db->quote($path) . ", '')");
        }
        $settings = [
            'boost_rrd_update_enable' => 'on',
            'boost_rrd_update_interval' => '30',
            'boost_rrd_update_max_runtime' => '60',
            'boost_parallel' => (string) $partitions,
            'boost_processing_mode' => $mode,
            'path_rrdtool' => $rrdtool ?? self::$rrdtool,
            'rrdtool_version' => $this->rrdtoolVersion(),
            'path_php_binary' => PHP_BINARY,
        ];
        $insert = $this->db->prepare('REPLACE INTO settings (name, value) VALUES (?, ?)');
        foreach ($settings as $name => $value) {
            $insert->execute([$name, $value]);
        }
    }

    /** Queue one sample per source for each step from $first to $last. */
    private function queue(int $first, int $last): void
    {
        $insert = $this->db->prepare("INSERT INTO poller_output_boost (local_data_id, rrd_name, time, output) VALUES (?, 'value', FROM_UNIXTIME(?), ?)");
        foreach (self::SOURCES as $id) {
            foreach (range($first, $last) as $step) {
                $insert->execute([$id, $this->start + $step * self::STEP, (string) $this->value($id, $step)]);
            }
        }
    }

    private function value(int $id, int $step): int
    {
        return $id * 100 + $step;
    }

    private function assertCompletedRun(int $partitions, int $steps, bool $exactUpdates = true): void
    {
        self::assertStringStartsWith('complete', $this->setting('boost_poller_status'));
        self::assertSame([], $this->archives());
        self::assertSame('0', $this->db->query('SELECT COUNT(*) FROM poller_output_boost')->fetchColumn());
        self::assertSame('0', $this->db->query('SELECT COUNT(*) FROM poller_output_boost_local_data_ids')->fetchColumn());
        $statuses = $this->db->query('SELECT run_id, process_handler, status FROM poller_output_boost_processes ORDER BY process_handler')->fetchAll(\PDO::FETCH_NUM);
        self::assertCount($partitions, $statuses);
        self::assertCount(1, array_unique(array_column($statuses, 0)));
        $written = array_sum(array_map('intval', array_column($statuses, 2)));
        if (!$exactUpdates) {
            self::assertGreaterThan(0, $written);
        } else {
            // Each partition reports the samples it sent to RRDtool.
            self::assertSame(count(self::SOURCES) * $steps, $written);
        }
        foreach (self::SOURCES as $id) {
            $expected = [];
            foreach (range(1, $steps) as $step) {
                $expected[$this->start + $step * self::STEP] = (float) $this->value($id, $step);
            }
            self::assertSame($expected, $this->stored($id, $steps), 'source ' . $id);
        }
    }

    /** @return array<int, float> Stored values by timestamp. */
    private function stored(int $id, int $steps): array
    {
        $fetch = new Process([self::$rrdtool, 'fetch', self::$candidate . '/rra/source_' . $id . '.rrd', 'LAST', '--start', (string) $this->start, '--end', (string) ($this->start + $steps * self::STEP)]);
        self::assertSame(0, $fetch->run(), $fetch->getErrorOutput());
        $values = [];
        foreach (preg_split('/\R/', trim($fetch->getOutput())) ?: [] as $line) {
            if (preg_match('/^(\d+):\s+(\S+)$/', $line, $match) === 1 && is_numeric($match[2]) && (int) $match[1] > $this->start) {
                $values[(int) $match[1]] = (float) $match[2];
            }
        }

        return $values;
    }

    /** @return list<int> the pid and all of its descendants */
    private function processTree(int $pid): array
    {
        if ($pid <= 0) {
            return [];
        }
        $tree = [$pid];
        $children = new Process(['pgrep', '-P', (string) $pid]);
        $children->run();
        foreach (preg_split('/\s+/', trim($children->getOutput())) ?: [] as $child) {
            if (ctype_digit($child)) {
                $tree = [...$tree, ...$this->processTree((int) $child)];
            }
        }

        return $tree;
    }

    private function sourcesWritten(): int
    {
        $written = 0;
        foreach (self::SOURCES as $id) {
            $written += $this->stored($id, 2) === [] ? 0 : 1;
        }

        return $written;
    }

    /** @return list<string> */
    private function archives(): array
    {
        return $this->db->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'poller\\_output\\_boost\\_arch\\_%' ORDER BY TABLE_NAME")->fetchAll(\PDO::FETCH_COLUMN);
    }

    private function setting(string $name): string
    {
        $statement = $this->db->prepare('SELECT value FROM settings WHERE name = ?');
        $statement->execute([$name]);

        return (string) $statement->fetchColumn();
    }

    private function rrdtoolVersion(): string
    {
        $version = new Process([self::$rrdtool]);
        $version->run();
        self::assertSame(1, preg_match('/RRDtool (\d+\.\d+)/', $version->getOutput(), $match), $version->getOutput());

        return $match[1];
    }

    /** @return array<string, string> */
    private function environment(): array
    {
        return ['KADUPUL_BOOST_APP_TEST_SCHEMA' => $this->schema];
    }

    /** @param list<string> $arguments */
    private function process(array $arguments): Process
    {
        $process = new Process([PHP_BINARY, '-d', 'auto_prepend_file=', ...$arguments], self::$candidate, $this->environment(), null, 300);
        $process->run();

        return $process;
    }
}
