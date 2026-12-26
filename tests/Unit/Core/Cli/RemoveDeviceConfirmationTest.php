<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\Unit\Core\Cli\RemoveDeviceConfirmation;

require_once dirname(__DIR__, 3) . '/Helpers/PestCodeCoverageCompatibility.php';

// cli/remove_device.php removes the selected devices with
// api_device_remove_multi(), which returns nothing, and reports success or
// failure from the message state the call leaves behind. A private copy of the
// shipped script runs beside stand-in libraries.

test('removal reports the message state and passes every requested id', function (array $arguments, bool $failed, int $status, string $message, ?array $removed): void {
    $root = dirname(__DIR__, 4);
    $dir = realpath(sys_get_temp_dir()) . '/remove-device-' . bin2hex(random_bytes(8));
    foreach (['', '/cli', '/include', '/lib'] as $suffix) {
        expect(mkdir($dir . $suffix, 0700))->toBeTrue();
    }
    copy($root . '/cli/remove_device.php', $dir . '/cli/remove_device.php');
    foreach (['api_automation_tools', 'api_data_source', 'api_device', 'api_graph', 'data_query', 'snmp', 'poller', 'utility'] as $library) {
        file_put_contents($dir . '/lib/' . $library . '.php', '<?php ');
    }
    $coverage = $this->getTestResultObject()->getCodeCoverage();
    $prelude = $coverage === null ? '' : 'define("RRD_TEST_COVERAGE_DIRECTORY",' . var_export($dir, true) . ');'
        . 'define("RRD_TEST_CLI_COVERAGE_COPY",' . var_export($dir . '/cli/remove_device.php', true) . ');'
        . 'define("RRD_TEST_CLI_COVERAGE_SOURCE",' . var_export($root . '/cli/remove_device.php', true) . ');'
        . 'require ' . var_export($root . '/tests/Fixtures/rrd-process-coverage.php', true) . ';';
    file_put_contents($dir . '/include/cli_check.php', '<?php ' . $prelude
        . '$config = array("base_path" => dirname(__DIR__), "poller_id" => 1); define("COPYRIGHT_YEARS", "2026");'
        . 'function cacti_sizeof($value) { return is_countable($value) ? count($value) : 0; }'
        . 'function cacti_log(...$arguments) {} function get_cacti_cli_version() { return "fixture"; }'
        . 'function getHostsByDescription() { return array(); } function getAddresses() { return array(); }'
        . 'function db_fetch_assoc($sql) { return array(array("id" => 7, "hostname" => "a.example", "description" => "A"), array("id" => 9, "hostname" => "b.example", "description" => "B")); }'
        . 'function api_device_remove_multi($ids) { echo "REMOVED:" . json_encode(array_values($ids)) . "\n"; }'
        . 'function is_error_message() { return getenv("REMOVE_DEVICE_FAILED") === "1"; }');
    try {
        $process = proc_open(
            array_merge([PHP_BINARY, '-d', 'pcov.directory=/', '-d', 'pcov.exclude=~/(include/vendor|tests)/~', $dir . '/cli/remove_device.php'], $arguments),
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            array_merge(getenv(), ['REMOVE_DEVICE_FAILED' => $failed ? '1' : '0']),
        );
        expect($process)->toBeResource();
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        expect(proc_close($process))->toBe($status, $output . $error)
            ->and($output)->toContain($message);
        if ($removed === null) {
            expect($output)->not->toContain('REMOVED:');
        } else {
            expect($output)->toContain('REMOVED:' . json_encode($removed));
        }
        if ($coverage !== null) {
            $reports = glob($dir . '/*.coverage');
            expect($reports)->toHaveCount(1);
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
})->with('outcomes');

dataset('outcomes', function (): array {
    return [
        'confirmed removal succeeds' => [['--id=7,9', '--confirm'], false, 0, 'Success - removed device-ids: 7, 9', ['7', '9']],
        'failed removal exits with an error' => [['--id=7,9', '--confirm'], true, 1, 'ERROR: Failed to remove devices', ['7', '9']],
        'without --confirm nothing is removed' => [['--id=7'], false, 0, 'Please use --confirm to remove these devices', null],
    ];
});
