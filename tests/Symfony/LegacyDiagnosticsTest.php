<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

use Symfony\Component\Process\Process;

/**
 * Run real legacy libraries in a child PHP with every diagnostic on. A
 * deprecation reaches stderr, so an empty stderr proves the path has none.
 *
 * @return array{0: mixed, 1: string}
 */
function legacyDiagnosticsRun(string $program, string ...$arguments): array
{
    $boot = <<<'BOOT'
        $root = $argv[1];
        $config = ['base_path' => $root, 'library_path' => $root . '/lib', 'poller_id' => 1, 'connection' => 'online', 'cacti_server_os' => 'unix', 'is_web' => false];
        $options = [];
        $logs = [];
        require $root . '/include/global_constants.php';
        function read_config_option($name, $force = false) { return $GLOBALS['options'][$name] ?? ''; }
        function set_config_option(...$arguments) {}
        function cacti_log($string, $output = false, $environ = 'CMDPHP', $level = 0) { $GLOBALS['logs'][] = $string; }
        function cacti_debug_backtrace(...$arguments) {}
        function cacti_sizeof($value) { return is_array($value) ? count($value) : 0; }
        function cacti_escapeshellarg($value, ...$rest) { return escapeshellarg($value); }
        function __($text, ...$arguments) { return $arguments === [] ? $text : vsprintf($text, $arguments); }
        function db_fetch_assoc(...$arguments) { return []; }
        function db_fetch_row(...$arguments) { return ['Value' => '1048576']; }
        function db_execute(...$arguments) { return true; }
        function db_execute_prepared(...$arguments) { return false; }
        function db_table_exists($table) { return false; }
        function set_default_action() {}
        function get_request_var($name) { return ''; }
        function outer_handler() { return false; }
        function handler_now() { $handler = set_error_handler('outer_handler'); restore_error_handler(); return $handler; }
        BOOT;
    // This directory has no php.ini, so the child runs without one wherever the suite runs.
    $process = new Process([PHP_BINARY, '-c', __DIR__, '-d', 'error_reporting=-1', '-d', 'display_errors=stderr', '-d', 'log_errors=0', '-r', $boot . $program, dirname(__DIR__, 2), ...$arguments]);
    $process->mustRun();

    return [json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR), $process->getErrorOutput()];
}

test('polling and Boost helpers leave the error state of the caller alone', function (string $file, string $call): void {
    [$result, $error] = legacyDiagnosticsRun(<<<'CHILD'

        [, , $file, $call] = $argv;
        require $root . '/' . $file;
        set_error_handler('outer_handler');
        $data = [];
        $call($data);
        $call($data);
        echo json_encode([error_reporting(), handler_now()]);
        CHILD, $file, $call);

    expect($error)->toBe('')->and($result)->toBe([-1, 'outer_handler']);
})->with([
    'data source statistics' => ['lib/dsstats.php', 'dsstats_poller_output'],
    'data source checks' => ['lib/dsdebug.php', 'dsdebug_poller_output'],
    'data source check summary without its table' => ['lib/dsdebug.php', 'dsdebug_poller_bottom'],
    'Boost graph options' => ['lib/boost.php', 'boost_prep_graph_array'],
]);

test('the Boost state check does not touch the error handler of the caller', function (): void {
    [$result, $error] = legacyDiagnosticsRun(<<<'CHILD'

        require $root . '/lib/boost.php';
        set_error_handler('outer_handler');
        echo json_encode([boost_check_correct_enabled(), handler_now()]);
        CHILD);
    expect($error)->toBe('')->and($result)->toBe([false, 'outer_handler']);
});

test('the error handlers label a deprecation', function (string $file, string $handler): void {
    [$result, $error] = legacyDiagnosticsRun(<<<'CHILD'

        $options['log_verbosity'] = POLLER_VERBOSITY_DEBUG;
        require $root . '/' . $argv[2];
        $argv[3](E_DEPRECATED, 'old call', 'example.php', 7);
        $argv[3](E_USER_DEPRECATED, 'old call', 'example.php', 7);
        echo json_encode($logs);
        CHILD, $file, $handler);
    expect($error)->toBe('')->and($result)->toHaveCount(2)
        ->and($result[0])->toContain("TYPE:'Deprecated Warning'")
        ->and($result[1])->toContain("TYPE:'User Deprecated Warning'");
})->with([
    'statistics' => ['lib/dsstats.php', 'dsstats_error_handler'],
    'checks' => ['lib/dsdebug.php', 'dsdebug_error_handler'],
    'Boost' => ['lib/boost.php', 'boost_error_handler'],
]);

test('a ping command without output is a timeout and not a deprecation', function (): void {
    $bin = sys_get_temp_dir() . '/silent-ping-' . bin2hex(random_bytes(6));
    mkdir($bin, 0700);
    foreach (['ping', 'ping6'] as $name) {
        file_put_contents($bin . '/' . $name, "#!/bin/sh\nexit 1\n");
        chmod($bin . '/' . $name, 0700);
    }
    try {
        [$result, $error] = legacyDiagnosticsRun(<<<'CHILD'

            putenv('PATH=' . $argv[2] . ':' . getenv('PATH'));
            require $root . '/lib/ping.php';
            $ping = new Net_Ping();
            $ping->host = ['hostname' => '127.0.0.1'];
            $ping->timeout = 100;
            $ping->retries = 1;
            $status = $ping->ping_icmp();
            echo json_encode([$status, $ping->ping_status]);
            CHILD, $bin);
    } finally {
        array_map(unlink(...), glob($bin . '/*') ?: []);
        rmdir($bin);
    }
    expect($error)->toBe('')->and($result)->toBe([false, 'down']);
});

test('the installer checks read the configured PHP and tolerate one that says nothing', function (string $call): void {
    $bin = sys_get_temp_dir() . '/silent-php-' . bin2hex(random_bytes(6));
    mkdir($bin, 0700);
    file_put_contents($bin . '/php', "#!/bin/sh\nexit 0\n");
    chmod($bin . '/php', 0700);
    try {
        [$result, $error] = legacyDiagnosticsRun(<<<'CHILD'

            require $root . '/lib/utility.php';
            $options['path_php_binary'] = $argv[3];
            $silent = $argv[2]();
            $options['path_php_binary'] = '/bin/sh';
            $refused = $argv[2]();
            echo json_encode([$silent !== [] && is_array($silent), $refused, $logs]);
            CHILD, $call, $bin . '/php');
    } finally {
        unlink($bin . '/php');
        rmdir($bin);
    }
    expect($error)->toBe('')->and($result)->toBe([true, [], ['ERROR: Invalid or non-executable PHP binary path configured: /bin/sh']]);
})->with(['utility_php_extensions', 'utility_php_recommends', 'utility_php_optionals']);

test('on-demand Boost inserts leave the error state of the caller alone', function (array $options, array $rows, ?bool $expected): void {
    [$result, $error] = legacyDiagnosticsRun(<<<'CHILD'

        [$options, $rows] = json_decode($argv[2], true);
        require $root . '/lib/boost.php';
        set_error_handler('outer_handler');
        echo json_encode([boost_poller_on_demand($rows), error_reporting(), handler_now()]);
        CHILD, json_encode([$options + ['boost_rrd_update_enable' => 'on'], $rows], JSON_THROW_ON_ERROR));
    expect($error)->toBe('')->and($result)->toBe([$expected, -1, 'outer_handler']);
})->with([
    'nothing to insert' => [[], [], false],
    'redirect' => [['boost_redirect' => 'on'], [], false],
    'failed insert' => [[], [['local_data_id' => 1, 'rrd_name' => 'a', 'time' => '2026-01-01 00:00:00', 'output' => '1']], null],
]);

test('saving a Boost image leaves the error state of the caller alone', function (): void {
    [$result, $error] = legacyDiagnosticsRun(<<<'CHILD'

        require $root . '/lib/mib_cache.php';
        require $root . '/lib/boost.php';
        set_error_handler('outer_handler');
        $output = 'image';
        boost_graph_set_file($output, 1, 0, []);
        echo json_encode([error_reporting(), handler_now()]);
        CHILD);
    expect($error)->toBe('')->and($result)->toBe([-1, 'outer_handler']);
});
