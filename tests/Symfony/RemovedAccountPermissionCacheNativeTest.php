<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\RemovedAccountPermissionCacheNative;

use Symfony\Component\Process\Process;

// Account removal takes effect immediately in the permission cache: a session
// whose account row is gone never answers from its cached realms, whatever
// permission epoch it stored. Runs the real bootstrap, include/auth.php,
// lib/auth.php and html_common_header() against MariaDB/MySQL and both
// session backends.

beforeEach(function (): void {
    $this->database = null;
    $this->schema = '';
    $this->directory = '';
    $this->dsn = '';
    $this->credential = '';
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
    expect($source)->toBeString();
    preg_match_all('/^CREATE TABLE `?([a-z_]+)`? \(/m', $source, $tables);
    expect(count($tables[1]))->toBeGreaterThan(50);
    foreach ($tables[1] as $table) {
        expect(preg_match('/CREATE TABLE `?' . $table . '`? \([^;]*?\)\s+ENGINE\s*=[^;]*;/s', $source, $match))->toBe(1, $table)
            ->and(substr_count($match[0], 'CREATE TABLE'))->toBe(1, $table);
        $this->database->exec($match[0]);
    }
    $this->directory = (string) realpath(sys_get_temp_dir()) . '/removed-account-cache-' . bin2hex(random_bytes(10));
    foreach (['', '/bin', '/include', '/sessions', '/log'] as $folder) {
        expect(mkdir($this->directory . $folder, 0700))->toBeTrue();
    }
    expect(copy($root . '/bin/legacy-console-handoff.php', $this->directory . '/bin/legacy-console-handoff.php'))->toBeTrue()
        ->and(copy($root . '/bin/worker-io.php', $this->directory . '/bin/worker-io.php'))->toBeTrue()
        ->and(copy($root . '/tests/Fixtures/legacy-browser-realm-denial.php', $this->directory . '/bin/legacy-browser-realm-denial.php'))->toBeTrue()
        ->and(copy($root . '/tests/Fixtures/removed-account-permission-cache-probe.php', $this->directory . '/bin/probe.php'))->toBeTrue()
        ->and(copy($root . '/include/auth.php', $this->directory . '/include/auth.php'))->toBeTrue()
        ->and(copy($root . '/include/cacti_version', $this->directory . '/include/cacti_version'))->toBeTrue()
        ->and(copy($root . '/tests/Fixtures/browser-realm-denial-global.php', $this->directory . '/include/global.php'))->toBeTrue();
    foreach (['config', 'include/themes', 'lib', 'mibs', 'locales', 'src'] as $link) {
        expect(symlink($root . '/' . $link, $this->directory . '/' . $link))->toBeTrue();
    }
    $this->credential = hash('sha256', 'local-utility-fixture-password-hash');
    $this->database->exec("INSERT INTO user_auth (id, username, password, enabled, realm, must_change_password, password_change) VALUES (42, 'operator', 'local-utility-fixture-password-hash', 'on', 0, '', 'on')");
    $this->database->exec('INSERT INTO user_auth_realm (user_id, realm_id) VALUES (42, 8), (42, 7), (42, 1)');
    $settings = $this->database->prepare('INSERT INTO settings (name, value) VALUES (?, ?)');
    foreach (['auth_method' => '1', 'guest_user' => '0', 'path_cactilog' => $this->directory . '/log/cacti.log', 'path_stderrlog' => '',
        'num_rows_table' => '25', 'max_display_rows' => '100', 'log_refresh_interval' => '9999999', 'log_destination' => '1', 'log_verbosity' => '2', 'enable_snmp_agent' => 'on', 'i18n_language_support' => '0',
        'storage_location' => '0', 'path_rrdtool' => '', 'path_snmpget' => '', 'path_spine' => ''] as $name => $value) {
        expect($settings->execute([$name, $value]))->toBeTrue();
    }
    $this->database->exec("INSERT INTO version (cacti) VALUES ('" . trim((string) file_get_contents($root . '/include/cacti_version')) . "')");
    $this->dsn = preg_replace('/;dbname=[^;]*/', '', $dsn) . ';dbname=' . $this->schema;
});

afterEach(function (): void {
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
});

dataset('cases', function (): iterable {
    foreach (['files' => false, 'database' => true] as $backend => $databaseSessions) {
        foreach (['bootstrap', 'logout'] as $mode) {
            // Epoch 0 is the column default, which every new account starts with.
            yield "$mode deleted epoch 0 $backend" => [$mode, $databaseSessions, 0];
            yield "$mode deleted epoch 7 $backend" => [$mode, $databaseSessions, 7];
        }
    }
});

test('removed account never answers from cached realms', function (string $mode, bool $databaseSessions, int $epoch): void {
    $this->database->exec('UPDATE user_auth SET reset_perms=' . $epoch . ' WHERE id=42');
    $session = admittedSession($databaseSessions);
    $control = probe($session, $databaseSessions, $mode);
    // The unchanged account still answers from its cache, so a probe that
    // denies everything cannot pass the removal assertions below.
    expect($control['session_user'])->toBe(42)
        ->and($control['cached_realms'])->toContain(1);
    if ($mode === 'bootstrap') {
        expect($control['realm'])->toBeTrue();
    } else {
        expect($control['output'])->toContain('cactiConsoleAllowed=true')
            ->toContain('cactiGraphsAllowed=true');
    }

    $this->database->exec("INSERT INTO user_auth_cache (user_id, hostname, last_update, token) VALUES (42, 'fixture', NOW(), 'removed-account-token')");
    $this->database->exec('DELETE FROM user_auth WHERE id=42');
    $removed = probe($session, $databaseSessions, $mode);

    expect($removed['output'])->toContain('cactiLoginSuspend');
    // The suspension exits before any realm flag is answered.
    expect($removed['output'])->not->toContain('cactiConsoleAllowed=true')
        ->not->toContain('cactiGraphsAllowed=true')
        ->and($removed['realm'])->toBeNull()
        ->and($removed['session_user'])->toBeNull()
        ->and($removed['cached_realms'])->toBe([])
        ->and((int) $this->database->query('SELECT COUNT(*) FROM user_auth_cache WHERE user_id=42')->fetchColumn())->toBe(0);
    $stored = storedSession($session, $databaseSessions);
    expect($stored)->not->toContain('sess_user_id|')
        ->not->toContain('sess_user_realms|');
})->with('cases');

dataset('epochs', function (): iterable {
    yield 'epoch 0' => [0];
    yield 'epoch 7' => [7];
    yield 'epoch maximum' => [4294967295];
});

test('first epoch check rejects a removed account', function (int $epoch): void {
    $this->database->exec('UPDATE user_auth SET reset_perms=' . $epoch . ' WHERE id=42');
    $session = ['id' => '', 'path' => $this->directory . '/sessions'];
    // The driver's value and the stored integer compare as the same epoch.
    expect(probe($session, false, 'direct', (string) $epoch)['perms_valid'])->toBeTrue()
        ->and(probe($session, false, 'direct', (string) ($epoch === 0 ? 1 : $epoch - 1))['perms_valid'])->toBeFalse();
    $this->database->exec('DELETE FROM user_auth WHERE id=42');
    expect(probe($session, false, 'direct', (string) $epoch)['perms_valid'])->toBeFalse();
})->with('epochs');

/** @return array{id: string, path: string} */
function admittedSession(bool $databaseSessions): array
{
    $environment = environment($databaseSessions);
    $seed = new Process([PHP_BINARY, dirname(__DIR__) . '/Fixtures/browser-realm-denial-session.php'], null, $environment, json_encode([
        'root' => test()->directory, 'actor' => 42, 'credential' => test()->credential, 'database' => $databaseSessions], JSON_THROW_ON_ERROR));
    $seed->mustRun();
    $id = json_decode($seed->getOutput(), true, 8, JSON_THROW_ON_ERROR)['session_id'];
    expect($id)->toBeString();
    $packet = ['actor' => 42, 'credential' => test()->credential, 'session_id' => $id, 'session_path' => test()->directory . '/sessions',
        'page_path' => '/fixture/user_group_admin.php', 'server' => ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost'],
        'cookies' => ['BrowserRealmDenialFixture' => $id], 'query' => []];
    // A real admitted request fills the session's realm cache.
    $worker = new Process([PHP_BINARY, '-d', 'auto_prepend_file=', test()->directory . '/bin/legacy-browser-realm-denial.php'], null, $environment, json_encode($packet, JSON_THROW_ON_ERROR), 30);
    $worker->run();
    expect($worker->getExitCode())->toBe(0, $worker->getErrorOutput())
        ->and(json_decode($worker->getOutput(), true, 8, JSON_THROW_ON_ERROR))->toBe(['status' => 'ok', 'actor' => 42, 'outcome' => 'admitted'])
        ->and(storedSession(['id' => $id, 'path' => $packet['session_path']], $databaseSessions))->toContain('sess_user_realms|');
    return ['id' => $id, 'path' => $packet['session_path']];
}

/**
 * @param array{id: string, path: string} $session
 * @return array{output: string, perms_valid: ?bool, session_user: mixed, cached_realms: list<int>, realm: mixed}
 */
function probe(array $session, bool $databaseSessions, string $mode, string $storedEpoch = ''): array
{
    $child = new Process([PHP_BINARY, '-d', 'auto_prepend_file=', test()->directory . '/bin/probe.php', $session['path'], $session['id'], $mode, $storedEpoch], null, environment($databaseSessions), null, 30);
    $child->run();
    expect($child->getExitCode())->toBe(0, $child->getErrorOutput() . $child->getOutput())
        ->and($child->getErrorOutput())->toBe('');
    $result = json_decode($child->getOutput(), true, 16, JSON_THROW_ON_ERROR);
    expect($result)->toBeArray()
        ->and($child->getOutput())->not->toContain(test()->credential);
    return $result;
}

/** @param array{id: string, path: string} $session */
function storedSession(array $session, bool $databaseSessions): string
{
    if ($databaseSessions) {
        $query = test()->database->prepare('SELECT data FROM sessions WHERE id=?');
        $query->execute([$session['id']]);
        return (string) $query->fetchColumn();
    }
    $path = $session['path'] . '/sess_' . $session['id'];
    return is_file($path) ? (string) file_get_contents($path) : '';
}

/** @return array<string, string> */
function environment(bool $databaseSessions): array
{
    return ['KADUPUL_BROWSER_DENIAL_SOURCE_ROOT' => dirname(__DIR__, 2), 'KADUPUL_BROWSER_DENIAL_WORKER_DSN' => test()->dsn,
        'KADUPUL_BROWSER_DENIAL_SESSION_BACKEND' => $databaseSessions ? 'database' : 'files', 'KADUPUL_BROWSER_DENIAL_HOOK' => 'normal',
        'KADUPUL_BROWSER_DENIAL_OPT_IN' => '0'];
}
