<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

/**
 * Load the real legacy libraries in a child PHP with every diagnostic enabled
 * and return its JSON result and stderr. A deprecation emitted while compiling
 * or running the code reaches stderr, so an empty stderr proves the path is
 * free of them on the PHP that runs this suite.
 *
 * @return array{0: array<string, mixed>, 1: string}
 */
function legacyLibraryRuntimeRun(string $program, string ...$arguments): array
{
    $root = dirname(__DIR__, 2);
    $process = proc_open(
        array(PHP_BINARY, '-n', '-d', 'error_reporting=-1', '-d', 'display_errors=stderr', '-d', 'log_errors=0', '-r', $program, $root, ...$arguments),
        array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')),
        $pipes,
    );
    expect($process)->toBeResource();
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    expect(proc_close($process))->toBe(0, $error . $output);

    return array(json_decode((string) $output, true, 512, JSON_THROW_ON_ERROR), (string) $error);
}

test('the legacy library classes construct and destruct without diagnostics', function () {
    [$result, $error] = legacyLibraryRuntimeRun(<<<'CHILD'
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
    [$result, $error] = legacyLibraryRuntimeRun(<<<'CHILD'
        $root = $argv[1];
        [$file, $handler] = array($argv[2], $argv[3]);
        require $root . '/include/global_constants.php';
        require $root . '/tests/Helpers/PhpSource.php';
        $source = file_get_contents($root . '/' . $file);
        // The evaluated source is the repository's own handler, extracted unchanged.
        eval(test_php_function_source($source, $handler)); // nosemgrep: php.lang.security.eval-use.eval-use
        $logs = array();
        function read_config_option($name, $force = false) { return $name === 'log_verbosity' ? POLLER_VERBOSITY_DEBUG : ''; }
        function cacti_log($string, $output = false, $environ = 'CMDPHP', $level = 0) { $GLOBALS['logs'][] = array($environ, $string); }
        function cacti_debug_backtrace(...$arguments) {}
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
