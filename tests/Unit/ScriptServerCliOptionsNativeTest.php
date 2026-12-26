<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\Unit\ScriptServerCliOptionsNative;

require_once dirname(__DIR__, 1) . '/Helpers/PestCodeCoverageCompatibility.php';

test('actual cli option dispatch', function (array $arguments, string $expected): void {
    $root = dirname(__DIR__, 2);
    $directory = sys_get_temp_dir() . '/script-server-options-' . bin2hex(random_bytes(8));
    mkdir($directory . '/include', 0700, true);
    $copy = $directory . '/script_server.php';
    copy($root . '/script_server.php', $copy);
    file_put_contents($directory . '/include/cli_check.php', <<<'BOOT'
<?php
$config = ['cacti_server_os' => 'unix'];
define('POLLER_VERBOSITY_DEBUG', 5);
define('POLLER_VERBOSITY_HIGH', 3);
define('COPYRIGHT_YEARS', '2004-2026');
function cacti_log(...$arguments) {}
function read_config_option($name) { return 300; }
function get_cacti_version() { return 'fixture-version'; }
function db_close() { file_put_contents(__DIR__ . '/closed', 'closed'); }
file_put_contents(__DIR__ . '/state.json', json_encode(['environ' => $environ, 'poller' => $poller_id, 'mode' => $conn_mode]));
BOOT);
    $coverage = $this->getTestResultObject()->getCodeCoverage();
    $command = [PHP_BINARY, '-d', 'error_reporting=24575', '-d', 'opcache.jit=0', '-d', 'opcache.jit_buffer_size=0', '-d', 'pcov.directory=/'];
    if ($coverage !== null) {
        file_put_contents($directory . '/coverage.php', '<?php define("RRD_TEST_COVERAGE_DIRECTORY", __DIR__); define("RRD_TEST_CLI_COVERAGE_COPY", ' . var_export($copy, true) . '); define("RRD_TEST_CLI_COVERAGE_SOURCE", ' . var_export($root . '/script_server.php', true) . '); require ' . var_export($root . '/tests/Fixtures/rrd-process-coverage.php', true) . ';');
        $command[] = '-d';
        $command[] = 'auto_prepend_file=' . $directory . '/coverage.php';
    }
    try {
        $process = proc_open(array_merge($command, [$copy], $arguments), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $directory, getenv());
        expect($process)->toBeResource();
        fwrite($pipes[0], "quit\n");
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        expect(proc_close($process))->toBe(0, $output . $error)
            ->and($error)->toBe('');
        if ($expected === 'help' || $expected === 'version') {
            expect($output)->toStartWith('Kadupul Script Server, Version fixture-version ')
                ->not->toContain('has Started')
                ->and(str_contains($output, 'usage: script_server.php [environ poller_id]'))->toBe($expected === 'help');
            if ($expected === 'help') {
                expect($output)->toContain("'realtime', and 'other'");
            }
            expect($directory . '/include/closed')->not->toBeFile();
        } else {
            expect($output)->toBe('PHP Script Server has Started - Parent is ' . $expected . "\nPHP Script Server Shutdown request received, exiting\n");
            $state = json_decode(file_get_contents($directory . '/include/state.json'), true, flags: JSON_THROW_ON_ERROR);
            expect($state['environ'])->toBe($expected)
                ->and($state['mode'])->toBe('online')
                ->and($directory . '/include/closed')->toBeFile();
        }
        if ($coverage !== null) {
            $reports = glob($directory . '/*.coverage');
            expect($reports)->toHaveCount(1);
            $coverage->merge(unserialize(file_get_contents($reports[0])));
        }
    } finally {
        foreach (glob($directory . '/include/*') as $file) {
            unlink($file);
        }
        rmdir($directory . '/include');
        foreach (glob($directory . '/*') as $file) {
            unlink($file);
        }
        rmdir($directory);
    }
})->with('arguments');

test('actual protocol uses configured roots and rejects unsupported files before including', function (): void {
    $root = dirname(__DIR__, 2);
    $directory = sys_get_temp_dir() . '/script-server-roots-' . bin2hex(random_bytes(8));
    foreach (['install/include', 'install/scripts/directory', 'install/plugins/test/scripts', 'install/lib', 'configured'] as $path) {
        mkdir($directory . '/' . $path, 0700, true);
    }
    $copy = $directory . '/install/script_server.php';
    copy($root . '/script_server.php', $copy);
    file_put_contents($directory . '/install/include/cli_check.php', <<<'BOOT'
<?php
$config = ['cacti_server_os' => 'unix', 'base_path' => dirname(__DIR__), 'scripts_path' => dirname(__DIR__, 2) . '/configured-link'];
define('POLLER_VERBOSITY_DEBUG', 5);
define('POLLER_VERBOSITY_HIGH', 3);
define('COPYRIGHT_YEARS', '2004-2026');
function cacti_log($message, ...$arguments) { file_put_contents(__DIR__ . '/protocol.log', $message . "\n", FILE_APPEND); }
function read_config_option($name) { return 300; }
function get_cacti_version() { return 'fixture-version'; }
function db_close() {}
BOOT);
    file_put_contents($directory . '/install/scripts/main.php', '<?php function ss_main() { return "main"; }');
    file_put_contents($directory . '/configured/custom.php', '<?php function ss_custom() { return "custom"; }');
    file_put_contents($directory . '/install/plugins/test/scripts/plugin.php', '<?php function ss_plugin() { return "plugin"; }');
    file_put_contents($directory . '/install/lib/outside.php', '<?php file_put_contents(__DIR__ . "/included", "unexpected"); function ss_outside() { return "outside"; }');
    file_put_contents($directory . '/install/scripts/nonphp.sh', '<?php file_put_contents(__DIR__ . "/included", "unexpected"); function ss_nonphp() { return "nonphp"; }');
    symlink($directory . '/configured', $directory . '/configured-link');
    symlink($directory . '/install/lib/outside.php', $directory . '/install/scripts/escape.php');
    $requests = [
        '/scripts/main.php ss_main',
        '/scripts/main.php ss_main',
        '/plugins/test/scripts/plugin.php ss_plugin',
        '/lib/outside.php ss_outside',
        '/scripts ss_main',
        '/scripts/directory ss_main',
        '/scripts/nonphp.sh ss_nonphp',
        '/scripts/escape.php ss_outside',
        '/scripts/missing.php ss_main',
        '/scripts/main.php ss_plugin',
        '/scripts/main.php strlen text',
    ];
    $requests = array_map(static fn($request) => $directory . '/install' . $request, $requests);
    array_splice($requests, 2, 0, [$directory . '/configured-link/custom.php ss_custom']);
    $coverage = $this->getTestResultObject()->getCodeCoverage();
    $command = [PHP_BINARY, '-d', 'error_reporting=24575', '-d', 'pcov.directory=/'];
    if ($coverage !== null) {
        $prelude = $directory . '/coverage.php';
        file_put_contents($prelude, '<?php define("RRD_TEST_COVERAGE_DIRECTORY", ' . var_export($directory, true)
            . '); define("RRD_TEST_CLI_COVERAGE_COPY", ' . var_export($copy, true)
            . '); define("RRD_TEST_CLI_COVERAGE_SOURCE", ' . var_export($root . '/script_server.php', true)
            . '); require ' . var_export($root . '/tests/Fixtures/rrd-process-coverage.php', true) . ';');
        $command = [...$command, '-d', 'auto_prepend_file=' . $prelude];
    }
    try {
        $process = proc_open([...$command, $copy], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $directory . '/install', getenv());
        expect($process)->toBeResource();
        fwrite($pipes[0], implode("\n", [...$requests, 'quit']) . "\n");
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        expect(proc_close($process))->toBe(0, $output . $error)
            ->and($error)->toBe('')
            ->and($output)->toBe("PHP Script Server has Started - Parent is cmd\nmain\nmain\ncustom\nplugin\n" . str_repeat("U\n", 8))
            ->and($directory . '/install/scripts/included')->not->toBeFile()
            ->and($directory . '/install/lib/included')->not->toBeFile();
        $log = file_get_contents($directory . '/install/include/protocol.log');
        expect(substr_count($log, 'resolves outside scripts directory. Rejected.'))->toBe(3)
            ->and($log)->toContain('PHP Script File to be included, does not exist')
            ->toContain('requires a PHP script file. Rejected.')
            ->toContain('was not defined by script file')
            ->toContain('Refusing to dispatch PHP internal function');
        if ($coverage !== null) {
            $reports = glob($directory . '/*.coverage');
            expect($reports)->toHaveCount(1);
            $coverage->merge(unserialize(file_get_contents($reports[0])));
        }
    } finally {
        $remove = static function ($path) use (&$remove): void {
            if (is_link($path) || is_file($path)) {
                unlink($path);
            } elseif (is_dir($path)) {
                foreach (array_diff(scandir($path), ['.', '..']) as $entry) {
                    $remove($path . '/' . $entry);
                }
                rmdir($path);
            }
        };
        $remove($directory);
    }
});

dataset('arguments', function (): array {
    return [
        [['--environ=spine'], 'spine'],
        [['--environ=realtime', '--poller=1'], 'realtime'],
        [['--environ=cmd', '--poller=1', '--mode=online'], 'cmd'],
        [['--environ=other'], 'other'],
        [['--environ'], 'cmd'],
        [['--environ='], 'cmd'],
        [['--environ', 'spine'], 'cmd'],
        [['--environ=spine', '--environ=realtime'], 'cmd'],
        [['--environ=unknown'], 'cmd'],
        [['--environ=spine', '--environ='], 'cmd'],
        [['--environ=', '--environ=spine'], 'cmd'],
        [['--environ', '--environ=spine'], 'cmd'],
        [['--environ=spine', '--', '--environ='], 'spine'],
        [['--', '--environ='], 'other'],
        [['spine', '1'], 'spine'],
        [['--version'], 'version'],
        [['-v'], 'version'],
        [['-V'], 'version'],
        [['--help'], 'help'],
        [['-h'], 'help'],
        [['-H'], 'help'],
        [['-h', '-v'], 'help'],
    ];
});
