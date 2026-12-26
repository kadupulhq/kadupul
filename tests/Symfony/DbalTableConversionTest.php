<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Kadupul\Platform\Application\Port\DatabaseTarget;
use Kadupul\Platform\Domain\Schema\TableChange;
use Kadupul\Platform\Domain\Schema\TableCharset;
use Kadupul\Platform\Domain\Schema\TableStatus;
use Kadupul\Platform\Infrastructure\Legacy\LegacyOperatorLog;
use Kadupul\Platform\Infrastructure\Persistence\CactiSchemaFile;
use Kadupul\Platform\Infrastructure\Persistence\DbalTableConversion;
use Kadupul\Platform\Infrastructure\Persistence\MaintenanceConnections;
use Kadupul\Tests\Fixtures\RealMariaDb;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;

abstract class DbalTableConversionFixture extends TestCase
{
    use RealMariaDb;

    protected string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/kadupul-convert-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/log', 0700, true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    /** An installation database whose settings send cacti.log into the test directory. */
    protected function sqlite(): Connection
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $db->executeStatement('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
        $db->executeStatement("INSERT INTO settings VALUES ('path_cactilog', ?)", [$this->root . '/log/cacti.log']);

        return $db;
    }

    protected function connections(Connection $local, ?Connection $main = null): MaintenanceConnections
    {
        return new MaintenanceConnections($local, $main ?? $local, new LegacyOperatorLog($this->root, new Filesystem(), new MockClock()));
    }

    protected function adapter(Connection $db): DbalTableConversion
    {
        return new DbalTableConversion(new CactiSchemaFile($this->root, new Filesystem()), $this->connections($db));
    }

    protected function log(): string
    {
        return is_file($this->root . '/log/cacti.log') ? (string) file_get_contents($this->root . '/log/cacti.log') : '';
    }
}

pest()->extend(DbalTableConversionFixture::class);

test('base tables are read from cacti sql as the installer reads them', function (): void {
    (new Filesystem())->dumpFile($this->root . '/cacti.sql', "--\n-- Table structure for table `host`\n--\n\nCREATE TABLE `host` (\n  id int\n);\nCREATE TABLE settings (\r\n  name varchar(50)\n);\n");
    expect($this->adapter($this->sqlite())->baseTables())->toBe(['host', 'settings']);
});

test('a missing cacti sql means no base tables', function (): void {
    expect($this->adapter($this->sqlite())->baseTables())->toBe([]);
});

test('statements quote the table and use only allow listed clauses', function (): void {
    // A MariaDB platform without a server: quoting needs no connection.
    $db = DriverManager::getConnection(['driver' => 'pdo_mysql', 'serverVersion' => '11.8.0-MariaDB']);
    $adapter = $this->adapter($db);
    expect($adapter->statement(DatabaseTarget::Local, 'we`ird', new TableChange(true, TableCharset::Utf8mb4, true)))->toBe('ALTER TABLE `we``ird` ROW_FORMAT=Dynamic, CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci, ENGINE=InnoDB');
    expect($adapter->statement(DatabaseTarget::Main, 'host', new TableChange(false, null, false)))->toBe('ALTER TABLE `host`');
});

test('a hostile name stays one quoted identifier', function (): void {
    $db = DriverManager::getConnection(['driver' => 'pdo_mysql', 'serverVersion' => '11.8.0-MariaDB']);
    expect($this->adapter($db)->statement(DatabaseTarget::Local, 'a`; DROP TABLE host; -- ', new TableChange(false, null, true)))->toBe('ALTER TABLE `a``; DROP TABLE host; -- ` ENGINE=InnoDB');
});

test('a failed statement is logged like db execute', function (): void {
    $db = $this->sqlite();
    // db_execute() writes its SQL line only at debug verbosity (lib/database.php:638).
    $db->executeStatement("INSERT INTO settings VALUES ('log_verbosity', '5')");
    $connections = $this->connections($db);
    expect($connections->execute(DatabaseTarget::Local, 'CREATE TABLE t (id INTEGER)'))->toBeTrue();
    expect($connections->execute(DatabaseTarget::Local, 'ALTER TABLE missing ADD COLUMN x INTEGER'))->toBeFalse();
    $log = $this->log();
    self::assertMatchesRegularExpression("/ - DBCALL ERROR: A DB Exec Failed!, Error: \\d+, SQL: 'ALTER TABLE missing ADD COLUMN x INTEGER'\n/", $log);
    self::assertMatchesRegularExpression('/ - DBCALL ERROR: A DB Exec Failed!, Error: .*no such table: missing\n/', $log);
});

test('each target uses its own connection', function (): void {
    $local = $this->sqlite();
    $main = $this->sqlite();
    $connections = $this->connections($local, $main);
    expect($connections->execute(DatabaseTarget::Main, 'CREATE TABLE only_main (id INTEGER)'))->toBeTrue();
    $names = $main->createSchemaManager()->listTableNames();
    sort($names);
    expect($names)->toBe(['only_main', 'settings']);
    expect($local->createSchemaManager()->listTableNames())->toBe(['settings']);
});

test('record failure writes the original convert line', function (): void {
    $this->adapter($this->sqlite())->recordFailure(DatabaseTarget::Local, "FATAL: Conversion of Table 'a' Failed.  Command: 'ALTER TABLE `a`  ENGINE=Innodb'");
    self::assertMatchesRegularExpression("/^\\d{2}\\/\\d{2}\\/\\d{4} \\d{2}:\\d{2}:\\d{2} - CONVERT FATAL: Conversion of Table 'a' Failed\\.  Command: 'ALTER TABLE `a`  ENGINE=Innodb'\n$/", $this->log());
});

test('logging never fails the command', function (): void {
    // No settings table: LegacyOperatorLog cannot read its destination.
    $bare = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $connections = $this->connections($bare);
    $connections->log(DatabaseTarget::Local, 'CONVERT', 'FATAL: x');
    expect($connections->execute(DatabaseTarget::Local, 'ALTER TABLE missing ADD COLUMN x INTEGER'))->toBeFalse();
    expect($this->log())->toBe('');
});

test('against a real maria db', function (): void {
    $db = $this->realMariaDb();
    try {
        $db->executeStatement('DROP TABLE IF EXISTS kadupul_convert_probe');
        $db->executeStatement("CREATE TABLE kadupul_convert_probe (id INT UNSIGNED NOT NULL PRIMARY KEY, name VARCHAR(20) NOT NULL DEFAULT '') ENGINE=MyISAM DEFAULT CHARSET=latin1");
        $adapter = $this->adapter($db);
        // Read from the connection's own DATABASE(), whatever config.php calls it.
        $before = $adapter->tableStatuses(DatabaseTarget::Local)->status('kadupul_convert_probe');
        expect([$before?->engine, $before?->collation, $before?->rows])->toBe(['MyISAM', 'latin1_swedish_ci', 0]);
        expect($adapter->innodbEnabled(DatabaseTarget::Local))->toBeTrue();
        self::assertIsBool($adapter->filePerTable(DatabaseTarget::Local));
        expect($adapter->convert(DatabaseTarget::Local, 'kadupul_convert_probe', new TableChange(true, TableCharset::Utf8mb4, true)))->toBeTrue();
        expect($adapter->tableStatuses(DatabaseTarget::Local)->status('kadupul_convert_probe'))->toEqual(new TableStatus('InnoDB', 'utf8mb4_unicode_ci', 'Dynamic', 0));
        // A bare ALTER TABLE is valid and changes nothing, which --rebuild relies on.
        expect($adapter->convert(DatabaseTarget::Local, 'kadupul_convert_probe', new TableChange(false, null, false)))->toBeTrue();
    } finally {
        $db->executeStatement('DROP TABLE IF EXISTS kadupul_convert_probe');
    }
});

test('a hostile listed name converts only itself on a real maria db', function (): void {
    $db = $this->realMariaDb();
    // MariaDB rejects a trailing space in a table name, so the comment ends in x.
    $hostile = 'kadupul`; DROP TABLE kadupul_convert_bystander; -- x';
    $quoted = $db->quoteSingleIdentifier($hostile);
    try {
        $db->executeStatement('DROP TABLE IF EXISTS kadupul_convert_bystander, ' . $quoted);
        $db->executeStatement('CREATE TABLE kadupul_convert_bystander (id INT) ENGINE=MyISAM');
        $db->executeStatement('CREATE TABLE ' . $quoted . ' (id INT) ENGINE=MyISAM');
        $adapter = $this->adapter($db);
        // The name comes back from information_schema exactly as created.
        expect($adapter->tableStatuses(DatabaseTarget::Local)->has($hostile))->toBeTrue();
        expect($adapter->convert(DatabaseTarget::Local, $hostile, new TableChange(false, null, true)))->toBeTrue();
        $catalog = $adapter->tableStatuses(DatabaseTarget::Local);
        expect($catalog->status($hostile)?->engine)->toBe('InnoDB');
        expect($catalog->status('kadupul_convert_bystander')?->engine)->toBe('MyISAM');
    } finally {
        $db->executeStatement('DROP TABLE IF EXISTS kadupul_convert_bystander');
        $db->executeStatement('DROP TABLE IF EXISTS ' . $quoted);
    }
});

test('convert sends nothing for a table the catalog does not list', function (): void {
    $db = $this->realMariaDb();
    // A temporary table accepts ALTER TABLE but is not a BASE TABLE, so it
    // shows whether convert() checks the catalog before sending.
    try {
        $db->executeStatement('CREATE TEMPORARY TABLE kadupul_convert_temp (id INT) ENGINE=MyISAM');
        $adapter = $this->adapter($db);
        expect($adapter->tableStatuses(DatabaseTarget::Local)->has('kadupul_convert_temp'))->toBeFalse();
        expect($adapter->convert(DatabaseTarget::Local, 'kadupul_convert_temp', new TableChange(false, null, true)))->toBeFalse();
        expect((string) $db->fetchAssociative('SHOW CREATE TABLE kadupul_convert_temp')['Create Table'])->toContain('ENGINE=MyISAM');
    } finally {
        $db->executeStatement('DROP TEMPORARY TABLE IF EXISTS kadupul_convert_temp');
    }
});
