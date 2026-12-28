<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\PrimaryWriteGuard;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Infrastructure\Persistence\PrimaryWriteGuard;

// The checks the RRD check purge and the RRD Cleaner make before opening their write transaction.

test('a write inside a caller transaction is refused', function (): void {
    $database = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $database->beginTransaction();
    try {
        assertRefused($database, 1, 'RRD Cleaner requires its own transaction.');
        expect($database->isTransactionActive())->toBeTrue('the caller keeps its transaction');
    } finally {
        $database->rollBack();
    }
});

test('a non mysql connection needs no engine or collector check', function (): void {
    $database = $this->createMock(Connection::class);
    $database->method('isTransactionActive')->willReturn(false);
    $database->method('getDatabasePlatform')->willReturn(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true])->getDatabasePlatform());
    $database->expects($this->never())->method('fetchNumeric');
    $database->expects($this->never())->method('executeStatement');

    // A remote collector setting is not consulted: only MySQL has collectors.
    PrimaryWriteGuard::prepare($database, configuration(2), ['data_source_purge_temp'], 'RRD Cleaner');
});

test('mysql writes run only on the primary collector', function (): void {
    $database = mysql();
    $database->expects($this->never())->method('fetchNumeric');
    $database->expects($this->never())->method('executeStatement');

    assertRefused($database, 2, 'RRD Cleaner requires the primary collector.');
});

test('every written and authorization table must be innodb', function (): void {
    $database = mysql();
    $database->method('fetchNumeric')->willReturnCallback(static fn(string $sql): array => str_contains($sql, '`user_auth_realm`')
        ? ['user_auth_realm', "CREATE TABLE `user_auth_realm` (\n  `user_id` int\n) ENGINE=MyISAM"]
        : ['table', "CREATE TABLE `table` (\n  `id` int\n) ENGINE=InnoDB"]);
    $database->expects($this->never())->method('executeStatement');

    assertRefused($database, 1, 'RRD Cleaner requires transactional tables.');
});

test('innodb tables on the primary set repeatable read', function (): void {
    $database = mysql();
    $checked = [];
    $database->method('fetchNumeric')->willReturnCallback(static function (string $sql) use (&$checked): array {
        $checked[] = $sql;
        return ['table', "CREATE TABLE `table` (\n  `id` int\n) ENGINE=InnoDB"];
    });
    $database->expects($this->once())->method('executeStatement')->with('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');

    PrimaryWriteGuard::prepare($database, configuration(1), ['data_source_purge_temp'], 'RRD Cleaner');
    expect($checked)->toBe(array_map(static fn(string $table): string => 'SHOW CREATE TABLE `' . $table . '`', ['data_source_purge_temp', ...PrimaryWriteGuard::AUTHORIZATION_TABLES]));
});

function assertRefused(Connection $database, int $collector, string $message): void
{
    expect(fn() => PrimaryWriteGuard::prepare($database, configuration($collector), ['data_source_purge_temp'], 'RRD Cleaner'))->toThrow(function (\RuntimeException $error) use (&$message): void {
        expect($error->getMessage())->toBe($message);
    }, message: 'The write was prepared.');
}

function mysql(): Connection&\PHPUnit\Framework\MockObject\MockObject
{
    $database = test()->createMock(Connection::class);
    $database->method('isTransactionActive')->willReturn(false);
    $database->method('getDatabasePlatform')->willReturn(new MariaDBPlatform());
    $database->method('quoteSingleIdentifier')->willReturnCallback(static fn(string $name): string => '`' . $name . '`');

    return $database;
}

function configuration(int $collector): LegacyConfiguration
{
    $configuration = test()->createMock(LegacyConfiguration::class);
    $configuration->method('values')->willReturn(['collector_id' => $collector]);

    return $configuration;
}
