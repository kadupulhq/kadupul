<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/*
 * With the developer debug options on, the shipped database, settings and
 * poller cache code append to cacti-option.log and cacti-sql.log in the
 * installation's log directory. A child process connects to a disposable
 * schema and runs that code unchanged; the test owns the two log files for
 * its duration and removes them afterwards.
 */

require_once dirname(__DIR__, 3) . '/Helpers/ChildProcessCoverage.php';

/* In CI a missing prerequisite is a failed check, not a skipped one. */
function debug_file_prerequisite_missing(string $reason): void
{
    $ci = strtolower((string) getenv('CI'));

    if ($ci !== '' && $ci !== '0' && $ci !== 'false') {
        test()->fail('CI requires this test to run: ' . $reason);
    }
    test()->markTestSkipped($reason);
}

/* A log left by an interrupted run belongs to this test: remove it so the next run is not skipped forever. */
function debug_file_remove_leftover(string $log): void
{
    if (is_link($log) || is_file($log)) {
        unlink($log);
    }
    expect(file_exists($log) || is_link($log))->toBeFalse('Could not remove the leftover debug log ' . $log);
}

test('the debug options append to the log directory from the shipped database and settings code', function () {
    $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
    if (!is_string($dsn) || !str_starts_with($dsn, 'mysql:')) {
        debug_file_prerequisite_missing('Disposable MySQL required (set KADUPUL_TEST_MYSQL_DSN).');
    }
    $root = dirname(__DIR__, 4);
    $logs = array($root . '/log/cacti-option.log', $root . '/log/cacti-sql.log');
    expect(is_dir($root . '/log') && is_writable($root . '/log'))->toBeTrue('The log directory must exist and be writable');
    foreach ($logs as $log) {
        debug_file_remove_leftover($log);
    }

    $parts = array();
    foreach (explode(';', substr($dsn, 6)) as $part) {
        [$key, $value] = array_pad(explode('=', $part, 2), 2, '');
        $parts[$key] = $value;
    }
    $user = getenv('KADUPUL_TEST_MYSQL_ADMIN_USER') !== false ? getenv('KADUPUL_TEST_MYSQL_ADMIN_USER') : (getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root');
    $password = getenv('KADUPUL_TEST_MYSQL_ADMIN_PASSWORD') !== false ? getenv('KADUPUL_TEST_MYSQL_ADMIN_PASSWORD') : (getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: '');
    $server = 'mysql:host=' . ($parts['host'] ?? '127.0.0.1') . ';port=' . ($parts['port'] ?? '3306');
    $database = new PDO($server, $user, $password, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
    $schema = 'debug_file_' . bin2hex(random_bytes(8));
    $directory = realpath(sys_get_temp_dir()) . '/debug-file-native-' . bin2hex(random_bytes(8));
    $created = false;
    try {
        $database->exec('CREATE DATABASE `' . $schema . '`');
        $created = true;
        $database->exec('USE `' . $schema . '`');
        $sql = file_get_contents($root . '/cacti.sql');
        foreach (array('settings', 'poller_item', 'data_local', 'host') as $table) {
            expect(preg_match('/CREATE TABLE ' . $table . '\s*\([^;]*;/s', $sql, $match))->toBe(1);
            $database->exec($match[0]);
        }
        $database->exec('INSERT INTO data_local (id, data_template_id, host_id, snmp_query_id, snmp_index) VALUES (11, 1, 0, 0, "")');
        mkdir($directory, 0700);
        symlink($directory . '/target', $directory . '/linked.log');

        $program = <<<'PHP'
$scenario = json_decode($argv[2], true, 512, JSON_THROW_ON_ERROR);
$config = array('base_path' => $argv[1], 'library_path' => $argv[1] . '/lib', 'is_web' => false, 'poller_id' => 1, 'connection' => 'online',
    'DEBUG_READ_CONFIG_OPTION' => true, 'DEBUG_SET_CONFIG_OPTION' => true, 'config_options_array' => array());
require_once $argv[1] . '/include/vendor/autoload.php';
require_once $argv[1] . '/include/global_constants.php';
require_once $argv[1] . '/lib/database.php';
require_once $argv[1] . '/lib/functions.php';
require_once $argv[1] . '/lib/utility.php';
$database_hostname = $scenario['host'];
$database_port = $scenario['port'];
$database_default = $scenario['schema'];
$connection = db_connect_real($database_hostname, $scenario['user'], $scenario['password'], $database_default, 'mysql', $database_port, 1);
if ($connection === false) {
    throw new RuntimeException('connection refused');
}
$database_sessions["$database_hostname:$database_port:$database_default"] = $connection;
db_echo_sql("SELECT 1\n");
$read = read_config_option('debug_fixture_option', true);
set_config_option('debug_fixture_option', 'on');
$items = array();
poller_update_poller_cache_from_buffer(array(11), $items);
cacti_debug_file_append('linked.log', 'refused', $scenario['directory']);
$GLOBALS['nativeChildCoverageMarkers'][] = 'debug-file-appended';
print json_encode(array('read' => $read, 'stored' => db_fetch_cell("SELECT value FROM settings WHERE name = 'debug_fixture_option'")));
PHP;
        $scenario = array('host' => $parts['host'] ?? '127.0.0.1', 'port' => $parts['port'] ?? '3306', 'schema' => $schema, 'user' => $user, 'password' => $password, 'directory' => $directory);
        $registration = child_coverage_registration(__FILE__, 'debug-file-append', array('schema' => 'disposable'), array('debug-file-appended'), array('lib/database.php', 'lib/functions.php', 'lib/utility.php'), array('lib/database.php', 'lib/functions.php', 'lib/utility.php'));
        $registration['collectorPrelude'] = 'define("DEBUG_FILE_NATIVE_TEST_COVERAGE", true);';
        $process = proc_open(
            child_coverage_command(array(PHP_BINARY, '-d', 'display_errors=stderr', '-r', $program, $root, json_encode($scenario, JSON_THROW_ON_ERROR)), $coverage_dir, $registration),
            array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')),
            $pipes
        );
        expect($process)->toBeResource();
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        expect(proc_close($process))->toBe(0, $error . $output)->and($error)->toBe('');
        child_coverage_collect($coverage_dir);

        $option = file_get_contents($logs[0]);
        expect(json_decode($output, true, 4, JSON_THROW_ON_ERROR))->toBe(array('read' => null, 'stored' => 'on'))
            ->and($option)->toContain('DATABASE OPEN', ' debug_fixture_option:  dh: 1 dp: 1 dd: 1 ds: 1', '[' . $scenario['host'] . ':' . $scenario['port'] . ':' . $schema . ']')
            ->and(substr_count($option, 'debug_fixture_option'))->toBeGreaterThan(3)
            ->and($option)->toContain('time_last_change_poller_item')
            ->and(file_get_contents($logs[1]))->toEndWith("SELECT 1\n")
            ->and(file_exists($directory . '/target'))->toBeFalse();
    } finally {
        foreach ($logs as $log) {
            if (is_file($log) && !is_link($log)) {
                unlink($log);
            }
        }
        if (is_link($directory . '/linked.log')) {
            unlink($directory . '/linked.log');
        }
        if (is_dir($directory)) {
            rmdir($directory);
        }
        if ($created) {
            $database->exec('DROP DATABASE `' . $schema . '`');
        }
    }
});

test('the debug option logs a missing MySQL driver to the log directory', function () {
    $root = dirname(__DIR__, 4);
    $log = $root . '/log/cacti-option.log';
    debug_file_remove_leftover($log);

    /* Without php.ini, a PHP that loads pdo_mysql as a shared extension has no
     * MySQL driver. Every other shared extension this run has loaded, such as
     * tokenizer for the coverage report, is loaded again in load order. */
    $command = array(PHP_BINARY, '-n');
    $builtIn = shell_exec(escapeshellarg(PHP_BINARY) . ' -n -r ' . escapeshellarg('echo strtolower(implode(" ", get_loaded_extensions()));'));
    $builtIn = explode(' ', trim((string) $builtIn));
    $directory = ini_get('extension_dir');
    foreach (get_loaded_extensions() as $extension) {
        $name = strtolower($extension);
        if (!in_array($name, array_merge($builtIn, array('mysqlnd', 'mysqli', 'pdo_mysql')), true) && is_file($directory . '/' . $name . '.' . PHP_SHLIB_SUFFIX)) {
            array_push($command, '-d', 'extension=' . $name);
        }
    }
    $probe = proc_open(array_merge($command, array('-r', 'echo defined("PDO::MYSQL_ATTR_FOUND_ROWS") ? "built-in" : "missing";')), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
    $driver = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($probe);
    if ($driver !== 'missing') {
        debug_file_prerequisite_missing('This PHP has the MySQL driver built in, so the missing-driver path cannot run.');
    }

    $program = <<<'PHP'
$config = array('base_path' => $argv[1], 'DEBUG_READ_CONFIG_OPTION' => true);
require_once $argv[1] . '/lib/database.php';
require_once $argv[1] . '/lib/functions.php';
$result = db_connect_real('db.invalid', 'user', 'password', 'kadupul', 'mysql', '3306', 1);
$GLOBALS['nativeChildCoverageMarkers'][] = 'debug-driver-missing';
print json_encode($result);
PHP;
    $registration = child_coverage_registration(__FILE__, 'debug-driver-missing', array(), array('debug-driver-missing'), array('lib/database.php'), array('lib/database.php', 'lib/functions.php', 'lib/utility.php'));
    $registration['collectorPrelude'] = 'define("DEBUG_FILE_NATIVE_TEST_COVERAGE", true);';
    try {
        $process = proc_open(
            child_coverage_command(array_merge($command, array('-d', 'display_errors=stderr', '-r', $program, $root)), $coverage_dir, $registration),
            array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')),
            $pipes
        );
        expect($process)->toBeResource();
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        expect(proc_close($process))->toBe(0, $error . $output)->and($error)->toBe('');
        child_coverage_collect($coverage_dir);

        expect($output)->toBe('false')
            ->and(file_get_contents($log))->toContain('DATABASE MODULE MISSING', 'session name: db.invalid:3306:kadupul');
    } finally {
        if (is_file($log) && !is_link($log)) {
            unlink($log);
        }
    }
});

test('a missing prerequisite fails in CI and skips elsewhere', function () {
    $previous = getenv('CI');
    try {
        putenv('CI=true');
        expect(fn() => debug_file_prerequisite_missing('example'))->toThrow(\PHPUnit\Framework\AssertionFailedError::class, 'CI requires this test to run: example');
        putenv('CI');
        expect(fn() => debug_file_prerequisite_missing('example'))->toThrow(\PHPUnit\Framework\SkippedWithMessageException::class);
    } finally {
        $previous === false ? putenv('CI') : putenv('CI=' . $previous);
    }
});

test('a leftover debug log is removed, including a dangling link', function () {
    $directory = realpath(sys_get_temp_dir()) . '/debug-leftover-' . bin2hex(random_bytes(8));
    mkdir($directory, 0700);
    try {
        file_put_contents($directory . '/a.log', 'old');
        symlink($directory . '/gone', $directory . '/b.log');
        debug_file_remove_leftover($directory . '/a.log');
        debug_file_remove_leftover($directory . '/b.log');
        debug_file_remove_leftover($directory . '/absent.log');

        expect(glob($directory . '/*'))->toBe(array())->and(file_exists($directory . '/b.log') || is_link($directory . '/b.log'))->toBeFalse();
    } finally {
        foreach (array('a.log', 'b.log') as $name) {
            if (is_link($directory . '/' . $name) || is_file($directory . '/' . $name)) {
                unlink($directory . '/' . $name);
            }
        }
        rmdir($directory);
    }
});
