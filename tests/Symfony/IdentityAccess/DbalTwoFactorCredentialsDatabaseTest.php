<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\IdentityAccess;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Kadupul\IdentityAccess\Infrastructure\Persistence\DbalTwoFactorCredentials;
use PHPUnit\Framework\TestCase;

/**
 * The second-factor store's conditional writes on MariaDB/MySQL, in a
 * test-owned schema populated from the shipped DDL: a confirmation or a new
 * set of recovery codes applies only to the enrolment state it expects.
 */
final class DbalTwoFactorCredentialsDatabaseTest extends TestCase
{
    private ?\PDO $administrator = null;
    private ?string $schema = null;
    private Connection $database;
    private DbalTwoFactorCredentials $credentials;

    protected function setUp(): void
    {
        $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
        if (!$dsn) {
            self::markTestSkipped('KADUPUL_TEST_MYSQL_DSN is required for database contracts.');
        }
        $user = getenv('KADUPUL_TEST_MYSQL_ADMIN_USER') ?: (getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root');
        $password = getenv('KADUPUL_TEST_MYSQL_ADMIN_PASSWORD') ?: (getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: '');
        $this->administrator = new \PDO($dsn, $user, $password, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        preg_match_all('/(\w+)=([^;]*)/', substr($dsn, strlen('mysql:')), $pairs, PREG_SET_ORDER);
        $options = array_column($pairs, 2, 1);
        $this->schema = 'two_factor_store_' . bin2hex(random_bytes(8));
        $this->administrator->exec('CREATE DATABASE `' . $this->schema . '`');
        $this->database = DriverManager::getConnection(['driver' => 'pdo_mysql', 'host' => $options['host'] ?? '127.0.0.1', 'port' => (int) ($options['port'] ?? 3306),
            'user' => $user, 'password' => $password, 'charset' => 'utf8mb4', 'dbname' => $this->schema]);
        $sql = file_get_contents(dirname(__DIR__, 3) . '/cacti.sql');
        self::assertIsString($sql);
        foreach (['user_auth_two_factor', 'user_auth_two_factor_recovery'] as $table) {
            self::assertSame(1, preg_match('/^CREATE TABLE `?' . $table . '`? \(.*?\n\s*\) ENGINE=[^;]*;/ms', $sql, $match));
            $this->database->executeStatement($match[0]);
        }
        $this->credentials = new DbalTwoFactorCredentials($this->database);
    }

    protected function tearDown(): void
    {
        if (isset($this->database)) {
            $this->database->close();
        }
        if ($this->schema !== null) {
            $this->administrator?->exec('DROP DATABASE `' . $this->schema . '`');
        }
    }

    public function testOnlyThePendingSecretThatWasShownCanBeConfirmed(): void
    {
        self::assertTrue($this->credentials->savePendingSecret(7, 'pending-a'));
        // Another tab started enrolment again: the secret shown first is no longer pending.
        self::assertTrue($this->credentials->savePendingSecret(7, 'pending-b'));

        self::assertFalse($this->credentials->confirm(7, 'pending-a', 100, ['hash-1']));
        self::assertFalse($this->credentials->find(7)?->confirmed);
        self::assertSame([], $this->credentials->unusedRecoveryCodes(7));

        self::assertTrue($this->credentials->confirm(7, 'pending-b', 100, ['hash-1', 'hash-2']));
        self::assertFalse($this->credentials->confirm(7, 'pending-b', 101, ['hash-3']), 'a confirmed factor is not confirmed twice');
        self::assertSame(['hash-1', 'hash-2'], array_values($this->credentials->unusedRecoveryCodes(7)));
        self::assertSame(100, $this->credentials->find(7)?->lastStep);
    }

    public function testRecoveryCodesAreReplacedOnlyForAConfirmedFactor(): void
    {
        self::assertTrue($this->credentials->savePendingSecret(7, 'pending'));
        self::assertFalse($this->credentials->replaceRecoveryCodes(7, ['hash-new']));
        self::assertFalse($this->credentials->replaceRecoveryCodes(8, ['hash-new']), 'an account without a factor gets no codes');
        self::assertSame([], $this->credentials->unusedRecoveryCodes(7));
        self::assertSame([], $this->credentials->unusedRecoveryCodes(8));

        self::assertTrue($this->credentials->confirm(7, 'pending', 100, ['hash-old']));
        $this->credentials->reset(7);
        self::assertFalse($this->credentials->replaceRecoveryCodes(7, ['hash-new']), 'a reset factor gets no codes');
        self::assertSame([], $this->credentials->unusedRecoveryCodes(7));
    }
}
