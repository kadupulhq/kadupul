<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Kadupul\Platform\Application\Port\DatabaseTarget;
use Kadupul\Platform\Infrastructure\Legacy\LegacyOperatorLog;
use Kadupul\Platform\Infrastructure\Persistence\MaintenanceConnections;
use Kadupul\Tests\Fixtures\RealMariaDb;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;

abstract class MaintenanceConnectionsFixture extends TestCase
{
    use RealMariaDb;

    protected string $root;

    protected Connection $db;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/kadupul-maintenance-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/log', 0700, true);
        $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->db->executeStatement('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
        $this->db->executeStatement("INSERT INTO settings VALUES ('path_cactilog', ?)", [$this->root . '/log/cacti.log']);
        $this->db->executeStatement('CREATE TABLE t (id INTEGER PRIMARY KEY, v TEXT)');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    /** Connections over $db, by default the setUp() database, whose settings send cacti.log into the test directory. */
    protected function connections(?Connection $db = null): MaintenanceConnections
    {
        $db ??= $this->db;

        return new MaintenanceConnections($db, $db, new LegacyOperatorLog($this->root, new Filesystem(), new MockClock()));
    }

    /** @return list<string> the log lines without their date */
    protected function log(): array
    {
        $log = is_file($this->root . '/log/cacti.log') ? (string) file_get_contents($this->root . '/log/cacti.log') : '';

        return array_values(array_map(static fn(string $line): string => explode(' - ', $line, 2)[1], array_filter(explode("\n", $log))));
    }

    /** @return iterable<string, array{?string, list<string>}> */
    public static function verbosities(): iterable
    {
        // errorInfo()[2] carries the driver's own message; PDO's exception adds a
        // SQLSTATE[...] prefix that db_execute() never logged.
        $error = 'DBCALL ERROR: A DB Exec Failed!, Error: no such table: missing';
        $sql = "DBCALL ERROR: A DB Exec Failed!, Error: 1, SQL: 'ALTER TABLE missing ADD COLUMN x INTEGER'";
        yield 'no setting, which reads as LOW' => [null, [$error]];
        yield 'HIGH' => ['4', [$error]];
        yield 'DEBUG' => ['5', [$sql, $error]];
        // DEVDBG passes only its own level and LOW and below (lib/functions.php:1347-1352),
        // so a plain debug-level message stays out.
        yield 'DEVDBG' => ['6', [$error]];
    }
}

pest()->extend(MaintenanceConnectionsFixture::class);

dataset('verbosities', MaintenanceConnectionsFixture::verbosities(...));

/** @param list<string> $lines */
test('the sql line is written only at debug verbosity', function (?string $verbosity, array $lines): void {
    if ($verbosity !== null) {
        $this->db->executeStatement("INSERT INTO settings VALUES ('log_verbosity', ?)", [$verbosity]);
    }
    $connections = $this->connections();

    expect($connections->execute(DatabaseTarget::Local, 'CREATE TABLE u (id INTEGER)'))->toBeTrue();
    expect($connections->execute(DatabaseTarget::Local, 'ALTER TABLE missing ADD COLUMN x INTEGER'))->toBeFalse();
    expect($this->log())->toBe($lines);
})->with('verbosities');

test('a fix runs in one transaction and rolls back whole', function (): void {
    $connections = $this->connections();

    expect($connections->write(DatabaseTarget::Local, [['INSERT INTO t VALUES (?, ?)', [1, 'a']], ['INSERT INTO t VALUES (?, ?)', [2, null]]]))->toBe(2);
    expect($connections->write(DatabaseTarget::Local, [['INSERT INTO t VALUES (?, ?)', [3, 'c']], ['INSERT INTO t VALUES (?, ?)', [1, 'dup']]]))->toBeNull();

    expect(array_map('intval', $this->db->fetchFirstColumn('SELECT id FROM t ORDER BY id')))->toBe([1, 2]);
    expect($this->log())->toBe(['DBCALL ERROR: A DB Exec Failed!, Error: UNIQUE constraint failed: t.id']);
});

test('a refused fix logs the statement that failed at debug verbosity', function (): void {
    $this->db->executeStatement("INSERT INTO settings VALUES ('log_verbosity', '5')");

    expect($this->connections()->write(DatabaseTarget::Local, [['INSERT INTO t VALUES (?, ?)', [1, 'a']], ['UPDATE missing SET v = ?', ['x']]]))->toBeNull();

    expect($this->db->fetchFirstColumn('SELECT id FROM t'))->toBe([]);
    expect($this->log())->toBe([
        "DBCALL ERROR: A DB Exec Failed!, Error: 1, SQL: 'UPDATE missing SET v = ?'",
        'DBCALL ERROR: A DB Exec Failed!, Error: no such table: missing',
    ]);
});

test('a failed begin logs no sql line', function (): void {
    $this->db->executeStatement("INSERT INTO settings VALUES ('log_verbosity', '5')");
    // A transaction opened behind DBAL's back makes PDO refuse BEGIN.
    $this->db->executeStatement('BEGIN');

    expect($this->connections()->write(DatabaseTarget::Local, [['INSERT INTO t VALUES (?, ?)', [1, 'a']]]))->toBeNull();

    $this->db->executeStatement('ROLLBACK');
    expect($this->db->fetchFirstColumn('SELECT id FROM t'))->toBe([]);
    expect($this->log())->toBe(['DBCALL ERROR: A DB Exec Failed!, Error: There is already an active transaction']);
});

test('the catalog lists base tables in binary order on a real maria db', function (): void {
    $db = $this->realMariaDb();
    try {
        $db->executeStatement('DROP VIEW IF EXISTS kadupul_view');
        $db->executeStatement('DROP TABLE IF EXISTS kadupul_b, kadupul_B, kadupul_a_x');
        $db->executeStatement('CREATE TABLE kadupul_b (id int) ENGINE=MyISAM');
        $db->executeStatement('CREATE TABLE kadupul_B (id int) ENGINE=InnoDB');
        $db->executeStatement('CREATE TABLE kadupul_a_x (id int) ENGINE=InnoDB');
        $db->executeStatement('CREATE VIEW kadupul_view AS SELECT 1 AS one');

        $names = array_values(array_filter($this->connections($db)->tableCatalog(DatabaseTarget::Local)->names(), static fn(string $name): bool => str_starts_with($name, 'kadupul_')));

        expect($names)->toBe(['kadupul_B', 'kadupul_a_x', 'kadupul_b']);
        expect($this->connections($db)->tableCatalog(DatabaseTarget::Local)->status('kadupul_b')?->engine)->toBe('MyISAM');
    } finally {
        $db->executeStatement('DROP VIEW IF EXISTS kadupul_view');
        $db->executeStatement('DROP TABLE IF EXISTS kadupul_b, kadupul_B, kadupul_a_x');
    }
});
