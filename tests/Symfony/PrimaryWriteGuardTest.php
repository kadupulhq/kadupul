<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Infrastructure\Persistence\PrimaryWriteGuard;
use PHPUnit\Framework\TestCase;

/** The checks the RRD check purge and the RRD Cleaner make before opening their write transaction. */
final class PrimaryWriteGuardTest extends TestCase
{
    public function testAWriteInsideACallerTransactionIsRefused(): void
    {
        $database = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $database->beginTransaction();
        try {
            $this->assertRefused($database, 1, 'RRD Cleaner requires its own transaction.');
            self::assertTrue($database->isTransactionActive(), 'the caller keeps its transaction');
        } finally {
            $database->rollBack();
        }
    }

    public function testANonMysqlConnectionNeedsNoEngineOrCollectorCheck(): void
    {
        $database = $this->createMock(Connection::class);
        $database->method('isTransactionActive')->willReturn(false);
        $database->method('getDatabasePlatform')->willReturn(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true])->getDatabasePlatform());
        $database->expects(self::never())->method('fetchNumeric');
        $database->expects(self::never())->method('executeStatement');

        // A remote collector setting is not consulted: only MySQL has collectors.
        PrimaryWriteGuard::prepare($database, $this->configuration(2), ['data_source_purge_temp'], 'RRD Cleaner');
    }

    public function testMysqlWritesRunOnlyOnThePrimaryCollector(): void
    {
        $database = $this->mysql();
        $database->expects(self::never())->method('fetchNumeric');
        $database->expects(self::never())->method('executeStatement');

        $this->assertRefused($database, 2, 'RRD Cleaner requires the primary collector.');
    }

    public function testEveryWrittenAndAuthorizationTableMustBeInnodb(): void
    {
        $database = $this->mysql();
        $database->method('fetchNumeric')->willReturnCallback(static fn(string $sql): array => str_contains($sql, '`user_auth_realm`')
            ? ['user_auth_realm', "CREATE TABLE `user_auth_realm` (\n  `user_id` int\n) ENGINE=MyISAM"]
            : ['table', "CREATE TABLE `table` (\n  `id` int\n) ENGINE=InnoDB"]);
        $database->expects(self::never())->method('executeStatement');

        $this->assertRefused($database, 1, 'RRD Cleaner requires transactional tables.');
    }

    public function testInnodbTablesOnThePrimarySetRepeatableRead(): void
    {
        $database = $this->mysql();
        $checked = [];
        $database->method('fetchNumeric')->willReturnCallback(static function (string $sql) use (&$checked): array {
            $checked[] = $sql;
            return ['table', "CREATE TABLE `table` (\n  `id` int\n) ENGINE=InnoDB"];
        });
        $database->expects(self::once())->method('executeStatement')->with('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');

        PrimaryWriteGuard::prepare($database, $this->configuration(1), ['data_source_purge_temp'], 'RRD Cleaner');
        self::assertSame(array_map(static fn(string $table): string => 'SHOW CREATE TABLE `' . $table . '`', ['data_source_purge_temp', ...PrimaryWriteGuard::AUTHORIZATION_TABLES]), $checked);
    }

    private function assertRefused(Connection $database, int $collector, string $message): void
    {
        try {
            PrimaryWriteGuard::prepare($database, $this->configuration($collector), ['data_source_purge_temp'], 'RRD Cleaner');
            self::fail('The write was prepared.');
        } catch (\RuntimeException $error) {
            self::assertSame($message, $error->getMessage());
        }
    }

    private function mysql(): Connection&\PHPUnit\Framework\MockObject\MockObject
    {
        $database = $this->createMock(Connection::class);
        $database->method('isTransactionActive')->willReturn(false);
        $database->method('getDatabasePlatform')->willReturn(new MariaDBPlatform());
        $database->method('quoteIdentifier')->willReturnCallback(static fn(string $name): string => '`' . $name . '`');

        return $database;
    }

    private function configuration(int $collector): LegacyConfiguration
    {
        $configuration = $this->createMock(LegacyConfiguration::class);
        $configuration->method('values')->willReturn(['collector_id' => $collector]);

        return $configuration;
    }
}
