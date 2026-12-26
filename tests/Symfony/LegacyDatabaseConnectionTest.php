<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\LegacyDatabaseConnection;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;
use Kadupul\Platform\Infrastructure\Legacy\Dbal\LegacyDatabaseCall;
use Kadupul\Platform\Infrastructure\Legacy\Dbal\LegacyDatabaseConnection;

// Engine-independent checks; tests/integration/LegacyDbalConnectionDatabaseTest
// proves the same contracts against MariaDB and MySQL with lib/database.php.

beforeEach(function (): void {
    $this->pdo = new \PDO('sqlite::memory:');
    $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_SILENT);
    $this->pdo->exec('CREATE TABLE items (id INTEGER PRIMARY KEY, name TEXT)');
    $this->pdo->exec("INSERT INTO items (name) VALUES ('one')");
});

test('dbal runs on the given handle and leaves it silent', function (): void {
    $connection = LegacyDatabaseConnection::open($this->pdo);
    expect($connection->fetchOne('SELECT name FROM items WHERE id = ?', [1]))->toBe('one')
        ->and($connection->getNativeConnection())->toBe($this->pdo)
        ->and($this->pdo->getAttribute(\PDO::ATTR_ERRMODE))->toBe(\PDO::ERRMODE_SILENT);
    foreach ([static fn(Connection $c) => $c->fetchOne('SELECT nope FROM missing'), static fn(Connection $c) => $c->executeStatement('UPDATE missing SET x = 1'), static fn(Connection $c) => $c->executeStatement('DROP TABLE missing'), static fn(Connection $c) => $c->commit()] as $failing) {
        expect(fn() => $failing($connection))->toThrow(DbalException::class, message: 'A failing call must raise.');
        expect($this->pdo->getAttribute(\PDO::ATTR_ERRMODE))->toBe(\PDO::ERRMODE_SILENT)
            ->and($this->pdo->query('SELECT nope FROM missing'))->toBeFalse();
    }
});

test('failures return the helper values and always log', function (): void {
    $lines = [];
    $call = new LegacyDatabaseCall(static function (string $line, bool $output, string $environ, int|string $level) use (&$lines): void {
        $lines[] = [$line, $environ, $level];
    });
    $fail = static fn(Connection $c) => $c->fetchOne('SELECT nope FROM missing');
    expect($call->cell($fail, true, $this->pdo))->toBeFalse()
        ->and($call->row($fail, true, $this->pdo))->toBeFalse()
        ->and($call->assoc($fail, true, $this->pdo))->toBeFalse()
        ->and($call->execute($fail, true, $this->pdo))->toBeFalse()
        ->and($lines)->toHaveCount(8)
        ->and(array_slice($lines[0], 1))->toBe(['DBCALL', 5])
        ->and(array_slice($lines[1], 1))->toBe(['DBCALL', ''])
        ->and($lines[6][0])->toStartWith('ERROR: A DB Exec Failed!, Error: ');
    expect($lines[6][0])->toContain("SQL: 'SELECT nope FROM missing'");
    $lines = [];
    expect($call->cell($fail, false, $this->pdo))->toBeFalse()
        ->and($lines)->toHaveCount(1)
        ->and($this->pdo->getAttribute(\PDO::ATTR_ERRMODE))->toBe(\PDO::ERRMODE_SILENT);
});

test('empty results keep the helper shapes', function (): void {
    $call = new LegacyDatabaseCall(static fn() => test()->fail('Nothing failed.'));
    expect($call->cell(static fn(Connection $c) => $c->fetchOne('SELECT name FROM items WHERE id = 9'), true, $this->pdo))->toBeFalse()
        ->and($call->row(static fn(Connection $c) => $c->fetchAssociative('SELECT name FROM items WHERE id = 9'), true, $this->pdo))->toBe([])
        ->and($call->assoc(static fn(Connection $c) => $c->fetchAllAssociative('SELECT name FROM items WHERE id = 9'), true, $this->pdo))->toBe([])
        ->and($call->execute(static fn(Connection $c) => $c->executeStatement('UPDATE items SET name = name'), true, $this->pdo))->toBeTrue();
});

test('other exceptions are not translated', function (): void {
    $this->expectException(\DomainException::class);
    (new LegacyDatabaseCall(static fn() => test()->fail('Not a database failure.')))->cell(static fn() => throw new \DomainException('refused'), true, $this->pdo);
});

// The bridge reuses a session; it must have no way to make one or to
// learn the credentials another one would need.
test('the bridge cannot dial or read credentials', function (): void {
    $files = glob(dirname(__DIR__, 2) . '/src/Platform/Infrastructure/Legacy/Dbal/*.php');
    expect($files)->toHaveCount(7);
    foreach ($files as $file) {
        $source = (string) file_get_contents($file);
        foreach (['new \PDO', 'new PDO', 'DriverManager', 'config.php', 'InstallationConfiguration', 'InstallationDatabase', 'database_password', 'database_username', 'database_details', 'db_connect_real', 'db_check_reconnect', 'include', 'require'] as $forbidden) {
            expect($source)->not->toInclude($forbidden, basename($file));
        }
    }
});

test('no connection is selected before any session is opened', function (): void {
    $before = $GLOBALS['database_sessions'] ?? null;
    unset($GLOBALS['database_sessions']);
    try {
        expect(\Kadupul\Platform\Infrastructure\Legacy\Dbal\LegacyDatabaseConnection::select())->toBeNull();
    } finally {
        $GLOBALS['database_sessions'] = $before;
    }
});
