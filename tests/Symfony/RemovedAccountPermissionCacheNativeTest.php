<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Account removal takes effect immediately in the permission cache: a session
 * whose account row is gone never answers from its cached realms, whatever
 * permission epoch it stored. Runs the real bootstrap, include/auth.php,
 * lib/auth.php and html_common_header() against MariaDB/MySQL and both
 * session backends.
 */
final class RemovedAccountPermissionCacheNativeTest extends TestCase
{
    private ?\PDO $database = null;
    private string $schema = '';
    private string $directory = '';
    private string $dsn = '';
    private string $credential = '';

    protected function setUp(): void
    {
        $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
        if (!is_string($dsn) || $dsn === '') {
            $this->markTestSkipped('KADUPUL_TEST_MYSQL_DSN is required for native permission cache checks.');
        }
        $root = dirname(__DIR__, 2);
        $this->database = new \PDO($dsn, getenv('KADUPUL_TEST_MYSQL_ADMIN_USER') ?: 'root', getenv('KADUPUL_TEST_MYSQL_ADMIN_PASSWORD') ?: '', [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $this->schema = 'removed_account_' . bin2hex(random_bytes(8));
        $this->database->exec('CREATE DATABASE `' . $this->schema . '` CHARACTER SET utf8mb4');
        $this->database->exec('USE `' . $this->schema . '`');
        $this->database->exec("SET SESSION sql_mode = ''");
        $source = file_get_contents($root . '/cacti.sql');
        self::assertIsString($source);
        preg_match_all('/^CREATE TABLE `?([a-z_]+)`? \(/m', $source, $tables);
        self::assertGreaterThan(50, count($tables[1]));
        foreach ($tables[1] as $table) {
            self::assertSame(1, preg_match('/CREATE TABLE `?' . $table . '`? \([^;]*?\)\s+ENGINE\s*=[^;]*;/s', $source, $match), $table);
            self::assertSame(1, substr_count($match[0], 'CREATE TABLE'), $table);
            $this->database->exec($match[0]);
        }
        $this->directory = (string) realpath(sys_get_temp_dir()) . '/removed-account-cache-' . bin2hex(random_bytes(10));
        foreach (['', '/bin', '/include', '/sessions', '/log'] as $folder) {
            self::assertTrue(mkdir($this->directory . $folder, 0700));
        }
        self::assertTrue(copy($root . '/bin/legacy-console-handoff.php', $this->directory . '/bin/legacy-console-handoff.php'));
        self::assertTrue(copy($root . '/bin/worker-io.php', $this->directory . '/bin/worker-io.php'));
        self::assertTrue(copy($root . '/tests/Fixtures/legacy-browser-realm-denial.php', $this->directory . '/bin/legacy-browser-realm-denial.php'));
        self::assertTrue(copy($root . '/tests/Fixtures/removed-account-permission-cache-probe.php', $this->directory . '/bin/probe.php'));
        self::assertTrue(copy($root . '/include/auth.php', $this->directory . '/include/auth.php'));
        self::assertTrue(copy($root . '/include/cacti_version', $this->directory . '/include/cacti_version'));
        self::assertTrue(copy($root . '/tests/Fixtures/browser-realm-denial-global.php', $this->directory . '/include/global.php'));
        foreach (['config', 'include/themes', 'lib', 'mibs', 'locales', 'src'] as $link) {
            self::assertTrue(symlink($root . '/' . $link, $this->directory . '/' . $link));
        }
        $this->credential = hash('sha256', 'local-utility-fixture-password-hash');
        $this->database->exec("INSERT INTO user_auth (id, username, password, enabled, realm, must_change_password, password_change) VALUES (42, 'operator', 'local-utility-fixture-password-hash', 'on', 0, '', 'on')");
        $this->database->exec('INSERT INTO user_auth_realm (user_id, realm_id) VALUES (42, 8), (42, 7), (42, 1)');
        $settings = $this->database->prepare('INSERT INTO settings (name, value) VALUES (?, ?)');
        foreach (['auth_method' => '1', 'guest_user' => '0', 'path_cactilog' => $this->directory . '/log/cacti.log', 'path_stderrlog' => '',
            'num_rows_table' => '25', 'max_display_rows' => '100', 'log_refresh_interval' => '9999999', 'log_destination' => '1', 'log_verbosity' => '2', 'enable_snmp_agent' => 'on', 'i18n_language_support' => '0',
            'storage_location' => '0', 'path_rrdtool' => '', 'path_snmpget' => '', 'path_spine' => ''] as $name => $value) {
            self::assertTrue($settings->execute([$name, $value]));
        }
        $this->database->exec("INSERT INTO version (cacti) VALUES ('" . trim((string) file_get_contents($root . '/include/cacti_version')) . "')");
        $this->dsn = preg_replace('/;dbname=[^;]*/', '', $dsn) . ';dbname=' . $this->schema;
    }

    protected function tearDown(): void
    {
        if ($this->database !== null && $this->schema !== '') {
            $this->database->exec('DROP DATABASE `' . $this->schema . '`');
        }
        if ($this->directory !== '' && is_dir($this->directory)) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($files as $file) {
                if ($file->isDir() && !$file->isLink()) {
                    rmdir($file->getPathname());
                } else {
                    unlink($file->getPathname());
                }
            }
            rmdir($this->directory);
        }
    }

    /** @return iterable<string, array{string, bool, int}> */
    public static function cases(): iterable
    {
        foreach (['files' => false, 'database' => true] as $backend => $databaseSessions) {
            foreach (['bootstrap', 'logout'] as $mode) {
                // Epoch 0 is the column default, which every new account starts with.
                yield "$mode deleted epoch 0 $backend" => [$mode, $databaseSessions, 0];
                yield "$mode deleted epoch 7 $backend" => [$mode, $databaseSessions, 7];
            }
        }
    }

    #[DataProvider('cases')]
    public function testRemovedAccountNeverAnswersFromCachedRealms(string $mode, bool $databaseSessions, int $epoch): void
    {
        $this->database->exec('UPDATE user_auth SET reset_perms=' . $epoch . ' WHERE id=42');
        $session = $this->admittedSession($databaseSessions);
        $control = $this->probe($session, $databaseSessions, $mode);
        // The unchanged account still answers from its cache, so a probe that
        // denies everything cannot pass the removal assertions below.
        self::assertSame(42, $control['session_user']);
        self::assertContains(1, $control['cached_realms']);
        if ($mode === 'bootstrap') {
            self::assertTrue($control['realm']);
        } else {
            self::assertStringContainsString('cactiConsoleAllowed=true', $control['output']);
            self::assertStringContainsString('cactiGraphsAllowed=true', $control['output']);
        }

        $this->database->exec("INSERT INTO user_auth_cache (user_id, hostname, last_update, token) VALUES (42, 'fixture', NOW(), 'removed-account-token')");
        $this->database->exec('DELETE FROM user_auth WHERE id=42');
        $removed = $this->probe($session, $databaseSessions, $mode);

        self::assertStringContainsString('cactiLoginSuspend', $removed['output']);
        // The suspension exits before any realm flag is answered.
        self::assertStringNotContainsString('cactiConsoleAllowed=true', $removed['output']);
        self::assertStringNotContainsString('cactiGraphsAllowed=true', $removed['output']);
        self::assertNull($removed['realm']);
        self::assertNull($removed['session_user']);
        self::assertSame([], $removed['cached_realms']);
        self::assertSame(0, (int) $this->database->query('SELECT COUNT(*) FROM user_auth_cache WHERE user_id=42')->fetchColumn());
        $stored = $this->storedSession($session, $databaseSessions);
        self::assertStringNotContainsString('sess_user_id|', $stored);
        self::assertStringNotContainsString('sess_user_realms|', $stored);
    }

    /** @return iterable<string, array{int}> */
    public static function epochs(): iterable
    {
        yield 'epoch 0' => [0];
        yield 'epoch 7' => [7];
        yield 'epoch maximum' => [4294967295];
    }

    #[DataProvider('epochs')]
    public function testFirstEpochCheckRejectsARemovedAccount(int $epoch): void
    {
        $this->database->exec('UPDATE user_auth SET reset_perms=' . $epoch . ' WHERE id=42');
        $session = ['id' => '', 'path' => $this->directory . '/sessions'];
        // The driver's value and the stored integer compare as the same epoch.
        self::assertTrue($this->probe($session, false, 'direct', (string) $epoch)['perms_valid']);
        self::assertFalse($this->probe($session, false, 'direct', (string) ($epoch === 0 ? 1 : $epoch - 1))['perms_valid']);
        $this->database->exec('DELETE FROM user_auth WHERE id=42');
        self::assertFalse($this->probe($session, false, 'direct', (string) $epoch)['perms_valid']);
    }

    /** @return array{id: string, path: string} */
    private function admittedSession(bool $databaseSessions): array
    {
        $environment = $this->environment($databaseSessions);
        $seed = new Process([PHP_BINARY, dirname(__DIR__) . '/Fixtures/browser-realm-denial-session.php'], null, $environment, json_encode([
            'root' => $this->directory, 'actor' => 42, 'credential' => $this->credential, 'database' => $databaseSessions], JSON_THROW_ON_ERROR));
        $seed->mustRun();
        $id = json_decode($seed->getOutput(), true, 8, JSON_THROW_ON_ERROR)['session_id'];
        self::assertIsString($id);
        $packet = ['actor' => 42, 'credential' => $this->credential, 'session_id' => $id, 'session_path' => $this->directory . '/sessions',
            'page_path' => '/fixture/user_group_admin.php', 'server' => ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost'],
            'cookies' => ['BrowserRealmDenialFixture' => $id], 'query' => []];
        // A real admitted request fills the session's realm cache.
        $worker = new Process([PHP_BINARY, '-d', 'auto_prepend_file=', $this->directory . '/bin/legacy-browser-realm-denial.php'], null, $environment, json_encode($packet, JSON_THROW_ON_ERROR), 30);
        $worker->run();
        self::assertSame(0, $worker->getExitCode(), $worker->getErrorOutput());
        self::assertSame(['status' => 'ok', 'actor' => 42, 'outcome' => 'admitted'], json_decode($worker->getOutput(), true, 8, JSON_THROW_ON_ERROR));
        self::assertStringContainsString('sess_user_realms|', $this->storedSession(['id' => $id, 'path' => $packet['session_path']], $databaseSessions));
        return ['id' => $id, 'path' => $packet['session_path']];
    }

    /**
     * @param array{id: string, path: string} $session
     * @return array{output: string, perms_valid: ?bool, session_user: mixed, cached_realms: list<int>, realm: mixed}
     */
    private function probe(array $session, bool $databaseSessions, string $mode, string $storedEpoch = ''): array
    {
        $child = new Process([PHP_BINARY, '-d', 'auto_prepend_file=', $this->directory . '/bin/probe.php', $session['path'], $session['id'], $mode, $storedEpoch], null, $this->environment($databaseSessions), null, 30);
        $child->run();
        self::assertSame(0, $child->getExitCode(), $child->getErrorOutput() . $child->getOutput());
        self::assertSame('', $child->getErrorOutput());
        $result = json_decode($child->getOutput(), true, 16, JSON_THROW_ON_ERROR);
        self::assertIsArray($result);
        self::assertStringNotContainsString($this->credential, $child->getOutput());
        return $result;
    }

    /** @param array{id: string, path: string} $session */
    private function storedSession(array $session, bool $databaseSessions): string
    {
        if ($databaseSessions) {
            $query = $this->database->prepare('SELECT data FROM sessions WHERE id=?');
            $query->execute([$session['id']]);
            return (string) $query->fetchColumn();
        }
        $path = $session['path'] . '/sess_' . $session['id'];
        return is_file($path) ? (string) file_get_contents($path) : '';
    }

    /** @return array<string, string> */
    private function environment(bool $databaseSessions): array
    {
        return ['KADUPUL_BROWSER_DENIAL_SOURCE_ROOT' => dirname(__DIR__, 2), 'KADUPUL_BROWSER_DENIAL_WORKER_DSN' => $this->dsn,
            'KADUPUL_BROWSER_DENIAL_SESSION_BACKEND' => $databaseSessions ? 'database' : 'files', 'KADUPUL_BROWSER_DENIAL_HOOK' => 'normal',
            'KADUPUL_BROWSER_DENIAL_OPT_IN' => '0'];
    }
}
