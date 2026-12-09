<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

require_once dirname(__DIR__, 3) . '/Helpers/PestCodeCoverageCompatibility.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * cli/structure_rra_paths.php reports each fatal condition with a non-zero exit
 * status. `exit -1;` is the expression `exit - 1`, which exits with status 0,
 * so a calling script could not tell a refused or failed run from a clean one.
 * Each case runs a private copy of the shipped script beside a fixture bootstrap.
 */
final class StructureRraPathsExitStatusTest extends TestCase
{
    use \PestCodeCoverageCompatibility;

    #[DataProvider('failures')]
    public function testEveryFatalConditionExitsWithItsNonZeroStatus(string $scenario, array $arguments, int $status, string $message): void
    {
        if (str_starts_with($scenario, 'chown') && posix_geteuid() === 0) {
            self::markTestSkipped('Changing ownership to root cannot fail for root.');
        }
        $root = dirname(__DIR__, 4);
        $dir = realpath(sys_get_temp_dir()) . '/structure-rra-' . bin2hex(random_bytes(8));
        foreach (['', '/cli', '/include', '/lib', '/new', '/new/1'] as $suffix) {
            self::assertTrue(mkdir($dir . $suffix, 0700));
        }
        $row = ['local_data_id' => 1, 'hash_id' => 1, 'host_id' => 1, 'data_source_path' => '<path_rra>/old.rrd', 'snmp_query_id' => 0,
            'description' => 'Fixture', 'new_data_source_path' => '<path_rra>/1/1.rrd', 'rrd_path' => $dir . '/old.rrd', 'new_rrd_path' => $dir . '/new/1/1.rrd'];
        if ($scenario === 'mkdir') {
            self::assertNotFalse(file_put_contents($dir . '/blocker', ''));
            $row['new_rrd_path'] = $dir . '/blocker/1/1.rrd';
        } elseif ($scenario === 'chown-directory') {
            $row['new_rrd_path'] = $dir . '/created/1/1.rrd';
        } elseif ($scenario === 'rename') {
            self::assertNotFalse(file_put_contents($dir . '/old.rrd', 'rrd'));
            self::assertTrue(mkdir($dir . '/new/1/1.rrd'));
        } elseif ($scenario === 'chown-file') {
            self::assertNotFalse(file_put_contents($dir . '/old.rrd', 'rrd'));
        }
        copy($root . '/cli/structure_rra_paths.php', $dir . '/cli/structure_rra_paths.php');
        file_put_contents($dir . '/lib/rrd.php', '<?php ');
        $coverage = $this->getTestResultObject()->getCodeCoverage();
        $prelude = $coverage === null ? '' : 'define("RRD_TEST_COVERAGE_DIRECTORY",' . var_export($dir, true) . ');'
            . 'define("RRD_TEST_CLI_COVERAGE_COPY",' . var_export($dir . '/cli/structure_rra_paths.php', true) . ');'
            . 'define("RRD_TEST_CLI_COVERAGE_SOURCE",' . var_export($root . '/cli/structure_rra_paths.php', true) . ');'
            . 'require ' . var_export($root . '/tests/Fixtures/rrd-process-coverage.php', true) . ';';
        // The base RRA directory is owned by root, so handing files to its owner is refused for any other user.
        $base = str_starts_with($scenario, 'chown') ? '/' : $dir;
        file_put_contents($dir . '/include/cli_check.php', '<?php ' . $prelude
            . '$config = array("base_path" => dirname(__DIR__), "poller_id" => 1, "rra_path" => ' . var_export($base, true) . ', "cacti_server_os" => "unix");'
            . 'function cacti_sizeof($value) { return is_countable($value) ? count($value) : 0; }'
            . 'define("COPYRIGHT_YEARS", "2026");'
            . 'function cacti_log(...$arguments) {} function get_cacti_cli_version() { return "fixture"; }'
            . 'function set_config_option($name, $value) {} function rrd_check_path(...$arguments) { return true; }'
            . 'function read_config_option($name) { return array("boost_rrd_update_enable" => getenv("SRP_SCENARIO") === "boost" ? "" : "on", "storage_location" => 0, "extended_paths_type" => "device", "extended_paths_hashes" => 100)[$name] ?? ""; }'
            . 'function db_fetch_assoc_prepared($sql, $params = array()) { return array(json_decode(getenv("SRP_ROW"), true)); }'
            . 'function db_fetch_cell($sql) { return 1; } function db_fetch_cell_prepared($sql, $params = array()) { return ""; }'
            . 'function db_execute_prepared($sql, $params = array()) { return true; }');

        try {
            $process = proc_open(
                array_merge([PHP_BINARY, '-d', 'pcov.directory=/', '-d', 'pcov.exclude=~/(include/vendor|tests)/~', $dir . '/cli/structure_rra_paths.php'], $arguments),
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                null,
                array_merge(getenv(), ['SRP_SCENARIO' => $scenario, 'SRP_ROW' => json_encode($row, JSON_THROW_ON_ERROR)]),
            );
            self::assertIsResource($process);
            $output = stream_get_contents($pipes[1]);
            stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            self::assertSame($status, proc_close($process), $output);
            self::assertStringContainsString($message, $output);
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

    public static function failures(): array
    {
        return [
            'booster disabled' => ['boost', ['--proceed'], 255, 'Performance Booster required'],
            'device id below one' => ['host', ['--proceed', '--host-id=0'], 255, 'you must pick on greater or equal than zero'],
            'device template id not numeric' => ['template', ['--proceed', '--host-template-id=abc'], 255, 'Device Template ID'],
            'missing proceed option' => ['proceed', [], 255, "'--proceed' Option"],
            'directory cannot be created' => ['mkdir', ['--proceed'], 255, 'Could NOT Make New Directory'],
            'new directory ownership refused' => ['chown-directory', ['--proceed'], 251, 'Could not Set Permissions for Directory'],
            'file cannot be moved' => ['rename', ['--proceed'], 253, 'Could not Move RRD File'],
            'moved file ownership refused' => ['chown-file', ['--proceed'], 250, 'Could not Set Permissions for File'],
        ];
    }
}
