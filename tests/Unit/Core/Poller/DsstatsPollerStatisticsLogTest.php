<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

require_once dirname(__DIR__, 3) . '/Helpers/PestCodeCoverageCompatibility.php';

use PHPUnit\Framework\TestCase;

/**
 * poller_dsstats.php logs its timing after the hourly, daily and major
 * roll-ups. dsstats_log_statistics() takes the roll-up name only; the hourly
 * and daily calls also passed the process type, which the function ignores.
 * A forced master run executes all three calls against stand-in libraries, and
 * the stand-in rejects any call that carries more than the name.
 */
final class DsstatsPollerStatisticsLogTest extends TestCase
{
    use \PestCodeCoverageCompatibility;

    public function testForcedMasterRunLogsEachRollupWithOnlyItsName(): void
    {
        $root = dirname(__DIR__, 4);
        $dir = realpath(sys_get_temp_dir()) . '/dsstats-poller-' . bin2hex(random_bytes(8));
        foreach (['', '/include', '/lib'] as $suffix) {
            self::assertTrue(mkdir($dir . $suffix, 0700));
        }
        copy($root . '/poller_dsstats.php', $dir . '/poller_dsstats.php');
        file_put_contents($dir . '/lib/rrd.php', '<?php ');
        file_put_contents($dir . '/lib/poller.php', '<?php ');
        file_put_contents($dir . '/lib/dsstats.php', '<?php '
            . 'function dsstats_memory_limit() {} function dsstats_debug($message) {}'
            . 'function dsstats_launch_children($type) { $GLOBALS["events"][] = "launch:" . $type; }'
            . 'function dsstats_processes_running($type) { return 0; }'
            . 'function dsstats_log_statistics() { if (func_num_args() !== 1) { throw new LogicException("dsstats_log_statistics takes the roll-up name only"); } $GLOBALS["events"][] = "log:" . func_get_arg(0); }');
        $coverage = $this->getTestResultObject()->getCodeCoverage();
        $prelude = $coverage === null ? '' : 'define("RRD_TEST_COVERAGE_DIRECTORY",' . var_export($dir, true) . ');'
            . 'define("RRD_TEST_CLI_COVERAGE_COPY",' . var_export($dir . '/poller_dsstats.php', true) . ');'
            . 'define("RRD_TEST_CLI_COVERAGE_SOURCE",' . var_export($root . '/poller_dsstats.php', true) . ');'
            . 'require ' . var_export($root . '/tests/Fixtures/rrd-process-coverage.php', true) . ';';
        file_put_contents($dir . '/include/cli_check.php', '<?php ' . $prelude
            . '$config = array("base_path" => dirname(__DIR__)); $GLOBALS["events"] = array();'
            . 'function cacti_sizeof($value) { return is_countable($value) ? count($value) : 0; }'
            . 'function cacti_log(...$arguments) {} function get_cacti_version() { return "fixture"; }'
            . 'function read_config_option($name) { return array("dsstats_hourly_duration" => 60, "dsstats_major_update_time" => "00:00:00", "dsstats_daily_interval" => 60, "boost_rrd_update_enable" => "")[$name] ?? ""; }'
            . 'function set_config_option($name, $value) {}'
            . 'function db_fetch_cell_prepared($sql, $params = array()) { return 0; } function db_execute_prepared($sql, $params = array()) { return true; } function db_execute($sql) { return true; }'
            . 'function register_process_start(...$arguments) { return true; } function unregister_process(...$arguments) {}'
            . 'register_shutdown_function(function () { echo "EVENTS:" . json_encode($GLOBALS["events"]); });');

        try {
            $process = proc_open(
                [PHP_BINARY, '-d', 'pcov.directory=/', '-d', 'pcov.exclude=~/(include/vendor|tests)/~', $dir . '/poller_dsstats.php', '--type=pmaster', '--force'],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
            );
            self::assertIsResource($process);
            $output = stream_get_contents($pipes[1]);
            $error = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            self::assertSame(0, proc_close($process), $output . $error);
            self::assertStringContainsString('EVENTS:["log:HOURLY","launch:pmaster","log:DAILY","launch:dmaster","log:MAJOR"]', $output);
            if ($coverage !== null) {
                $reports = glob($dir . '/*.coverage');
                self::assertCount(1, $reports);
                $coverage->merge(unserialize(file_get_contents($reports[0])));
            }
        } finally {
            $remove = static function (string $path) use (&$remove): void {
                if (is_dir($path) && !is_link($path)) {
                    array_map($remove, glob($path . '/{,.}[!.]*', GLOB_BRACE) ?: []);
                    rmdir($path);
                } elseif (file_exists($path) || is_link($path)) {
                    unlink($path);
                }
            };
            $remove($dir);
        }
    }
}
