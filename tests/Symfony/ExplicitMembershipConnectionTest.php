<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ExplicitMembershipConnectionTest extends TestCase
{
    private \PDO $default;
    private \PDO $selected;

    protected function setUp(): void
    {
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
    }

    public function testExplicitConnectionDoesNotUseTheLegacyDefault(): void
    {
        $unit = \auth_membership_begin([], $this->selected);
        self::assertSame($this->selected, $unit['db']);
        self::assertFalse($this->default->inTransaction());
        self::assertTrue($this->selected->inTransaction());
        $this->selected->exec("INSERT INTO caller_marker VALUES ('selected')");
        \auth_membership_finish($unit, true);
        self::assertFalse($this->selected->inTransaction());
        self::assertSame('selected', $this->selected->query('SELECT value FROM caller_marker')->fetchColumn());
        self::assertSame(0, (int) $this->default->query('SELECT COUNT(*) FROM caller_marker')->fetchColumn());
    }

    public function testExplicitConnectionDoesNotCreateOrReadRegistryGlobals(): void
    {
        $keys = ['database_hostname', 'database_port', 'database_default', 'database_sessions'];
        foreach ($keys as $key) {
            unset($GLOBALS[$key]);
        }
        $unit = \auth_membership_begin([], $this->selected);
        self::assertSame($this->selected, $unit['db']);
        \auth_membership_finish($unit, false);
        foreach ($keys as $key) {
            self::assertArrayNotHasKey($key, $GLOBALS);
        }
    }

    public function testBorrowedExplicitTransactionPreservesCallerWorkOnRollback(): void
    {
        $this->selected->beginTransaction();
        $this->selected->exec("INSERT INTO caller_marker VALUES ('caller')");
        $unit = \auth_membership_begin([], $this->selected);
        self::assertFalse($unit['owned']);
        $this->selected->exec("INSERT INTO caller_marker VALUES ('unit')");
        \auth_membership_finish($unit, false);
        self::assertTrue($this->selected->inTransaction());
        self::assertSame(['caller'], $this->selected->query('SELECT value FROM caller_marker')->fetchAll(\PDO::FETCH_COLUMN));
        self::assertFalse($this->default->inTransaction());
        $this->selected->rollBack();
    }

    public function testExplicitCredentialGenerationDoesNotTouchRegistryGlobals(): void
    {
        $password = str_repeat('a', 32);
        $fingerprint = \auth_session_credential_key($password);
        $generation = str_repeat('b', 64);
        $this->selected->prepare('INSERT INTO settings_user VALUES (42,?,?)')->execute(['auth_credential_generation', $fingerprint . ':' . $generation]);
        $keys = ['database_hostname', 'database_port', 'database_default', 'database_sessions'];
        foreach ($keys as $key) {
            unset($GLOBALS[$key]);
        }
        self::assertSame($generation, \auth_session_credential_generation(42, $password, $this->selected));
        foreach ($keys as $key) {
            self::assertArrayNotHasKey($key, $GLOBALS);
        }
    }

    public function testCredentialGenerationRetainsTheLegacyDefaultWhenNoPdoIsSupplied(): void
    {
        $password = str_repeat('a', 32);
        $fingerprint = \auth_session_credential_key($password);
        $generation = str_repeat('b', 64);
        $this->selected->prepare('INSERT INTO settings_user VALUES (42,?,?)')->execute(['auth_credential_generation', $fingerprint . ':' . $generation]);
        self::assertSame($fingerprint, \auth_session_credential_generation(42, $password));
        self::assertSame($generation, \auth_session_credential_generation(42, $password, $this->selected));
    }

    public function testMissingConfiguredDefaultCredentialConnectionFailsClosed(): void
    {
        $GLOBALS['database_sessions'] = [];
        $this->selected->beginTransaction();
        $this->selected->exec("INSERT INTO caller_marker VALUES ('caller')");
        try {
            \auth_session_credential_generation(42, str_repeat('a', 32));
            self::fail('An absent configured connection must not read another database.');
        } catch (\RuntimeException $error) {
            self::assertSame('Credential generation read could not be confirmed.', $error->getMessage());
        }
        self::assertTrue($this->selected->inTransaction());
        self::assertSame('caller', $this->selected->query('SELECT value FROM caller_marker')->fetchColumn());
        $this->selected->rollBack();
    }

    public function testExistingCallersRetainDefaultConnectionSelection(): void
    {
        $unit = \auth_membership_begin();
        self::assertSame($this->default, $unit['db']);
        self::assertTrue($this->default->inTransaction());
        self::assertFalse($this->selected->inTransaction());
        \auth_membership_finish($unit, true);
        self::assertFalse($this->default->inTransaction());
    }

    public function testMysqlMembershipAdmitsThePolicyTableAndRefusesUnlistedOrShadowedTables(): void
    {
        $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
        if (!$dsn) {
            self::markTestSkipped('KADUPUL_TEST_MYSQL_DSN is required for the MySQL membership table checks.');
        }
        $user = getenv('KADUPUL_TEST_MYSQL_ADMIN_USER') ?: (getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root');
        $password = getenv('KADUPUL_TEST_MYSQL_ADMIN_PASSWORD') ?: (getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: '');
        $schema = 'membership_tables_' . bin2hex(random_bytes(8));
        $administrator = new \PDO($dsn, $user, $password, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $administrator->exec('CREATE DATABASE `' . $schema . '`');
        try {
            $database = new \PDO(preg_replace('/;dbname=[^;]*/', '', $dsn) . ';dbname=' . $schema, $user, $password, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_SILENT]);
            $sql = file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
            self::assertIsString($sql);
            self::assertSame(1, preg_match('/^CREATE TABLE `?user_auth_two_factor_policy`? \(.*?\n\s*\) ENGINE=[^;]*;/ms', $sql, $match));
            self::assertNotFalse($database->exec($match[0]));
            self::assertNotFalse($database->exec('CREATE TABLE user_log (username VARCHAR(50) NOT NULL) ENGINE=InnoDB'));

            $unit = \auth_membership_begin(['user_auth_two_factor_policy'], $database);
            self::assertTrue($database->inTransaction());
            \auth_membership_finish($unit, true);

            $this->assertMembershipRefused($database, ['user_log'], 'Unsupported membership table');
            // A temporary table of the same name would take this session's writes out of the transaction.
            self::assertNotFalse($database->exec('CREATE TEMPORARY TABLE user_auth_two_factor_policy (group_id INT UNSIGNED NOT NULL) ENGINE=InnoDB'));
            $this->assertMembershipRefused($database, ['user_auth_two_factor_policy'], 'Membership changes require persistent InnoDB tables');
        } finally {
            $administrator->exec('DROP DATABASE `' . $schema . '`');
        }
    }

    /** @param list<string> $tables */
    private function assertMembershipRefused(\PDO $database, array $tables, string $message): void
    {
        try {
            \auth_membership_begin($tables, $database);
            self::fail('The membership unit began on ' . implode(', ', $tables) . '.');
        } catch (\RuntimeException $error) {
            self::assertSame($message, $error->getMessage());
        }
        self::assertFalse($database->inTransaction());
    }
}
