<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

use PHPUnit\Framework\TestCase;

/**
 * The connection state lib/database.php and include/global.php leave behind,
 * on the main poller and on a collector, and the retry, reconnect and close
 * paths of the helpers. Recorded before that state moved behind
 * LegacyConnectionRegistry; any change here is a contract change.
 */
abstract class DatabaseConnectionStateDatabaseFixture extends TestCase
{
    protected static ?PDO $admin = null;

    /** @var array{local: string, main: string} */
    protected static array $schemas;

    /** @var array<string, array<string, mixed>> */
    protected static array $runs = [];

    public static function setUpBeforeClass(): void
    {
        if (!getenv('KADUPUL_TEST_MYSQL_DSN')) {
            return;
        }
        parse_str(str_replace(';', '&', substr((string) getenv('KADUPUL_TEST_MYSQL_DSN'), strlen('mysql:'))), $dsn);
        $prefix = getenv('KADUPUL_TEST_MYSQL_ADMIN_USER') ? 'KADUPUL_TEST_MYSQL_ADMIN_' : 'KADUPUL_TEST_MYSQL_';
        self::$admin = new PDO('mysql:host=' . $dsn['host'] . ';port=' . ($dsn['port'] ?? '3306'), getenv($prefix . 'USER') ?: 'root', getenv($prefix . 'PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $suffix = bin2hex(random_bytes(5));
        self::$schemas = ['local' => 'kconn_local_' . $suffix, 'main' => 'kconn_main_' . $suffix];
        foreach (self::$schemas as $name) {
            self::$admin->exec("CREATE DATABASE `$name`");
            self::$admin->exec("USE `$name`");
            self::seed(self::$admin);
        }
    }

    /** cacti.sql as the installer reads it, DELIMITER blocks included. */
    protected static function seed(PDO $database): void
    {
        $delimiter = ';';
        $buffer = '';
        foreach (file(dirname(__DIR__, 2) . '/cacti.sql') ?: [] as $line) {
            if (preg_match('/^DELIMITER (\S+)\s*$/', trim($line), $matches)) {
                self::assertSame('', trim($buffer), 'cacti.sql changes delimiter inside a statement');
                $delimiter = $matches[1];
                continue;
            }
            if (str_starts_with(ltrim($line), '--') || trim($line) === '') {
                continue;
            }
            $buffer .= $line;
            if (str_ends_with(rtrim($buffer), $delimiter)) {
                $database->exec(substr(rtrim($buffer), 0, -strlen($delimiter)));
                $buffer = '';
            }
        }
        self::assertSame('', trim($buffer), 'cacti.sql ends inside a statement');
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$admin !== null) {
            foreach (self::$schemas as $name) {
                self::$admin->exec("DROP DATABASE IF EXISTS `$name`");
            }
        }
        self::$admin = null;
    }

    protected function setUp(): void
    {
        if (!getenv('KADUPUL_TEST_MYSQL_DSN')) {
            self::markTestSkipped('KADUPUL_TEST_MYSQL_DSN is required for database contracts');
        }
    }

    /** @return array<string, mixed> the database_* globals global.php leaves from config.php */
    protected function localGlobals(): array
    {
        return [
            'database_type' => ['string', 'mysql'], 'database_default' => ['string', '{local}'], 'database_hostname' => ['string', '{host}'],
            'database_username' => ['string', '{user}'], 'database_password' => 'string', 'database_port' => ['string', '{port}'],
            'database_retries' => ['int', 2], 'database_ssl' => ['bool', false], 'database_ssl_key' => ['string', ''],
            'database_ssl_cert' => ['string', ''], 'database_ssl_ca' => ['string', ''], 'database_persist' => ['bool', true],
        ];
    }

    /** @return array<string, mixed> the rdatabase_* globals, unset on the main poller */
    protected function collectorGlobals(?string $port): array
    {
        $names = ['type', 'default', 'hostname', 'username', 'password', 'port', 'retries', 'ssl', 'ssl_key', 'ssl_cert', 'ssl_ca'];
        if ($port === null) {
            return array_fill_keys(array_map(static fn(string $name): string => 'rdatabase_' . $name, $names), 'unset');
        }

        return [
            'rdatabase_type' => ['string', 'mysql'], 'rdatabase_default' => ['string', '{main}'], 'rdatabase_hostname' => ['string', '{host}'],
            'rdatabase_username' => ['string', '{user}'], 'rdatabase_password' => 'string', 'rdatabase_port' => ['string', $port],
            // Filled in by global.php, which config.php leaves to it here.
            'rdatabase_retries' => ['int', 2], 'rdatabase_ssl' => ['bool', false], 'rdatabase_ssl_key' => ['string', ''],
            'rdatabase_ssl_cert' => ['string', ''], 'rdatabase_ssl_ca' => ['string', ''],
        ];
    }

    /** @return array<string, mixed> one $database_details entry as db_connect_real() writes it */
    protected function details(string $schema): array
    {
        return [
            'database_conn' => 'own handle', 'database_hostname' => ['string', '{host}'], 'database_username' => ['string', '{user}'],
            'database_password' => ['string', true], 'database_default' => ['string', $schema], 'database_type' => ['string', 'mysql'],
            'database_port' => ['string', '{port}'], 'database_retries' => ['int', 2], 'database_ssl' => ['bool', false],
            'database_ssl_key' => ['string', ''], 'database_ssl_cert' => ['string', ''], 'database_ssl_ca' => ['string', ''],
            'database_persist' => ['bool', false],
        ];
    }

    /** @return array<string, mixed> */
    protected function runNative(string $mode, array $options): array
    {
        $options += self::$schemas;
        $key = $mode . json_encode($options);
        if (isset(self::$runs[$key])) {
            return self::$runs[$key];
        }
        // Arguments stay out of traces: db_connect_real() takes the password.
        $process = proc_open([PHP_BINARY, '-d', 'error_reporting=' . error_reporting(), '-d', 'display_errors=stderr', '-d', 'log_errors=0', '-d', 'zend.exception_ignore_args=1', dirname(__DIR__) . '/Fixtures/database-connection-state-native.php', $mode, json_encode($options, JSON_THROW_ON_ERROR)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Connection state fixture did not start');
        }
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $error . $output);
        self::assertSame('', $error);

        return self::$runs[$key] = json_decode((string) $output, true, 512, JSON_THROW_ON_ERROR);
    }
}

pest()->extend(DatabaseConnectionStateDatabaseFixture::class);

test('the main poller bootstraps one default session', function (): void {
    $state = $this->runNative('bootstrap', ['poller_id' => 1]);
    expect($state['globals'])->toBe($this->localGlobals() + $this->collectorGlobals(null) + ['local_db_cnn_id' => ['null', null], 'remote_db_cnn_id' => ['null', null], 'conn_mode' => ['null', null]]);
    expect($state['connection'])->toBe('online');
    expect($state['cacti_db_version'])->toBe('string');
    expect($state['database_error_codes'])->toBe([]);
    expect($state['sessions'])->toBe(['{host}:{port}:{local}' => 'default']);
    expect($state['details'])->toBe([$this->details('{local}')]);
    expect($state['default_database'])->toBe('local');
    // Only a collector switches; the main poller keeps its session.
    expect([$state['force_remote'], $state['default_after_force']])->toBe(['false', 'local']);
});

test('an online collector holds both sessions and defaults to local on the command line', function (): void {
    $state = $this->runNative('bootstrap', ['poller_id' => 2, 'remote' => true]);
    expect($state['globals'])->toBe($this->localGlobals() + $this->collectorGlobals('{port}') + ['local_db_cnn_id' => 'PDO local', 'remote_db_cnn_id' => 'PDO remote', 'conn_mode' => ['null', null]]);
    expect($state['connection'])->toBe('online');
    expect($state['database_error_codes'])->toBe([]);
    expect($state['sessions'])->toBe(['{host}:{port}:{local}' => 'local', '{host}:{port}:{main}' => 'remote']);
    expect($state['details'])->toBe([$this->details('{local}'), $this->details('{main}')]);
    expect($state['default_database'])->toBe('local');
    expect([$state['force_remote'], $state['default_after_force']])->toBe(['true', 'main']);
});

test('a collector that cannot reach the main server is offline', function (): void {
    $state = $this->runNative('bootstrap', ['poller_id' => 2, 'remote' => true, 'remote_port' => '1']);
    expect($state['globals'])->toBe($this->localGlobals() + $this->collectorGlobals('1') + ['local_db_cnn_id' => 'PDO local', 'remote_db_cnn_id' => ['bool', false], 'conn_mode' => ['null', null]]);
    expect($state['connection'])->toBe('offline');
    // global.php's default of two retries: three attempts.
    expect($state['database_error_codes'])->toBe([2002, 2002, 2002]);
    expect($state['sessions'])->toBe(['{host}:{port}:{local}' => 'local']);
    expect($state['details'])->toBe([$this->details('{local}')]);
    expect($state['default_database'])->toBe('local');
    // The switch still runs and leaves the default key holding false.
    expect([$state['force_remote'], $state['default_after_force']])->toBe(['true', 'false']);
});

test('a forced offline collector never connects to the main server', function (): void {
    $state = $this->runNative('bootstrap', ['poller_id' => 2, 'remote' => true, 'conn_mode' => 'offline']);
    expect($state['globals'])->toBe($this->localGlobals() + $this->collectorGlobals('{port}') + ['local_db_cnn_id' => 'PDO local', 'remote_db_cnn_id' => ['null', null], 'conn_mode' => ['string', 'offline']]);
    expect($state['connection'])->toBe('offline');
    expect($state['database_error_codes'])->toBe([]);
    expect($state['sessions'])->toBe(['{host}:{port}:{local}' => 'local']);
    expect([$state['force_remote'], $state['default_after_force']])->toBe(['true', 'false']);
});

test('connect registers the session and its reconnect settings', function (): void {
    $connect = $this->runNative('helpers', [])['connect'];
    expect(array_diff_key($connect, array_flip(['sql_mode', 'charset', 'sessions', 'details'])))->toBe(['type' => 'PDO', 'cached' => true, 'total_queries_after_connect' => 0, 'errmode' => PDO::ERRMODE_SILENT, 'persistent' => false, 'default_database' => 'local', 'config_read' => false]);
    self::assertContains('ALLOW_INVALID_DATES', $connect['sql_mode']);
    expect(array_intersect(['STRICT_TRANS_TABLES', 'STRICT_ALL_TABLES', 'TRADITIONAL', 'NO_ZERO_DATE', 'NO_ZERO_IN_DATE', 'ONLY_FULL_GROUP_BY', 'NO_AUTO_VALUE_ON_ZERO'], $connect['sql_mode']))->toBe([]);
    self::assertContains($connect['charset'], ['utf8', 'utf8mb3']);
    expect($connect['sessions'])->toBe(['{host}:{port}:{local}' => 'local']);
    expect($connect['details'])->toBe([$this->details('{local}')]);
});

test('a second connection keeps its own key and the default follows the globals', function (): void {
    $remote = $this->runNative('helpers', [])['remote'];
    expect(array_slice($remote, 0, 5, true))->toBe(['type' => 'PDO', 'distinct' => true, 'persistent' => true, 'default_before_override' => 'local', 'explicit' => true]);
    expect($remote['sessions'])->toBe(['{host}:{port}:{local}' => 'local', '{host}:{port}:{main}' => 'remote']);
    expect($remote['details'])->toBe([$this->details('{local}'), $this->details('{main}')]);
    expect([$remote['default_after_override'], $remote['force'], $remote['default_after_force'], $remote['local'], $remote['default_after_local']])->toBe(['main', 'true', 'main', 'true', 'local']);
});

test('a refused connection records each attempt without the credentials', function (): void {
    expect($this->runNative('helpers', [])['refused'])->toBe(['result' => 'false', 'codes' => [2002, 2002], 'leaks' => false, 'sessions_unchanged' => true]);
    expect($this->runNative('helpers', [])['check_alive'])->toBe(['result' => true, 'sessions_unchanged' => true, 'config_read' => true]);
});

test('a dropped session is replaced from config while the failing call returns false', function (): void {
    $state = $this->runNative('helpers', []);
    expect($state['retry'])->toBeTrue();
    expect($state['metadata'])->toBe(['same' => true, 'queries' => 1, 'altered' => true, 'fresh' => true]);
    expect($state['explicit'])->toBe(['connected' => true, 'updated' => true, 'remote' => true, 'local_kept' => true]);
    expect($state['redirected'])->toBe(['connected' => true, 'updated' => true, 'local' => true, 'main' => true, 'mode' => true]);
    $reconnect = $state['reconnect'];
    // The non-retrying read still fails. The following read retries on the new connection.
    // Level 2 is POLLER_VERBOSITY_LOW.
    $warning = ['WARNING: The DB has gone away during a query.  Retry to connect and query in 5 seconds.', 'DBCALL', 2];
    expect(array_diff_key($reconnect, array_flip(['sessions', 'details'])))->toBe(['no_retry' => false, 'dropped' => '41', 'logged' => [$warning], 'error' => 'DB Cell Failed!, Error 2006: MySQL server has gone away', 'config_read' => true, 'replaced' => true, 'local_updated' => true, 'next' => 42, 'new_session' => true, 'remote_kept' => true]);
    expect($reconnect['sessions'])->toBe(['{host}:{port}:{local}' => 'replacement', '{host}:{port}:{main}' => 'remote']);
    expect($reconnect['details'])->toHaveCount(2);
});

test('close releases the default key and a passed handle', function (): void {
    expect($this->runNative('helpers', [])['close'])->toBe(['default' => true, 'session' => 'null', 'after' => 'false', 'error' => 'DB Cell -- No connection found', 'again' => false, 'explicit' => true, 'explicit_after' => 'null', 'remote_still_open' => true]);
});
