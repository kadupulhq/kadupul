<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\SharedPdoConnection;

use Kadupul\Platform\Infrastructure\Legacy\Dbal\SharedPdoConnection;
use Kadupul\Platform\Infrastructure\Legacy\Dbal\SharedPdoFailure;

test('every fetch shape reads the shared handle', function (): void {
    $pdo = new \PDO('sqlite::memory:');
    $pdo->exec("CREATE TABLE t (id INTEGER, name TEXT); INSERT INTO t VALUES (1, 'a'), (2, 'b')");
    $connection = new SharedPdoConnection($pdo);
    $sql = 'SELECT id, name FROM t ORDER BY id';

    $result = $connection->query($sql);
    expect($result->fetchNumeric())->toBe([1, 'a'])
        ->and($result->fetchAssociative())->toBe(['id' => 2, 'name' => 'b'])
        ->and($result->fetchAssociative())->toBeFalse()
        ->and($connection->query($sql . ' LIMIT 0')->fetchNumeric())->toBeFalse()
        ->and($connection->query($sql)->fetchAllNumeric())->toBe([[1, 'a'], [2, 'b']])
        ->and($connection->query($sql)->fetchAllAssociative())->toBe([['id' => 1, 'name' => 'a'], ['id' => 2, 'name' => 'b']])
        ->and($connection->query($sql)->fetchFirstColumn())->toBe([1, 2])
        ->and($connection->getServerVersion())->toBe($pdo->getAttribute(\PDO::ATTR_SERVER_VERSION));
});

dataset('silent refusals', function (): array {
    return ['a query' => ['query', 'Database query failed.'], 'a statement' => ['exec', 'Database statement execution failed.']];
});

test('a false return is a failure and leaves the error mode alone', function (string $method, string $message): void {
    $pdo = $this->createMock(\PDO::class);
    $pdo->method('getAttribute')->willReturn(\PDO::ERRMODE_SILENT);
    $pdo->method($method)->willReturn(false);
    $modes = [];
    $pdo->method('setAttribute')->willReturnCallback(static function (int $attribute, mixed $value) use (&$modes): bool {
        $modes[] = $value;

        return true;
    });

    expect(fn() => (new SharedPdoConnection($pdo))->$method('SELECT 1'))->toThrow(function (SharedPdoFailure $error) use (&$message): void {
        expect($error->getMessage())->toBe($message);
    }, message: 'A refused statement was accepted.');
    expect($modes)->toBe([\PDO::ERRMODE_EXCEPTION, \PDO::ERRMODE_SILENT]);
})->with('silent refusals');
