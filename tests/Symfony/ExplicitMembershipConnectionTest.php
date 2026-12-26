<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\ExplicitMembershipConnection;

use function Kadupul\Tests\inIsolatedProcess;
use function Kadupul\Tests\isolated;

beforeEach(function (): void {
    if (!inIsolatedProcess()) {
        return;
    }
    require_once dirname(__DIR__, 2) . '/lib/database.php';
    require_once dirname(__DIR__, 2) . '/lib/auth.php';
    $this->default = new \PDO('sqlite::memory:', options: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    $this->selected = new \PDO('sqlite::memory:', options: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    foreach ([$this->default, $this->selected] as $database) {
        $database->exec('CREATE TABLE caller_marker (value TEXT NOT NULL)');
        $database->exec('CREATE TABLE settings_user (user_id INTEGER, name TEXT, value TEXT)');
    }
    $GLOBALS['database_hostname'] = 'fixture';
    $GLOBALS['database_port'] = 0;
    $GLOBALS['database_default'] = 'default';
    $GLOBALS['database_sessions'] = ['fixture:0:default' => $this->default];
});

test('explicit connection does not use the legacy default', function (): void {
    isolated(function (): void {
        $unit = \auth_membership_begin([], $this->selected);
        expect($unit['db'])->toBe($this->selected)
            ->and($this->default->inTransaction())->toBeFalse()
            ->and($this->selected->inTransaction())->toBeTrue();
        $this->selected->exec("INSERT INTO caller_marker VALUES ('selected')");
        \auth_membership_finish($unit, true);
        expect($this->selected->inTransaction())->toBeFalse()
            ->and($this->selected->query('SELECT value FROM caller_marker')->fetchColumn())->toBe('selected')
            ->and((int) $this->default->query('SELECT COUNT(*) FROM caller_marker')->fetchColumn())->toBe(0);
    });
});

test('explicit connection does not create or read registry globals', function (): void {
    isolated(function (): void {
        $keys = ['database_hostname', 'database_port', 'database_default', 'database_sessions'];
        foreach ($keys as $key) {
            unset($GLOBALS[$key]);
        }
        $unit = \auth_membership_begin([], $this->selected);
        expect($unit['db'])->toBe($this->selected);
        \auth_membership_finish($unit, false);
        foreach ($keys as $key) {
            \PHPUnit\Framework\Assert::assertArrayNotHasKey($key, $GLOBALS);
        }
    });
});

test('borrowed explicit transaction preserves caller work on rollback', function (): void {
    isolated(function (): void {
        $this->selected->beginTransaction();
        $this->selected->exec("INSERT INTO caller_marker VALUES ('caller')");
        $unit = \auth_membership_begin([], $this->selected);
        expect($unit['owned'])->toBeFalse();
        $this->selected->exec("INSERT INTO caller_marker VALUES ('unit')");
        \auth_membership_finish($unit, false);
        expect($this->selected->inTransaction())->toBeTrue()
            ->and($this->selected->query('SELECT value FROM caller_marker')->fetchAll(\PDO::FETCH_COLUMN))->toBe(['caller'])
            ->and($this->default->inTransaction())->toBeFalse();
        $this->selected->rollBack();
    });
});

test('explicit credential generation does not touch registry globals', function (): void {
    isolated(function (): void {
        $password = str_repeat('a', 32);
        $fingerprint = \auth_session_credential_key($password);
        $generation = str_repeat('b', 64);
        $this->selected->prepare('INSERT INTO settings_user VALUES (42,?,?)')->execute(['auth_credential_generation', $fingerprint . ':' . $generation]);
        $keys = ['database_hostname', 'database_port', 'database_default', 'database_sessions'];
        foreach ($keys as $key) {
            unset($GLOBALS[$key]);
        }
        expect(\auth_session_credential_generation(42, $password, $this->selected))->toBe($generation);
        foreach ($keys as $key) {
            \PHPUnit\Framework\Assert::assertArrayNotHasKey($key, $GLOBALS);
        }
    });
});

test('credential generation retains the legacy default when no pdo is supplied', function (): void {
    isolated(function (): void {
        $password = str_repeat('a', 32);
        $fingerprint = \auth_session_credential_key($password);
        $generation = str_repeat('b', 64);
        $this->selected->prepare('INSERT INTO settings_user VALUES (42,?,?)')->execute(['auth_credential_generation', $fingerprint . ':' . $generation]);
        expect(\auth_session_credential_generation(42, $password))->toBe($fingerprint)
            ->and(\auth_session_credential_generation(42, $password, $this->selected))->toBe($generation);
    });
});

test('missing configured default credential connection fails closed', function (): void {
    isolated(function (): void {
        $GLOBALS['database_sessions'] = [];
        $this->selected->beginTransaction();
        $this->selected->exec("INSERT INTO caller_marker VALUES ('caller')");
        expect(fn() => \auth_session_credential_generation(42, str_repeat('a', 32)))->toThrow(function (\RuntimeException $error): void {
            expect($error->getMessage())->toBe('Credential generation read could not be confirmed.');
        }, message: 'An absent configured connection must not read another database.');
        expect($this->selected->inTransaction())->toBeTrue()
            ->and($this->selected->query('SELECT value FROM caller_marker')->fetchColumn())->toBe('caller');
        $this->selected->rollBack();
    });
});

test('existing callers retain default connection selection', function (): void {
    isolated(function (): void {
        $unit = \auth_membership_begin();
        expect($unit['db'])->toBe($this->default)
            ->and($this->default->inTransaction())->toBeTrue()
            ->and($this->selected->inTransaction())->toBeFalse();
        \auth_membership_finish($unit, true);
        expect($this->default->inTransaction())->toBeFalse();
    });
});

test('mysql membership admits the policy table and refuses unlisted or shadowed tables', function (): void {
    isolated(function (): void {
        $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
        if (!$dsn) {
            $this->markTestSkipped('KADUPUL_TEST_MYSQL_DSN is required for the MySQL membership table checks.');
        }
        $user = getenv('KADUPUL_TEST_MYSQL_ADMIN_USER') ?: (getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root');
        $password = getenv('KADUPUL_TEST_MYSQL_ADMIN_PASSWORD') ?: (getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: '');
        $schema = 'membership_tables_' . bin2hex(random_bytes(8));
        $administrator = new \PDO($dsn, $user, $password, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $administrator->exec('CREATE DATABASE `' . $schema . '`');
        try {
            $database = new \PDO(preg_replace('/;dbname=[^;]*/', '', $dsn) . ';dbname=' . $schema, $user, $password, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_SILENT]);
            $sql = file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
            expect($sql)->toBeString()
                ->and(preg_match('/^CREATE TABLE `?user_auth_two_factor_policy`? \(.*?\n\s*\) ENGINE=[^;]*;/ms', $sql, $match))->toBe(1)
                ->and($database->exec($match[0]))->not->toBeFalse()
                ->and($database->exec('CREATE TABLE user_log (username VARCHAR(50) NOT NULL) ENGINE=InnoDB'))->not->toBeFalse();

            $unit = \auth_membership_begin(['user_auth_two_factor_policy'], $database);
            expect($database->inTransaction())->toBeTrue();
            \auth_membership_finish($unit, true);

            assertMembershipRefused($database, ['user_log'], 'Unsupported membership table');
            // A temporary table of the same name would take this session's writes out of the transaction.
            expect($database->exec('CREATE TEMPORARY TABLE user_auth_two_factor_policy (group_id INT UNSIGNED NOT NULL) ENGINE=InnoDB'))->not->toBeFalse();
            assertMembershipRefused($database, ['user_auth_two_factor_policy'], 'Membership changes require persistent InnoDB tables');
        } finally {
            $administrator->exec('DROP DATABASE `' . $schema . '`');
        }
    });
});

/** @param list<string> $tables */
function assertMembershipRefused(\PDO $database, array $tables, string $message): void
{
    expect(fn() => \auth_membership_begin($tables, $database))->toThrow(function (\RuntimeException $error) use (&$message): void {
        expect($error->getMessage())->toBe($message);
    }, message: 'The membership unit began on ' . implode(', ', $tables) . '.');
    expect($database->inTransaction())->toBeFalse();
}
