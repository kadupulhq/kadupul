<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ConnectionException;
use Doctrine\DBAL\Driver\PDO\MySQL\Driver as MySqlDriver;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Result;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleOperator;
use Kadupul\IdentityAccess\Contract\OperatorDatabase;
use Kadupul\Platform\Application\Command\AnalyzeDatabase;
use Kadupul\Platform\Application\Command\InstallationAccessDenied;
use Kadupul\Platform\Application\Command\MaintenanceTarget;
use Kadupul\Platform\Application\Port\DatabaseMaintenance;
use Kadupul\Platform\Application\Port\DatabaseTarget;
use Kadupul\Platform\Application\ReadModel\AnalysisOutcome;
use Kadupul\Platform\Application\ReadModel\TableAnalysis;
use Kadupul\Platform\Infrastructure\Doctrine\MainDatabaseNotConfigured;
use Kadupul\Platform\Infrastructure\Legacy\CollectorIdentity;
use Kadupul\Platform\Infrastructure\Legacy\InstallationConfiguration;
use Kadupul\Platform\Infrastructure\Legacy\LegacyOperatorLog;
use Kadupul\Platform\Infrastructure\Persistence\DbalDatabaseMaintenance;
use Kadupul\Platform\Infrastructure\Symfony\SystemClock;
use Kadupul\Tests\Fixtures\RealMariaDb;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;

abstract class AnalyzeDatabaseFixture extends TestCase
{
    use RealMariaDb;

    protected string $root;

    protected MockClock $clock;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/kadupul-analyze-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/log', 0700, true);
        $this->clock = new MockClock('2026-01-01 00:00:00');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    protected function access(bool $allowed): ConsoleOperator&MockObject
    {
        $access = $this->createMock(ConsoleOperator::class);
        $access->method('actor')->willReturn(new Actor(1, 'admin'));
        $access->method('canAdministerInstallation')->willReturn($allowed);

        return $access;
    }

    protected function analyze(DatabaseMaintenance $maintenance): AnalyzeDatabase
    {
        return new AnalyzeDatabase(new MaintenanceTarget($this->access(true), $maintenance), $maintenance, new SystemClock($this->clock));
    }

    /** Every call the use case makes must carry the same target it computed. */
    protected function maintenance(bool $collector, DatabaseTarget $expected): DatabaseMaintenance
    {
        $m = $this->createMock(DatabaseMaintenance::class);
        $m->method('isRemoteCollector')->willReturn($collector);
        $m->expects(self::once())->method('tables')->with($expected)->willReturnCallback(function (): array {
            $this->clock->sleep(3);

            return ['host', 'settings'];
        });
        $m->expects(self::once())->method('binlogEnabled')->with($expected)->willReturn(true);
        $m->method('analyze')->willReturnCallback(
            fn(DatabaseTarget $target, string $table, bool $noBinlog): bool => $target === $expected && $table === 'host' && $noBinlog,
        );
        $m->expects(self::once())->method('recordStats')->with($expected, 'ANALYSIS STATS: Analyzing Kadupul Tables Complete.  Total time 3 seconds.');

        return $m;
    }

    protected function settings(string $log): Connection
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $db->executeStatement('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
        $db->executeStatement("INSERT INTO settings VALUES ('path_cactilog', ?)", [$log]);

        return $db;
    }

    protected function adapter(Connection $local, ?Connection $main = null): DbalDatabaseMaintenance
    {
        return new DbalDatabaseMaintenance(
            $local,
            $main ?? $local,
            new CollectorIdentity(new InstallationConfiguration($this->root)),
            new LegacyOperatorLog($this->root, new Filesystem(), $this->clock),
        );
    }

    /** A connection with the real MariaDB platform, so identifier quoting is DBAL's own. */
    protected function mariaDb(): Connection&MockObject
    {
        return $this->getMockBuilder(Connection::class)
            ->setConstructorArgs([['serverVersion' => '11.8.0-MariaDB'], new MySqlDriver()])
            ->onlyMethods(['executeQuery'])
            ->getMock();
    }

    /** @param list<array<string, string>> $rows */
    protected function rows(array $rows): Result
    {
        $result = $this->createStub(Result::class);
        $result->method('fetchAllAssociative')->willReturn($rows);

        return $result;
    }

    /** @return iterable<string, array{bool, bool, OperatorDatabase}> */
    public static function operatorDatabases(): iterable
    {
        yield 'primary' => [false, false, OperatorDatabase::Local];
        yield 'primary with --local' => [false, true, OperatorDatabase::Local];
        yield 'collector' => [true, false, OperatorDatabase::Main];
        yield 'collector with --local' => [true, true, OperatorDatabase::Local];
    }
}

pest()->extend(AnalyzeDatabaseFixture::class);

dataset('operator databases', AnalyzeDatabaseFixture::operatorDatabases(...));

test('analyzes every table and logs stats', function (): void {
    $report = $this->analyze($this->maintenance(false, DatabaseTarget::Local))(false, null);
    expect($report->main)->toBeFalse();
    expect($report->noBinlog)->toBeTrue();
    expect($report->tables)->toEqual([new TableAnalysis('host', AnalysisOutcome::Succeeded), new TableAnalysis('settings', AnalysisOutcome::Failed)]);
    expect($report->seconds)->toBe(3);
});

test('collector without local flag uses the main database', function (): void {
    $report = $this->analyze($this->maintenance(true, DatabaseTarget::Main))(false, null);
    expect($report->main)->toBeTrue();
});

test('missing realm stops before any table is touched', function (): void {
    $m = $this->createMock(DatabaseMaintenance::class);
    $m->expects(self::never())->method('tables');
    $this->expectException(InstallationAccessDenied::class);
    (new AnalyzeDatabase(new MaintenanceTarget($this->access(false), $m), $m, new SystemClock($this->clock)))(false, null);
});

test('collector without main configuration fails', function (): void {
    // The main connection reports a missing configuration by throwing when
    // it first connects; the use case must let that propagate.
    $m = $this->createMock(DatabaseMaintenance::class);
    $m->method('isRemoteCollector')->willReturn(true);
    $m->expects(test()->atLeastOnce())->method('binlogEnabled')->with(DatabaseTarget::Main)->willThrowException(new MainDatabaseNotConfigured());
    $this->expectException(MainDatabaseNotConfigured::class);
    $this->analyze($m)(false, null);
});

test('collector local flag uses the local database', function (): void {
    $report = $this->analyze($this->maintenance(true, DatabaseTarget::Local))(true, null);
    expect($report->main)->toBeFalse();
});

test('operator is checked on the target database', function (bool $collector, bool $local, OperatorDatabase $expected): void {
    $operator = $this->access(true);
    $operator->expects(self::once())->method('select')->with('ops', $expected);
    $m = $this->createStub(DatabaseMaintenance::class);
    $m->method('isRemoteCollector')->willReturn($collector);
    $m->method('tables')->willReturn([]);
    (new AnalyzeDatabase(new MaintenanceTarget($operator, $m), $m, new SystemClock($this->clock)))($local, 'ops');
})->with('operator databases');

test('empty operator is refused before any lookup', function (): void {
    $operator = $this->createMock(ConsoleOperator::class);
    $operator->expects(self::never())->method(self::anything());
    $m = $this->createMock(DatabaseMaintenance::class);
    $m->expects(self::never())->method(self::anything());
    $this->expectException(InstallationAccessDenied::class);
    (new AnalyzeDatabase(new MaintenanceTarget($operator, $m), $m, new SystemClock($this->clock)))(false, '');
});

test('table names are quoted as identifiers', function (): void {
    $db = $this->mariaDb();
    $db->expects(self::once())->method('executeQuery')->with('ANALYZE NO_WRITE_TO_BINLOG TABLE `we``ird`')->willReturn($this->rows([
        ['Table' => 'we`ird', 'Op' => 'analyze', 'Msg_type' => 'status', 'Msg_text' => 'OK'],
    ]));

    expect($this->adapter($db)->analyze(DatabaseTarget::Local, 'we`ird', true))->toBeTrue();
});

test('analyze omits binlog modifier when it is not needed', function (): void {
    $db = $this->mariaDb();
    $db->expects(self::once())->method('executeQuery')->with('ANALYZE TABLE `table_name`')->willReturn($this->rows([
        ['Table' => 'table_name', 'Op' => 'analyze', 'Msg_type' => 'status', 'Msg_text' => 'OK'],
    ]));

    expect($this->adapter($db)->analyze(DatabaseTarget::Local, 'table_name', false))->toBeTrue();
});

test('analyze returns false when any row reports an error', function (): void {
    $db = $this->mariaDb();
    $db->method('executeQuery')->willReturn($this->rows([
        ['Table' => 't', 'Op' => 'analyze', 'Msg_type' => 'status', 'Msg_text' => 'OK'],
        // MariaDB reports the type in mixed case; the check must not depend on it.
        ['Table' => 't', 'Op' => 'analyze', 'Msg_type' => 'Error', 'Msg_text' => 'boom'],
    ]));

    expect($this->adapter($db)->analyze(DatabaseTarget::Local, 't', false))->toBeFalse();
});

test('analyze returns false when the query throws', function (): void {
    $db = $this->mariaDb();
    $db->method('executeQuery')->willThrowException(new ConnectionException('gone'));

    expect($this->adapter($db)->analyze(DatabaseTarget::Local, 't', false))->toBeFalse();
});

test('each target uses its own connection', function (): void {
    $local = $this->mariaDb();
    $local->expects(self::never())->method('executeQuery');
    $main = $this->mariaDb();
    $main->expects(self::once())->method('executeQuery')->willReturn($this->rows([]));

    expect($this->adapter($local, $main)->analyze(DatabaseTarget::Main, 't', false))->toBeTrue();
});

test('record stats logs through the selected connection', function (): void {
    $main = $this->settings($this->root . '/log/main.log');
    $local = $this->settings($this->root . '/log/local.log');

    $this->adapter($local, $main)->recordStats(DatabaseTarget::Main, 'message');

    expect((string) file_get_contents($this->root . '/log/main.log'))->toBe("01/01/2026 00:00:00 - SYSTEM message\n");
    self::assertFileDoesNotExist($this->root . '/log/local.log');
});

test('analyze against a real maria db connection', function (): void {
    $db = $this->realMariaDb();

    $prefix = 'kadupul_analyze_' . bin2hex(random_bytes(6));
    $tables = [$prefix . '_a', $prefix . '_b', $prefix . '_c'];
    // Setup sits inside the try too, so a table created before a failing
    // CREATE is still dropped.
    try {
        foreach ($tables as $table) {
            $db->executeStatement('DROP TABLE IF EXISTS `' . $table . '`');
            $db->executeStatement('CREATE TABLE `' . $table . '` (id INT PRIMARY KEY)');
        }

        $maintenance = $this->adapter($db);
        expect(array_diff($tables, $maintenance->tables(DatabaseTarget::Local)))->toBe([]);
        $maintenance->binlogEnabled(DatabaseTarget::Local);
        foreach ($tables as $table) {
            foreach ([false, true] as $noBinlog) {
                expect($maintenance->analyze(DatabaseTarget::Local, $table, $noBinlog))->toBeTrue();
                expect((string) $db->fetchOne('SELECT 1'))->toBe('1');
            }
        }

        expect($maintenance->analyze(DatabaseTarget::Local, $prefix . '_missing', true))->toBeFalse();

        // An unconsumed ANALYZE TABLE result set would make the server refuse
        // the next statement; confirm a normal query still runs afterward.
        expect((string) $db->fetchOne('SELECT 1'))->toBe('1');
    } finally {
        foreach ($tables as $table) {
            $db->executeStatement('DROP TABLE IF EXISTS `' . $table . '`');
        }
    }
});
