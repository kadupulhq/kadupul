<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\IdentityAccess\DbalTwoFactorCredentialsDatabase;

use Doctrine\DBAL\DriverManager;
use Kadupul\IdentityAccess\Infrastructure\Persistence\DbalTwoFactorCredentials;

// The second-factor store's conditional writes on MariaDB/MySQL, in a
// test-owned schema populated from the shipped DDL: a confirmation or a new
// set of recovery codes applies only to the enrolment state it expects.

beforeEach(function (): void {
    $this->administrator = null;
    $this->schema = null;
    $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
    if (!$dsn) {
        $this->markTestSkipped('KADUPUL_TEST_MYSQL_DSN is required for database contracts.');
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
    expect($sql)->toBeString();
    foreach (['user_auth_two_factor', 'user_auth_two_factor_recovery'] as $table) {
        expect(preg_match('/^CREATE TABLE `?' . $table . '`? \(.*?\n\s*\) ENGINE=[^;]*;/ms', $sql, $match))->toBe(1);
        $this->database->executeStatement($match[0]);
    }
    $this->credentials = new DbalTwoFactorCredentials($this->database);
});

afterEach(function (): void {
    if (isset($this->database)) {
        $this->database->close();
    }
    if ($this->schema !== null) {
        $this->administrator?->exec('DROP DATABASE `' . $this->schema . '`');
    }
});

test('only the pending secret that was shown can be confirmed', function (): void {
    expect($this->credentials->savePendingSecret(7, 'pending-a'))->toBeTrue();
    // Another tab started enrolment again: the secret shown first is no longer pending.
    expect($this->credentials->savePendingSecret(7, 'pending-b'))->toBeTrue();

    expect($this->credentials->confirm(7, 'pending-a', 100, ['hash-1']))->toBeFalse()
        ->and($this->credentials->find(7)?->confirmed)->toBeFalse()
        ->and($this->credentials->unusedRecoveryCodes(7))->toBe([]);

    expect($this->credentials->confirm(7, 'pending-b', 100, ['hash-1', 'hash-2']))->toBeTrue()
        ->and($this->credentials->confirm(7, 'pending-b', 101, ['hash-3']))->toBeFalse('a confirmed factor is not confirmed twice')
        ->and(array_values($this->credentials->unusedRecoveryCodes(7)))->toBe(['hash-1', 'hash-2'])
        ->and($this->credentials->find(7)?->lastStep)->toBe(100);
});

test('recovery codes are replaced only for a confirmed factor', function (): void {
    expect($this->credentials->savePendingSecret(7, 'pending'))->toBeTrue()
        ->and($this->credentials->replaceRecoveryCodes(7, ['hash-new']))->toBeFalse()
        ->and($this->credentials->replaceRecoveryCodes(8, ['hash-new']))->toBeFalse('an account without a factor gets no codes')
        ->and($this->credentials->unusedRecoveryCodes(7))->toBe([])
        ->and($this->credentials->unusedRecoveryCodes(8))->toBe([]);

    expect($this->credentials->confirm(7, 'pending', 100, ['hash-old']))->toBeTrue();
    $this->credentials->reset(7);
    expect($this->credentials->replaceRecoveryCodes(7, ['hash-new']))->toBeFalse('a reset factor gets no codes')
        ->and($this->credentials->unusedRecoveryCodes(7))->toBe([]);
});
