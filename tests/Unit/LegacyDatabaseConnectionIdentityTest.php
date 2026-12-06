<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

// lib/database.php identifies connections by object, finds a registered
// connection's settings by that identity and applies the Pdo\Mysql options.
// A child PHP runs the real library with every diagnostic enabled against an
// in-memory SQLite connection and a refused MySQL port, so no server is
// needed; when the parent collects coverage the child records its own.

test('connections are identified by object for reconnects, debug logging and affected rows', function (): void {
    $root = dirname(__DIR__, 2);
    $directory = sys_get_temp_dir() . '/legacy-database-identity-' . bin2hex(random_bytes(8));
    expect(mkdir($directory, 0700))->toBeTrue();
    $coverage = $this->getTestResultObject()->getCodeCoverage();
    $prefix = '';
    $settings = array();
    if ($coverage !== null) {
        $prefix = 'define("RRD_TEST_COVERAGE_DIRECTORY", ' . var_export($directory, true) . '); define("LEGACY_DATABASE_RUNTIME_TEST_COVERAGE", true); '
            . 'require ' . var_export($root . '/tests/Fixtures/rrd-process-coverage.php', true) . '; ';
        $settings = array('-d', 'pcov.directory=' . $root, '-d', 'pcov.exclude=~/(include/vendor|tests)/~');
    }
    $program = <<<'CHILD'
        [$root, $directory] = array($argv[1], $argv[2]);
        require $root . '/include/global_constants.php';
        ini_set('error_log', $directory . '/error.log');
        // No include/config.php under base_path: db_check_reconnect() reads globals.
        $config = array('base_path' => $directory, 'cacti_server_os' => 'unix', 'is_web' => false, 'poller_id' => 1, 'DEBUG_SQL_CONNECT' => true,
            'config_options_array' => array('log_verbosity' => POLLER_VERBOSITY_NONE));
        // lib/functions.php has PHP 8.5+ deprecations of its own, fixed
        // separately; this test is about lib/database.php, which loads and
        // runs with every diagnostic enabled.
        error_reporting(E_ALL & ~E_DEPRECATED);
        require $root . '/lib/functions.php';
        error_reporting(-1);
        require $root . '/lib/database.php';
        foreach (array('ca', 'key', 'cert') as $name) file_put_contents($directory . '/' . $name . '.pem', $name);
        // The SSL options are set before the attempt; port 1 refuses it, once.
        $refused = db_connect_real('127.0.0.1', 'user', 'secret', 'cacti', 'mysql', '1', 0, true, $directory . '/key.pem', $directory . '/cert.pem', $directory . '/ca.pem');
        $pdo = new PDO('sqlite::memory:');
        $other = new PDO('sqlite::memory:');
        $details = array('database_hostname' => 'fixture', 'database_username' => 'user', 'database_password' => 'secret', 'database_default' => 'memory',
            'database_type' => 'sqlite', 'database_port' => 1, 'database_retries' => 0, 'database_ssl' => false, 'database_ssl_key' => '',
            'database_ssl_cert' => '', 'database_ssl_ca' => '', 'database_persist' => false);
        Kadupul\Platform\Infrastructure\Legacy\LegacyConnectionRegistry::remember('other:1:memory', $other, array('database_conn' => $other, 'database_hostname' => 'other') + $details);
        Kadupul\Platform\Infrastructure\Legacy\LegacyConnectionRegistry::remember('fixture:1:memory', $pdo, array('database_conn' => $pdo) + $details);
        $reconnected = db_check_reconnect($pdo, false);
        $pdo->exec('CREATE TABLE t (v int)');
        $other->exec('CREATE TABLE t (v int)');
        $executed = db_execute_prepared('INSERT INTO t VALUES (?), (?)', array(1, 2), false, $pdo);
        db_execute_prepared('INSERT INTO t VALUES (?)', array(3), false, $other);
        $affected = array(db_affected_rows($pdo), db_affected_rows($other));
        $closed = db_close($pdo);
        echo json_encode(array('refused' => $refused, 'errors' => count($config['DATABASE_ERROR'] ?? array()), 'reconnected' => $reconnected,
            'executed' => $executed, 'affected' => $affected, 'closed' => $closed, 'log' => file_get_contents($directory . '/error.log')));
        CHILD;
    try {
        $process = proc_open(
            array(PHP_BINARY, ...$settings, '-d', 'error_reporting=-1', '-d', 'display_errors=stderr', '-r', $prefix . $program, $root, $directory),
            array(1 => array('pipe', 'w'), 2 => array('file', $directory . '/stderr', 'w')),
            $pipes
        );
        expect($process)->toBeResource();
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $status = proc_close($process);
        $error = (string) file_get_contents($directory . '/stderr');
        expect($status)->toBe(0, $error . $output)->and($error)->toBe('');
        if ($coverage !== null) {
            $reports = glob($directory . '/*.coverage');
            expect($reports)->toHaveCount(1);
            $coverage->merge(unserialize(file_get_contents($reports[0])));
        }
    } finally {
        foreach (glob($directory . '/*') ?: array() as $file) unlink($file);
        rmdir($directory);
    }

    $result = json_decode((string) $output, true, 512, JSON_THROW_ON_ERROR);
    expect($result['refused'])->toBeFalse()
        ->and($result['errors'])->toBe(1)
        ->and($result['reconnected'])->toBeTrue()
        ->and($result['executed'])->toBeTrue()
        // Each connection keeps its own count.
        ->and($result['affected'])->toBe(array(2, 1))
        ->and($result['closed'])->toBeTrue()
        // Debug logging finds the registered connection by identity, not the
        // other registered connection.
        ->and($result['log'])->toContain('NOTE: Execute Using fixture:1/memory.')
        ->and($result['log'])->toContain('NOTE: Disconnecting from fixture:1/memory.')
        ->and($result['log'])->not->toContain('unregistered Object ID');
});
