<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\BrowserAuthenticationSql;

use Kadupul\IdentityAccess\Infrastructure\Legacy\AuthenticationDatabaseSessionHandler;
use Kadupul\IdentityAccess\Infrastructure\Legacy\BrowserAuthenticationSql;
use Kadupul\Platform\Contract\DatabaseConnection;
use PDO;
use PDOException;
use PDOStatement;
use RuntimeException;

test('successful execute with failed sql state is refused', function (): void {
    $statement = $this->createMock(PDOStatement::class);
    $statement->method('execute')->willReturn(true);
    $statement->method('errorCode')->willReturn('08006');
    $statement->method('errorInfo')->willReturn(['08006', 7, 'native failure']);
    $database = $this->createMock(PDO::class);
    $database->method('prepare')->willReturn($statement);
    expect(fn() => BrowserAuthenticationSql::execute($database, 'SELECT 1'))->toThrow(function (PDOException $failure): void {
        expect($failure->errorInfo)->toBe(['08006', 7, 'native failure'])
            ->and($failure->getMessage())->not->toContain('native failure');
    }, message: 'A failed driver state must not be accepted.');
});

test('real silent failed write retains native failure', function (): void {
    $database = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT]);
    $database->exec('CREATE TABLE sessions (id TEXT PRIMARY KEY)');
    $database->exec("CREATE TRIGGER deny_insert BEFORE INSERT ON sessions BEGIN SELECT RAISE(ABORT, 'refused'); END");
    expect(fn() => BrowserAuthenticationSql::execute($database, 'INSERT INTO sessions VALUES (?)', ['fixture']))->toThrow(function (PDOException $failure) use (&$database): void {
        expect($failure->errorInfo[0])->toBe('23000')
            ->and((int) $database->query('SELECT COUNT(*) FROM sessions')->fetchColumn())->toBe(0);
    }, message: 'The real failed write must be refused.');
});

test('ignored session insert cannot claim persistence', function (): void {
    $database = new PDO('sqlite::memory:');
    $database->exec('CREATE TABLE sessions (id TEXT PRIMARY KEY, remote_addr TEXT, access INTEGER, data TEXT, user_id INTEGER, user_agent TEXT)');
    $database->exec('CREATE TRIGGER ignore_insert BEFORE INSERT ON sessions BEGIN SELECT RAISE(IGNORE); END');
    $connection = new class ($database) implements DatabaseConnection {
        public function __construct(private PDO $database) {}
        public function get(): PDO
        {
            return $this->database;
        }
    };
    $handler = new AuthenticationDatabaseSessionHandler($connection);
    $previous = $_SESSION ?? null;
    $_SESSION = ['sess_user_id' => 9];
    try {
        expect(fn() => $handler->write('generatedfixtureid', 'sess_user_id|i:9;'))->toThrow(function (RuntimeException $failure) use (&$handler, &$database): void {
            expect($handler->written)->toBeFalse()
                ->and((int) $database->query('SELECT COUNT(*) FROM sessions')->fetchColumn())->toBe(0);
        }, message: 'A zero-row insertion must not create an authenticated session.');
    } finally {
        if ($previous === null) {
            unset($_SESSION);
        } else {
            $_SESSION = $previous;
        }
    }
});

dataset('unconfirmed states', function (): iterable {
    yield 'unknown state' => [null];
    yield 'late connection failure' => ['08006'];
    yield 'driver failure' => ['HY000'];
});

test('positive execute cannot confirm unknown or failed state', function (?string $state): void {
    $statement = $this->createMock(PDOStatement::class);
    $statement->method('execute')->willReturn(true);
    $statement->method('errorCode')->willReturn($state);
    $statement->method('errorInfo')->willReturn([$state, 7, 'native state']);
    $database = $this->createMock(PDO::class);
    $database->method('prepare')->willReturn($statement);
    $this->expectException(PDOException::class);
    BrowserAuthenticationSql::execute($database, 'SELECT 1');
})->with('unconfirmed states');

test('successful looking read cannot confirm unknown or failed state', function (?string $state): void {
    $statement = $this->createMock(PDOStatement::class);
    $statement->method('fetchColumn')->willReturn(1);
    $statement->method('errorCode')->willReturn($state);
    $statement->method('errorInfo')->willReturn([$state, 7, 'native state']);
    $this->expectException(PDOException::class);
    BrowserAuthenticationSql::column($statement);
})->with('unconfirmed states');

test('connection confirmation rejects unknown or failed state', function (?string $state): void {
    $database = $this->createMock(PDO::class);
    $database->method('errorCode')->willReturn($state);
    $database->method('errorInfo')->willReturn([$state, 7, 'native state']);
    expect(fn() => BrowserAuthenticationSql::confirmConnection($database))->toThrow(function (PDOException $failure) use (&$state): void {
        expect($failure->errorInfo)->toBe([$state, 7, 'native state']);
    }, message: 'Unknown or failed connection state must be refused.');
})->with('unconfirmed states');

test('real successful operations have confirmed native states', function (): void {
    $database = new PDO('sqlite::memory:');
    $statement = BrowserAuthenticationSql::execute($database, 'SELECT 1');
    expect($statement->errorCode())->toBe('00000')
        ->and(BrowserAuthenticationSql::column($statement))->toBe(1)
        ->and($statement->errorCode())->toBe('00000')
        ->and($database->beginTransaction())->toBeTrue()
        ->and($database->errorCode())->toBe('00000');
    BrowserAuthenticationSql::confirmConnection($database);
    expect($database->commit())->toBeTrue()
        ->and($database->errorCode())->toBe('00000');
    BrowserAuthenticationSql::confirmConnection($database);
    expect($database->beginTransaction())->toBeTrue()
        ->and($database->rollBack())->toBeTrue()
        ->and($database->errorCode())->toBe('00000');
    BrowserAuthenticationSql::confirmConnection($database);
});
