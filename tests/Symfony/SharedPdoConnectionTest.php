<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests;

use Kadupul\Platform\Infrastructure\Legacy\Dbal\SharedPdoConnection;
use Kadupul\Platform\Infrastructure\Legacy\Dbal\SharedPdoFailure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SharedPdoConnectionTest extends TestCase
{
    public function testEveryFetchShapeReadsTheSharedHandle(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec("CREATE TABLE t (id INTEGER, name TEXT); INSERT INTO t VALUES (1, 'a'), (2, 'b')");
        $connection = new SharedPdoConnection($pdo);
        $sql = 'SELECT id, name FROM t ORDER BY id';

        $result = $connection->query($sql);
        self::assertSame([1, 'a'], $result->fetchNumeric());
        self::assertSame(['id' => 2, 'name' => 'b'], $result->fetchAssociative());
        self::assertFalse($result->fetchAssociative());
        self::assertFalse($connection->query($sql . ' LIMIT 0')->fetchNumeric());
        self::assertSame([[1, 'a'], [2, 'b']], $connection->query($sql)->fetchAllNumeric());
        self::assertSame([['id' => 1, 'name' => 'a'], ['id' => 2, 'name' => 'b']], $connection->query($sql)->fetchAllAssociative());
        self::assertSame([1, 2], $connection->query($sql)->fetchFirstColumn());
        self::assertSame($pdo->getAttribute(\PDO::ATTR_SERVER_VERSION), $connection->getServerVersion());
    }

    /** @return array<string, array{string, string}> */
    public static function silentRefusals(): array
    {
        return ['a query' => ['query', 'Database query failed.'], 'a statement' => ['exec', 'Database statement execution failed.']];
    }

    #[DataProvider('silentRefusals')]
    public function testAFalseReturnIsAFailureAndLeavesTheErrorModeAlone(string $method, string $message): void
    {
        $pdo = $this->createMock(\PDO::class);
        $pdo->method('getAttribute')->willReturn(\PDO::ERRMODE_SILENT);
        $pdo->method($method)->willReturn(false);
        $modes = [];
        $pdo->method('setAttribute')->willReturnCallback(static function (int $attribute, mixed $value) use (&$modes): bool {
            $modes[] = $value;

            return true;
        });

        try {
            (new SharedPdoConnection($pdo))->$method('SELECT 1');
            self::fail('A refused statement was accepted.');
        } catch (SharedPdoFailure $error) {
            self::assertSame($message, $error->getMessage());
        }
        self::assertSame([\PDO::ERRMODE_EXCEPTION, \PDO::ERRMODE_SILENT], $modes);
    }
}
