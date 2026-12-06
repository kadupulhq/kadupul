<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

/**
 * Load the real legacy libraries in a child PHP with every diagnostic enabled
 * and return its JSON result and stderr. A deprecation emitted while compiling
 * or running the code reaches stderr, so an empty stderr proves the path is
 * free of them on the PHP that runs this suite. When the parent collects
 * coverage, the child records its own and the parent merges it.
 *
 * @return array{0: array<string, mixed>, 1: string}
 */
function legacyLibraryRuntimeRun(?object $coverage, string $program, string ...$arguments): array
{
    $root = dirname(__DIR__, 2);
    $directory = sys_get_temp_dir() . '/legacy-runtime-' . bin2hex(random_bytes(8));
    expect(mkdir($directory, 0700))->toBeTrue();
    $prefix = '';
    $settings = array();
    if ($coverage !== null) {
        $prefix = 'define("RRD_TEST_COVERAGE_DIRECTORY", ' . var_export($directory, true) . '); define("LEGACY_RUNTIME_LIBRARY_TEST_COVERAGE", true); '
            . 'require ' . var_export($root . '/tests/Fixtures/rrd-process-coverage.php', true) . '; ';
        $settings = array('-d', 'pcov.directory=' . $root, '-d', 'pcov.exclude=~/(include/vendor|tests)/~');
    }
    try {
        $process = proc_open(
            array(PHP_BINARY, ...$settings, '-d', 'error_reporting=-1', '-d', 'display_errors=stderr', '-d', 'log_errors=0', '-r', $prefix . $program, $root, $directory, ...$arguments),
            array(1 => array('pipe', 'w'), 2 => array('file', $directory . '/stderr', 'w')),
            $pipes,
        );
        expect($process)->toBeResource();
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $status = proc_close($process);
        $error = (string) file_get_contents($directory . '/stderr');
        expect($status)->toBe(0, $error . $output);
        if ($coverage !== null) {
            $reports = glob($directory . '/*.coverage');
            expect($reports)->toHaveCount(1);
            $coverage->merge(unserialize(file_get_contents($reports[0])));
        }

        return array(json_decode((string) $output, true, 512, JSON_THROW_ON_ERROR), (string) $error);
    } finally {
        foreach (glob($directory . '/*') ?: array() as $file) unlink($file);
        rmdir($directory);
    }
}

test('the legacy library classes construct and destruct without diagnostics', function () {
    [$result, $error] = legacyLibraryRuntimeRun(null, <<<'CHILD'
        $root = $argv[1];
        require $root . '/include/global_constants.php';
        function read_config_option($name, $force = false) { return $name === 'ldap_debug' ? 'on' : ''; }
        function __($text, ...$arguments) { return $text; }
        require $root . '/lib/ldap.php';
        require $root . '/lib/ping.php';
        require $root . '/lib/mib_cache.php';
        require $root . '/lib/html_filter.php';
        $ldap = new Ldap();
        $ping = new Net_Ping();
        $mib = new MibCache('KADUPUL-TEST-MIB');
        $filter = new CactiTableFilter();
        $result = array(
            'ldap' => get_class($ldap),
            'ldap_debug_low' => $ldap->debug === POLLER_VERBOSITY_LOW,
            'ping_port' => $ping->port,
            'mib' => get_class($mib),
            'filter' => get_class($filter),
        );
        unset($ldap, $ping, $mib, $filter);
        echo json_encode($result);
        CHILD);

    expect($error)->toBe('')
        ->and($result)->toBe(array(
            'ldap' => 'Ldap',
            'ldap_debug_low' => true,
            'ping_port' => 33439,
            'mib' => 'MibCache',
            'filter' => 'CactiTableFilter',
        ));
});

test('the poller error handlers log a real warning without diagnostics of their own', function (string $file, string $handler, string $environ) {
    [$result, $error] = legacyLibraryRuntimeRun($this->getTestResultObject()->getCodeCoverage(), <<<'CHILD'
        $root = $argv[1];
        [$file, $handler] = array($argv[3], $argv[4]);
        $config = array('base_path' => $root, 'cacti_server_os' => 'unix');
        require $root . '/include/global_constants.php';
        $logs = array();
        function read_config_option($name, $force = false) { return $name === 'log_verbosity' ? POLLER_VERBOSITY_DEBUG : ''; }
        function cacti_log($string, $output = false, $environ = 'CMDPHP', $level = 0) { $GLOBALS['logs'][] = array($environ, $string); }
        function cacti_debug_backtrace(...$arguments) {}
        // The repository's own library, loaded unchanged.
        require $root . '/' . $file;
        set_error_handler($handler);
        ob_start();
        $values = array();
        $missing = $values['absent'];
        $printed = ob_get_clean();
        restore_error_handler();
        // 2048 was E_STRICT. PHP 8 never raises it, but a direct call must
        // keep its label after the constant left the map.
        ob_start();
        $handler(2048, 'legacy strict', 'example.php', 7);
        $printed .= ob_get_clean();
        echo json_encode(array('logs' => $logs, 'printed' => $printed));
        CHILD, $file, $handler);

    expect($error)->toBe('')
        ->and($result['logs'])->toHaveCount(2)
        ->and($result['logs'][0][0])->toBe($environ)
        ->and($result['logs'][0][1])->toStartWith("PROGERR: ERRNO:'" . E_WARNING . "' TYPE:'Warning' MESSAGE:'Undefined array key \"absent\"'")
        ->and($result['logs'][1][1])->toStartWith("PROGERR: ERRNO:'2048' TYPE:'Runtime Notice' MESSAGE:'legacy strict'");
})->with(array(
    'aggregate' => array('lib/aggregate.php', 'aggregate_error_handler', 'AGGREGATE'),
    'dsstats' => array('lib/dsstats.php', 'dsstats_error_handler', 'DSSTATS'),
    'rrdcheck' => array('lib/rrdcheck.php', 'rrdcheck_error_handler', 'RRDCHECK'),
));

test('the shared error handler and HTTP client run without diagnostics of their own', function () {
    $document = sys_get_temp_dir() . '/legacy-runtime-http-' . bin2hex(random_bytes(8));
    expect(mkdir($document, 0700))->toBeTrue();
    file_put_contents($document . '/index.html', 'served body');
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $server = proc_open(array(PHP_BINARY, '-S', $address, '-t', $document), array(1 => array('file', '/dev/null', 'a'), 2 => array('file', '/dev/null', 'a')), $serverPipes);
    expect($server)->toBeResource();
    try {
        // Wait for the server; a refused connection is the only expected warning.
        $ready = false;
        set_error_handler(static fn(int $severity, string $message): bool => $severity === E_WARNING && str_contains($message, 'Connection refused'));
        try {
            for ($attempt = 0; $attempt < 100 && !$ready; $attempt++) {
                $connection = stream_socket_client('tcp://' . $address, timeout: 0.05);
                $ready = is_resource($connection);
                if ($ready) fclose($connection);
                else usleep(20000);
            }
        } finally {
            restore_error_handler();
        }
        expect($ready)->toBeTrue();
        [$result, $error] = legacyLibraryRuntimeRun($this->getTestResultObject()->getCodeCoverage(), <<<'CHILD'
            [$root, $directory, $address] = array($argv[1], $argv[2], $argv[3]);
            $log = $directory . '/cacti.log';
            require $root . '/include/global_constants.php';
            $config = array('base_path' => $root, 'cacti_server_os' => 'unix', 'is_web' => false, 'poller_id' => 1,
                'config_options_array' => array('path_cactilog' => $log, 'log_destination' => 1, 'log_verbosity' => POLLER_VERBOSITY_DEBUG));
            require $root . '/lib/functions.php';
            // 2048 was E_STRICT: still logged as an error with its backtrace.
            $handled = CactiErrorHandler(2048, 'legacy strict', 'example.php', 7);
            // cacti_http() reads the status line through http_get_last_response_headers().
            $status = 0;
            $body = cacti_http('http://' . $address . '/', 5, array(), $status);
            echo json_encode(array('handled' => $handled, 'log' => file_get_contents($log), 'status' => $status, 'body' => $body));
            CHILD, $address);
    } finally {
        proc_terminate($server);
        proc_close($server);
        unlink($document . '/index.html');
        rmdir($document);
    }

    expect($error)->toBe('')
        ->and($result['handled'])->toBeFalse()
        ->and($result['log'])->toContain('ERROR PHP Unknown Error: legacy strict in file: example.php')
        ->and($result['log'])->toContain('PHP ERROR STRICT Backtrace')
        ->and($result['status'])->toBe(200)
        ->and($result['body'])->toBe('served body');
});
