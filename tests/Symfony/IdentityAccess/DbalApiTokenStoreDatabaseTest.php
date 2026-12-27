<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\IdentityAccess\DbalApiTokenStoreDatabase;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Kadupul\IdentityAccess\Application\Command\ApiTokenRefusal;
use Kadupul\IdentityAccess\Domain\ApiToken\ApiToken;
use Kadupul\IdentityAccess\Domain\CredentialGeneration;
use Kadupul\IdentityAccess\Infrastructure\Persistence\DbalApiTokenStore;

// The API token store on MariaDB/MySQL, in a test-owned schema from cacti.sql.

const NOW = 1_800_000_000;

beforeEach(function (): void {
    $this->administrator = null;
    $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
    if (!$dsn) {
        $this->markTestSkipped('KADUPUL_TEST_MYSQL_DSN is required for database contracts.');
    }
    $user = getenv('KADUPUL_TEST_MYSQL_ADMIN_USER') ?: (getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root');
    $password = getenv('KADUPUL_TEST_MYSQL_ADMIN_PASSWORD') ?: (getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: '');
    $this->administrator = new \PDO($dsn, $user, $password, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    preg_match_all('/(\w+)=([^;]*)/', substr($dsn, strlen('mysql:')), $pairs, PREG_SET_ORDER);
    $options = array_column($pairs, 2, 1);
    $this->schema = 'api_token_store_' . bin2hex(random_bytes(8));
    $this->administrator->exec('CREATE DATABASE `' . $this->schema . '` CHARACTER SET utf8mb4');
    $this->connect = fn(): Connection => DriverManager::getConnection(['driver' => 'pdo_mysql', 'host' => $options['host'] ?? '127.0.0.1', 'port' => (int) ($options['port'] ?? 3306),
        'user' => $user, 'password' => $password, 'charset' => 'utf8mb4', 'dbname' => $this->schema]);
    $this->database = ($this->connect)();
    $sql = (string) file_get_contents(dirname(__DIR__, 3) . '/cacti.sql');
    foreach (['user_auth', 'user_api_token'] as $table) {
        expect(preg_match('/^CREATE TABLE `?' . $table . '`? \(.*?\n\s*\) ENGINE=[^;]*;/ms', $sql, $match))->toBe(1);
        $this->database->executeStatement($match[0]);
    }
    foreach ([7, 8] as $id) {
        $this->database->insert('user_auth', ['id' => $id, 'username' => 'user' . $id]);
    }
    $this->store = new DbalApiTokenStore($this->database);
});

afterEach(function (): void {
    if ($this->administrator !== null) {
        $this->database->close();
        $this->administrator->exec('DROP DATABASE `' . $this->schema . '`');
    }
});

test('a stored token is found by its hash with every field', function (): void {
    $id = add(7, 'a');
    $token = $this->store->findByHash(str_repeat('a', 64));

    expect($token)->toBeInstanceOf(ApiToken::class)
        ->and([$token->id, $token->userId, $token->name, $token->created, $token->expires, $token->lastUsed, $token->revoked])->toBe([$id, 7, 'token a', NOW, NOW + 100, null, null])
        ->and($token->generation->toHex())->toBe(str_repeat('c', 64))
        ->and($this->store->findByHash(str_repeat('b', 64)))->toBeNull();
});

test('only the owner can revoke a token, once', function (): void {
    $id = add(7, 'a');

    expect($this->store->revoke(8, $id, NOW + 1))->toBeFalse()
        ->and($this->store->findByHash(str_repeat('a', 64))?->revoked)->toBeNull()
        ->and($this->store->revoke(7, $id, NOW + 1))->toBeTrue()
        ->and($this->store->revoke(7, $id, NOW + 2))->toBeFalse()
        ->and($this->store->findByHash(str_repeat('a', 64))?->revoked)->toBe(NOW + 1);
});

test('the list has the unrevoked tokens of the account, newest first', function (): void {
    $first = add(7, 'a');
    $revoked = add(7, 'b');
    $last = add(7, 'd');
    add(8, 'e');
    $this->store->revoke(7, $revoked, NOW);

    expect(array_map(static fn(ApiToken $token): int => $token->id, $this->store->forUser(7, CredentialGeneration::fromHex(str_repeat('c', 64)))))->toBe([$last, $first]);
});

test('the limit counts only usable tokens of the same account', function (): void {
    add(8, 'e');
    add(7, 'f', expires: NOW);
    $revoked = add(7, 'b');
    $this->store->revoke(7, $revoked, NOW);

    expect(add(7, 'a', limit: 1))->toBeInt()
        ->and(add(7, 'd', limit: 1))->toBe(ApiTokenRefusal::Limit)
        ->and($this->store->findByHash(str_repeat('d', 64)))->toBeNull();
});

test('a name is free again once its token is revoked or expired', function (): void {
    $first = add(7, 'a', name: 'backup');

    expect(add(7, 'b', name: 'backup'))->toBe(ApiTokenRefusal::NameTaken)
        ->and(add(8, 'd', name: 'backup'))->toBeInt()
        ->and(add(7, 'e', expires: NOW, name: 'export'))->toBeInt()
        ->and(add(7, 'f', name: 'export'))->toBeInt();
    $this->store->revoke(7, $first, NOW);
    expect(add(7, 'b', name: 'backup'))->toBeInt();
});

test('tokens of a replaced generation are not listed and do not block new ones', function (): void {
    add(7, 'a', name: 'backup');
    $this->database->executeStatement("UPDATE user_api_token SET credential_generation = REPEAT('d', 64)");
    $new = add(7, 'b', limit: 1, name: 'backup');

    expect($new)->toBeInt()
        ->and(array_map(static fn(ApiToken $token): int => $token->id, $this->store->forUser(7, CredentialGeneration::fromHex(str_repeat('c', 64)))))->toBe([$new]);
});

test('a missing account gets no token', function (): void {
    expect(add(99, 'a'))->toBe(ApiTokenRefusal::Account);
});

test('an account that may no longer sign in gets no token', function (string $change): void {
    $this->database->executeStatement('UPDATE user_auth SET ' . $change . ' WHERE id = 7');

    expect(add(7, 'a'))->toBe(ApiTokenRefusal::Account)
        ->and(add(8, 'b'))->toBeInt();
})->with(["enabled = ''", "locked = 'on'", "must_change_password = 'on'"]);

test('issuing waits for a concurrent request of the same account', function (): void {
    $other = ($this->connect)();
    $other->beginTransaction();
    $other->fetchOne('SELECT id FROM user_auth WHERE id = 7 FOR UPDATE');
    $this->database->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');

    try {
        expect(fn() => add(7, 'a'))->toThrow(LockWaitTimeoutException::class);
        expect(add(8, 'e'))->toBeInt();
    } finally {
        $other->rollBack();
        $other->close();
    }
    expect(add(7, 'a'))->toBeInt();
});

test('a row that does not hold a token is an error, not a usable token', function (string $change, string $value): void {
    add(7, 'a');
    $this->database->executeStatement('ALTER TABLE user_api_token MODIFY ' . $change);
    $this->database->executeStatement('UPDATE user_api_token SET ' . $value);

    expect(fn() => $this->store->findByHash(str_repeat('a', 64)))->toThrow(\UnexpectedValueException::class, 'An API token column held an unexpected value.');
})->with([
    'no name' => ['name varchar(100) NULL', 'name = NULL'],
    'expiry that is not a time' => ['expires varchar(20) NOT NULL', "expires = '9e9'"],
]);

test('a use is recorded at most once a minute', function (): void {
    $id = add(7, 'a');
    $lastUsed = fn(): ?int => $this->store->findByHash(str_repeat('a', 64))?->lastUsed;

    $this->store->touch($id, NOW);
    expect($lastUsed())->toBe(NOW);
    $this->store->touch($id, NOW + 59);
    expect($lastUsed())->toBe(NOW);
    $this->store->touch($id, NOW + 60);
    expect($lastUsed())->toBe(NOW + 60);
});

function add(int $userId, string $digit, int $expires = NOW + 100, int $limit = 20, ?string $name = null): int|ApiTokenRefusal
{
    return test()->store->add($userId, $name ?? 'token ' . $digit, str_repeat($digit, 64), CredentialGeneration::fromHex(str_repeat('c', 64)), NOW, $expires, $limit);
}
