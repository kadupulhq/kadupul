<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Kadupul\Platform\Application\Command\AuditDatabase;
use Kadupul\Platform\Application\Command\WidenIdColumns;
use Kadupul\Platform\Application\Port\DatabaseMaintenance;
use Kadupul\Platform\Application\Port\DatabaseTarget;
use Kadupul\Platform\Application\Port\InstallationUpgrade;
use Kadupul\Platform\Application\ReadModel\AuditReport;
use Kadupul\Platform\Domain\Schema\AddColumn;
use Kadupul\Platform\Domain\Schema\AuditBaseline;
use Kadupul\Platform\Domain\Schema\AuditMode;
use Kadupul\Platform\Domain\Schema\BaselineColumn;
use Kadupul\Platform\Domain\Schema\BaselineIndex;
use Kadupul\Platform\Domain\Schema\ColumnExtra;
use Kadupul\Platform\Domain\Schema\ColumnSpec;
use Kadupul\Platform\Domain\Schema\ColumnType;
use Kadupul\Platform\Domain\Schema\DropIndex;
use Kadupul\Platform\Domain\Schema\IndexAlgorithm;
use Kadupul\Platform\Domain\Schema\LiveTable;
use Kadupul\Platform\Domain\Schema\ModifyColumn;
use Kadupul\Platform\Domain\Schema\RebuildIndex;
use Kadupul\Platform\Domain\Schema\TableAlter;
use Kadupul\Platform\Domain\Schema\TableAudit;
use Kadupul\Platform\Domain\Schema\TableStatus;
use Kadupul\Platform\Domain\Schema\UnbuildableClause;
use Kadupul\Platform\Domain\Schema\WidenedColumn;
use Kadupul\Platform\Infrastructure\Legacy\InstallationConfiguration;
use Kadupul\Platform\Infrastructure\Legacy\InstallationVersion;
use Kadupul\Platform\Infrastructure\Legacy\LegacyOperatorLog;
use Kadupul\Platform\Infrastructure\Persistence\DbalAuditBaselineStore;
use Kadupul\Platform\Infrastructure\Persistence\DbalColumnWidening;
use Kadupul\Platform\Infrastructure\Persistence\DbalSchemaAudit;
use Kadupul\Platform\Infrastructure\Persistence\MaintenanceConnections;
use Kadupul\Tests\Fixtures\MaintenanceOperator;
use Kadupul\Tests\Fixtures\RealMariaDb;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;

abstract class DbalSchemaAuditFixture extends TestCase
{
    use MaintenanceOperator;

    use RealMariaDb;

    protected const string PROBE = 'kadupul_audit_probe';

    protected const string HOSTILE = 'kadupul_audit`probe; DROP TABLE settings; --';

    protected string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/kadupul-audit-' . bin2hex(random_bytes(8));
        (new Filesystem())->dumpFile($this->root . '/include/cacti_version', "1.3.0\n");
        mkdir($this->root . '/log', 0700, true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    /**
     * A MariaDB platform pointed at a port nothing listens on: it can quote
     * and render, and any statement it tried to send would fail to connect.
     */
    protected static function offline(): Connection
    {
        return DriverManager::getConnection(['driver' => 'pdo_mysql', 'host' => '127.0.0.1', 'port' => 1, 'serverVersion' => '10.11.0-MariaDB']);
    }

    protected function connections(Connection $db): MaintenanceConnections
    {
        return new MaintenanceConnections($db, $db, new LegacyOperatorLog($this->root, new Filesystem(), new MockClock()));
    }

    protected function audit(Connection $db): DbalSchemaAudit
    {
        return new DbalSchemaAudit($this->connections($db), new InstallationVersion($this->root, $db, new Filesystem(), new MockClock()));
    }

    protected function store(Connection $db, float $dumpTimeout = 300.0, ?string $dumpBinary = null): DbalAuditBaselineStore
    {
        return new DbalAuditBaselineStore($this->root, new Filesystem(), $this->connections($db), new InstallationConfiguration($this->root), $dumpTimeout, $dumpBinary);
    }

    protected function log(): string
    {
        return is_file($this->root . '/log/cacti.log') ? (string) file_get_contents($this->root . '/log/cacti.log') : '';
    }

    /** A MariaDB with a settings table that sends cacti.log into the test directory. */
    protected function mariaDb(): Connection
    {
        $db = $this->realMariaDb();
        $this->dropAll($db);
        $db->executeStatement('CREATE TABLE settings (name varchar(50) PRIMARY KEY, value varchar(1024))');
        $db->executeStatement("INSERT INTO settings VALUES ('path_cactilog', ?)", [$this->root . '/log/cacti.log']);

        return $db;
    }

    protected function dropAll(Connection $db): void
    {
        $db->executeStatement('DROP TABLE IF EXISTS settings, table_columns, table_indexes, plugin_db_changes, poller_item, rrdcheck, version, ' . self::PROBE . ', '
            . $db->quoteSingleIdentifier(self::HOSTILE) . ', ' . $db->quoteSingleIdentifier(ucfirst(self::PROBE)));
    }

    protected static function innodb(): TableStatus
    {
        return new TableStatus('InnoDB', 'utf8mb4_unicode_ci', 'Dynamic', 0);
    }

    protected static function type(string $text): ColumnType
    {
        return ColumnType::parse($text) ?? throw new \LogicException('Not a column type: ' . $text);
    }

    /** @return list<string> */
    protected static function keys(Connection $db, string $table): array
    {
        return array_values(array_unique(array_column($db->fetchAllAssociative('SHOW INDEXES FROM ' . $db->quoteSingleIdentifier($table)), 'Key_name')));
    }

    /** @return iterable<string, array{?string, string}> */
    public static function renderedCollations(): iterable
    {
        yield 'explicit column collation' => ['utf8mb4_unicode_ci', ' COLLATE `utf8mb4_unicode_ci`'];
        yield 'omitted column collation' => [null, ''];
        yield 'hostile name stays inside one quoted identifier' => ['utf8mb4`; DROP TABLE host; --', ' COLLATE `utf8mb4``; DROP TABLE host; --`'];
    }

    /** @return iterable<string, array{\Closure(): list<\Kadupul\Platform\Domain\Schema\AlterClause>}> */
    public static function clausesNamingWhatIsNotLive(): iterable
    {
        $int = ColumnType::parse('int(11)');
        yield 'a modify in another letter case' => [static fn(): array => [new ModifyColumn(new ColumnSpec('ID', $int, true, null, false, ColumnExtra::None), 'legacy')]];
        yield 'a modify of a missing column' => [static fn(): array => [new ModifyColumn(new ColumnSpec('gone', $int, true, null, false, ColumnExtra::None), 'legacy')]];
        yield 'a drop in another letter case' => [static fn(): array => [new DropIndex('STRAY')]];
        yield 'a drop of a missing index' => [static fn(): array => [new DropIndex('gone')]];
        yield 'a rebuild dropping a missing index' => [static fn(): array => [new RebuildIndex(['gone'], false, false, 'n', ['id'], IndexAlgorithm::Btree, 'legacy')]];
        yield 'a valid clause next to a bad one' => [static fn(): array => [new DropIndex('stray'), new DropIndex('Stray')]];
    }

    protected function auditDatabase(DbalSchemaAudit $audit, DbalAuditBaselineStore $store): AuditDatabase
    {
        $maintenance = $this->createStub(DatabaseMaintenance::class);
        $maintenance->method('isRemoteCollector')->willReturn(false);

        return new AuditDatabase($this->maintenanceTarget(), $maintenance, $audit, $store, $this->createStub(InstallationUpgrade::class), $this->recordingAudit());
    }

    /** @return array{int, int} errors and warnings of one audited table */
    protected static function counts(AuditReport $report, string $name): array
    {
        $table = array_find($report->tables, static fn(TableAudit $table): bool => $table->table === $name);

        return [$table?->errors ?? -1, $table?->warnings ?? -1];
    }

    protected static function idType(Connection $db, string $table): string
    {
        return (string) ($db->fetchAssociative('SHOW COLUMNS FROM ' . $db->quoteSingleIdentifier($table) . " LIKE 'local_data_id'")['Type'] ?? '');
    }

    /**
     * A stand-in dump program on PATH, written in PHP so it sees its
     * environment exactly as export() built it (a shell would add its own
     * variables). It records its arguments and environment and prints a dump.
     * With $sleep, it prints only the start of one and then hangs.
     */
    protected function fakeDump(int $exit, bool $ssl = true, ?int $sleep = null): string
    {
        $bin = $this->root . '/fake-bin';
        $script = '#!' . PHP_BINARY . "\n<?php\n"
            . 'file_put_contents(' . var_export($this->root . '/argv.json', true) . ', json_encode(array_slice($argv, 1)));' . "\n"
            . 'file_put_contents(' . var_export($this->root . '/binary.json', true) . ', json_encode(realpath($argv[0])));' . "\n"
            . 'file_put_contents(' . var_export($this->root . '/env.json', true) . ', json_encode(getenv()));' . "\n"
            . ($sleep === null
                ? 'print "-- dump of " . implode(" ", array_slice($argv, 1)) . "\n";' . "\n"
                : 'print "-- partial dump\nINSERT INTO";' . "\n" . 'flush();' . "\n" . 'sleep(' . $sleep . ');' . "\n")
            . 'exit(' . $exit . ');' . "\n";
        foreach (['mysqldump', 'mariadb-dump'] as $name) {
            (new Filesystem())->dumpFile($bin . '/' . $name, $script);
            chmod($bin . '/' . $name, 0700);
        }
        (new Filesystem())->dumpFile($this->root . '/include/config.php', "<?php\n\$database_default = 'cacti';\n\$database_hostname = 'db.example';\n"
            . "\$database_port = '3307';\n\$database_username = '-u-root';\n\$database_password = 'p w\"\\'\$x';\n"
            . '$database_ssl = ' . var_export($ssl, true) . ";\n\$database_ssl_ca = '/tls/ca.pem';\n\$database_ssl_cert = '';\n\$database_ssl_key = '/tls/key.pem';\n");
        mkdir($this->root . '/docs');

        return $bin;
    }

    /** Runs $run with $bin first on PATH and a variable a client would read, so the test can see it is not passed on. */
    protected function withPath(string $bin, \Closure $run): void
    {
        $saved = ['PATH' => getenv('PATH'), 'MYSQL_HOST' => getenv('MYSQL_HOST'), 'MYSQL_UNIX_PORT' => getenv('MYSQL_UNIX_PORT')];
        putenv('PATH=' . $bin . ':' . $saved['PATH']);
        putenv('MYSQL_HOST=elsewhere.example');
        putenv('MYSQL_UNIX_PORT=/tmp/elsewhere.sock');
        try {
            $run();
        } finally {
            foreach ($saved as $name => $value) {
                putenv($value === false ? $name : $name . '=' . $value);
            }
        }
    }

    /** A settings table with no rows, so a logged line goes to <root>/log/cacti.log. */
    protected static function noSettings(): Connection
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $db->executeStatement('CREATE TABLE settings (name varchar(50) PRIMARY KEY, value varchar(1024))');

        return $db;
    }
}

pest()->extend(DbalSchemaAuditFixture::class);

dataset('rendered collations', DbalSchemaAuditFixture::renderedCollations(...));

dataset('clauses naming what is not live', DbalSchemaAuditFixture::clausesNamingWhatIsNotLive(...));

test('statements quote every name and use only typed parts', function (): void {
    $int = self::type('int(10) unsigned');
    $alter = new TableAlter('host`s', [
        new ModifyColumn(new ColumnSpec('ping`x', $int, true, "it's", false, ColumnExtra::None), 'legacy'),
        new AddColumn(new ColumnSpec('seen', self::type('timestamp'), false, null, true, ColumnExtra::OnUpdateNow), 'id', 'legacy'),
        new AddColumn(new ColumnSpec('id', $int, true, null, false, ColumnExtra::AutoIncrement), null, 'legacy'),
        new DropIndex('stray`; DROP TABLE host; --'),
        new RebuildIndex([null, 'old'], false, true, 'uniq', ['a', 'b'], IndexAlgorithm::Hash, 'legacy'),
        new RebuildIndex([], true, false, 'PRIMARY', ['a`b'], IndexAlgorithm::Btree, 'legacy'),
        new RebuildIndex(['x`y'], false, false, 'plain`z', ['c'], IndexAlgorithm::Btree, 'legacy'),
    ], new TableStatus('MyISAM', 'latin1_swedish_ci', 'Dynamic', 0));

    expect($this->audit(self::offline())->statement(DatabaseTarget::Local, $alter))->toBe('ALTER TABLE `host``s` MODIFY COLUMN `ping``x` int(10) unsigned NOT NULL DEFAULT \'it\'\'s\', '
        . 'ADD COLUMN `seen` timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER `id`, '
        . 'ADD COLUMN `id` int(10) unsigned NOT NULL AUTO_INCREMENT FIRST, '
        . 'DROP INDEX `stray``; DROP TABLE host; --`, '
        . 'DROP PRIMARY KEY, DROP INDEX `old`, ADD UNIQUE INDEX `uniq` (`a`, `b`) USING HASH, '
        . 'ADD PRIMARY KEY (`a``b`) USING BTREE, '
        . 'DROP INDEX `x``y`, ADD INDEX `plain``z` (`c`) USING BTREE, '
        . 'ENGINE=InnoDB ROW_FORMAT=Dynamic CHARSET=latin1');
});

test('both column statements quote collation before nullability', function (?string $collation, string $rendered): void {
    $spec = new ColumnSpec('name', self::type('varchar(20)'), true, 'x', false, ColumnExtra::None, $collation);
    $alter = new TableAlter('t', [new ModifyColumn($spec, 'legacy'), new AddColumn($spec, 'id', 'legacy')], self::innodb());

    expect($this->audit(self::offline())->statement(DatabaseTarget::Local, $alter))->toBe('ALTER TABLE `t` MODIFY COLUMN `name` varchar(20)' . $rendered . " NOT NULL DEFAULT 'x', ADD COLUMN `name` varchar(20)" . $rendered . " NOT NULL DEFAULT 'x' AFTER `id`, ROW_FORMAT=Dynamic CHARSET=utf8mb4");
})->with('rendered collations');

test('an innodb table gets no engine option', function (): void {
    $alter = new TableAlter('t', [new DropIndex('k')], new TableStatus('InnoDB', null, 'Dynamic', 0));

    expect($this->audit(self::offline())->statement(DatabaseTarget::Local, $alter))->toBe('ALTER TABLE `t` DROP INDEX `k`, ROW_FORMAT=Dynamic CHARSET=utf8mb4');
});

test('a default ending in a backslash is one literal', function (): void {
    $alter = new TableAlter('t', [
        new ModifyColumn(new ColumnSpec('a', self::type('varchar(20)'), true, 'x\\', false, ColumnExtra::None), 'legacy'),
        new ModifyColumn(new ColumnSpec('b', self::type('varchar(20)'), false, "x\\', b = 'y", false, ColumnExtra::None), 'legacy'),
    ], self::innodb());

    expect($this->audit(self::offline())->statement(DatabaseTarget::Local, $alter))->toBe("ALTER TABLE `t` MODIFY COLUMN `a` varchar(20) NOT NULL DEFAULT 'x\\\\', MODIFY COLUMN `b` varchar(20) DEFAULT 'x\\\\'', b = ''y', ROW_FORMAT=Dynamic CHARSET=utf8mb4");
});

test('an unbuildable alter has no statement', function (): void {
    $this->expectException(\LogicException::class);
    $this->audit(self::offline())->statement(DatabaseTarget::Local, new TableAlter('t', [new UnbuildableClause('x')], self::innodb()));
});

test('a charset outside the list has no statement', function (): void {
    $this->expectException(\LogicException::class);
    $this->audit(self::offline())->statement(DatabaseTarget::Local, new TableAlter('t', [new DropIndex('k')], new TableStatus('InnoDB', 'utf16_general_ci', 'Dynamic', 0)));
});

test('the baseline constants match the shipped file', function (): void {
    $dump = (string) file_get_contents(dirname(__DIR__, 2) . DbalAuditBaselineStore::FILE);
    preg_match_all('/^CREATE TABLE `table_(?:columns|indexes)` \(.*?\n\) [^;]*/ms', $dump, $tables);

    expect($tables[0])->toBe([DbalAuditBaselineStore::DUMP_COLUMNS, DbalAuditBaselineStore::DUMP_INDEXES]);
});

test('the file and docs directory decide what is read', function (): void {
    $store = $this->store(self::offline());
    expect($store->read())->toBeNull();
    expect($store->dumpPath())->toBeNull();
    (new Filesystem())->dumpFile($this->root . DbalAuditBaselineStore::FILE, "INSERT INTO `table_columns` VALUES ('t',1,'x','int(10)','NO','',NULL,'');\nINSERT INTO `table_indexes` VALUES ('t',0,'PRIMARY',1,'x','A',1,NULL,NULL,'','BTREE','');\n-- Dump completed on 2026-10-02 00:00:00\n");
    expect($store->read()?->columnRows[0]->field)->toBe('x');
    expect($store->dumpPath())->toBe($this->root . DbalAuditBaselineStore::FILE);
});

test('incomplete canonical dumps cannot become a baseline', function (): void {
    $complete = (string) file_get_contents(dirname(__DIR__, 2) . DbalAuditBaselineStore::FILE);
    foreach (['/^-- Dump completed on .*$/m', '/^INSERT INTO `table_columns`.*$/m', '/^INSERT INTO `table_indexes`.*$/m'] as $remove) {
        (new Filesystem())->dumpFile($this->root . DbalAuditBaselineStore::FILE, (string) preg_replace($remove, '', $complete));
        try {
            $this->store(self::offline())->read();
            self::fail('An incomplete canonical baseline was accepted.');
        } catch (\Kadupul\Platform\Domain\Schema\InvalidAuditSchema $invalid) {
            expect($invalid->lineNumber)->toBeGreaterThan(0);
        }
    }
});

test('the catalog reads what show columns and show indexes print on a real maria db', function (): void {
    $db = $this->mariaDb();
    try {
        $db->executeStatement('CREATE TABLE ' . self::PROBE . " (id int(10) unsigned NOT NULL AUTO_INCREMENT, name varchar(20) NOT NULL DEFAULT 'a', PRIMARY KEY (id), KEY name (name)) ENGINE=InnoDB");
        $db->executeStatement('CREATE TABLE plugin_db_changes (plugin varchar(16), `table` varchar(64), `column` varchar(64), method varchar(16))');
        $db->executeStatement("INSERT INTO plugin_db_changes VALUES ('thold', 'thold_data', '', 'create'), ('thold', 'host', 'thold_send', 'addcolumn'), ('x', 'other', 'y', 'dropcolumn')");

        $catalog = $this->audit($db)->catalog(DatabaseTarget::Local);
        $table = $catalog->table(self::PROBE);

        self::assertNotNull($table);
        $columns = $db->fetchAllAssociative('SHOW FULL COLUMNS FROM ' . $db->quoteSingleIdentifier(self::PROBE));
        expect($table->columns)->toBe(array_map(static fn(array $column): array => array_intersect_key($column, array_flip(['Field', 'Type', 'Collation', 'Null', 'Key', 'Default', 'Extra'])), $columns));
        expect(array_map(static fn(array $index): array => [$index['Key_name'], $index['Non_unique'], $index['Seq_in_index'], $index['Column_name']], $table->indexes))->toBe([['PRIMARY', '0', '1', 'id'], ['name', '1', '1', 'name']]);
        expect($table->status->engine)->toBe('InnoDB');
        expect($catalog->plugins->createdTable('THOLD_DATA'))->toBeTrue();
        expect($catalog->plugins->addedColumn('host', 'thold_send'))->toBeTrue();
        expect($catalog->plugins->addedColumn('other', 'y'))->toBeFalse();
        expect($catalog->table(strtoupper(self::PROBE)))->toBeNull();
    } finally {
        $this->dropAll($db);
    }
});

test('a catalog without plugin changes matches no plugin on a real maria db', function (): void {
    $db = $this->mariaDb();
    try {
        $catalog = $this->audit($db)->catalog(DatabaseTarget::Local);

        expect($catalog->plugins->createdTable('settings'))->toBeFalse();
        self::assertNotNull($catalog->table('settings'));
    } finally {
        $this->dropAll($db);
    }
});

test('legacy baseline repair preserves the live character collation', function (): void {
    $db = $this->mariaDb();
    try {
        $db->executeStatement('CREATE TABLE ' . self::PROBE . " (name varchar(20) COLLATE utf8mb4_bin NOT NULL DEFAULT 'old') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $db->executeStatement('INSERT INTO ' . self::PROBE . " VALUES ('Alpha'), ('alpha')");
        $adapter = $this->audit($db);
        $catalog = $adapter->catalog(DatabaseTarget::Local);
        $table = $catalog->table(self::PROBE);
        self::assertNotNull($table);
        // Eight-field legacy baselines omitted per-column collation.
        $baseline = new AuditBaseline([new BaselineColumn(self::PROBE, 1, 'name', 'varchar(30)', 'NO', '', 'new', '')], []);
        $audit = TableAudit::of($table, $baseline, $catalog->plugins, true);
        $alter = $audit->alter($table->status);
        self::assertNotNull($alter);
        $statement = $adapter->statement(DatabaseTarget::Local, $alter);
        self::assertNotNull($statement);
        expect($statement)->toContain('COLLATE `utf8mb4_bin`');
        expect($adapter->alter(DatabaseTarget::Local, $alter, $table))->toBeTrue();
        $column = $db->fetchAssociative('SHOW FULL COLUMNS FROM ' . self::PROBE);
        expect($column['Collation'])->toBe('utf8mb4_bin');
        expect($column['Type'])->toBe('varchar(30)');
        expect(trim($column['Default'], "'"))->toBe('new');
        expect((int) $db->fetchOne('SELECT COUNT(*) FROM ' . self::PROBE . " WHERE name = 'Alpha'"))->toBe(1);
        $updated = $adapter->catalog(DatabaseTarget::Local)->table(self::PROBE);
        self::assertNotNull($updated);
        expect(TableAudit::of($updated, $baseline, $catalog->plugins, true)->clauses)->toBe([]);
    } finally {
        $this->dropAll($db);
    }
});

/**
 * The original's lookups failed quietly and matched nothing here; the
 * adapter lets the fault through, so the audit fails instead of treating
 * every plugin table as unknown.
 */
test('a plugin changes table without its columns fails the catalog on a real maria db', function (): void {
    $db = $this->mariaDb();
    try {
        $db->executeStatement('CREATE TABLE plugin_db_changes (plugin varchar(16), `table` varchar(64))');

        $this->expectException(\Doctrine\DBAL\Exception::class);
        $this->audit($db)->catalog(DatabaseTarget::Local);
    } finally {
        $this->dropAll($db);
    }
});

test('the versions are the file and the version row on a real maria db', function (): void {
    $db = $this->mariaDb();
    try {
        $db->executeStatement('DROP TABLE IF EXISTS version');
        $db->executeStatement('CREATE TABLE version (cacti varchar(20))');
        $audit = $this->audit($db);
        expect($audit->databaseVersion(DatabaseTarget::Local))->toBe('');
        $db->executeStatement("INSERT INTO version VALUES ('1.2.31 ')");

        expect([$audit->codeVersion(), $audit->databaseVersion(DatabaseTarget::Local)])->toBe(['1.3.0', '1.2.31 ']);
    } finally {
        $db->executeStatement('DROP TABLE IF EXISTS version');
        $this->dropAll($db);
    }
});

test('statement writes nothing on a real maria db', function (): void {
    $db = $this->mariaDb();
    try {
        $db->executeStatement('CREATE TABLE ' . self::PROBE . ' (id int(10) unsigned NOT NULL, stray int NOT NULL, KEY stray (stray)) ENGINE=MyISAM');
        $audit = $this->audit($db);
        $read = $audit->catalog(DatabaseTarget::Local)->table(self::PROBE);
        self::assertNotNull($read);
        $before = $db->fetchAssociative('SHOW CREATE TABLE ' . self::PROBE);

        $statement = $audit->statement(DatabaseTarget::Local, new TableAlter(self::PROBE, [new DropIndex('stray')], $read->status));

        expect($statement)->toBe('ALTER TABLE `kadupul_audit_probe` DROP INDEX `stray`, ENGINE=InnoDB ROW_FORMAT=Dynamic CHARSET=utf8mb4');
        expect($db->fetchAssociative('SHOW CREATE TABLE ' . self::PROBE))->toBe($before);
        expect($this->log())->toBe('');
    } finally {
        $this->dropAll($db);
    }
});

test('an alter runs only while the table is as read on a real maria db', function (): void {
    $db = $this->mariaDb();
    try {
        $db->executeStatement('CREATE TABLE ' . self::PROBE . ' (id int(10) unsigned NOT NULL, stray int NOT NULL, KEY stray (stray)) ENGINE=InnoDB');
        $audit = $this->audit($db);
        $read = $audit->catalog(DatabaseTarget::Local)->table(self::PROBE);
        self::assertNotNull($read);
        $alter = new TableAlter(self::PROBE, [new DropIndex('stray')], $read->status);
        // Another session changes the table between the read and the statement.
        $db->executeStatement('ALTER TABLE ' . self::PROBE . ' ADD COLUMN later int');

        expect($audit->alter(DatabaseTarget::Local, $alter, $read))->toBeFalse();
        expect(self::keys($db, self::PROBE))->toBe(['stray']);

        $read = $audit->catalog(DatabaseTarget::Local)->table(self::PROBE);
        self::assertNotNull($read);
        expect($audit->alter(DatabaseTarget::Local, $alter, $read))->toBeTrue();
        expect(self::keys($db, self::PROBE))->toBe([]);
        expect($this->log())->toBe('');
    } finally {
        $this->dropAll($db);
    }
});

test('a table renamed or dropped since the read gets nothing on a real maria db', function (): void {
    $db = $this->mariaDb();
    try {
        $db->executeStatement('CREATE TABLE ' . self::PROBE . ' (id int NOT NULL, KEY stray (id)) ENGINE=InnoDB');
        $audit = $this->audit($db);
        $read = $audit->catalog(DatabaseTarget::Local)->table(self::PROBE);
        self::assertNotNull($read);
        $alter = new TableAlter(self::PROBE, [new DropIndex('stray')], $read->status);

        // Same letters, other case: a bound TABLE_NAME lookup would still find it.
        $db->executeStatement('RENAME TABLE ' . self::PROBE . ' TO ' . $db->quoteSingleIdentifier(ucfirst(self::PROBE)));
        expect($audit->alter(DatabaseTarget::Local, $alter, $read))->toBeFalse();
        expect(self::keys($db, ucfirst(self::PROBE)))->toBe(['stray']);

        // An alter for one table, checked against the read of another.
        $db->executeStatement('RENAME TABLE ' . $db->quoteSingleIdentifier(ucfirst(self::PROBE)) . ' TO ' . self::PROBE);
        $other = new LiveTable(ucfirst(self::PROBE), $read->status, $read->columns, $read->indexes);
        expect($audit->alter(DatabaseTarget::Local, $alter, $other))->toBeFalse();
        expect(self::keys($db, self::PROBE))->toBe(['stray']);

        $db->executeStatement('DROP TABLE ' . self::PROBE);
        expect($audit->alter(DatabaseTarget::Local, $alter, $read))->toBeFalse();
        expect($this->log())->toBe('');
    } finally {
        $this->dropAll($db);
    }
});

/** @param \Closure(): non-empty-list<\Kadupul\Platform\Domain\Schema\AlterClause> $clauses */
test('a clause naming what the server does not list sends nothing on a real maria db', function (\Closure $clauses): void {
    $db = $this->mariaDb();
    try {
        $db->executeStatement('CREATE TABLE ' . self::PROBE . ' (id int(11) NOT NULL, KEY stray (id)) ENGINE=InnoDB');
        $audit = $this->audit($db);
        $read = $audit->catalog(DatabaseTarget::Local)->table(self::PROBE);
        self::assertNotNull($read);
        $before = $db->fetchAssociative('SHOW CREATE TABLE ' . self::PROBE);

        expect($audit->alter(DatabaseTarget::Local, new TableAlter(self::PROBE, $clauses(), $read->status), $read))->toBeFalse();
        expect($db->fetchAssociative('SHOW CREATE TABLE ' . self::PROBE))->toBe($before);
        expect($this->log())->toBe('');
    } finally {
        $this->dropAll($db);
    }
})->with('clauses naming what is not live');

test('hostile live names reach the server as names on a real maria db', function (): void {
    $db = $this->mariaDb();
    $key = 'k`; DROP TABLE settings; --';
    try {
        $db->executeStatement('CREATE TABLE ' . $db->quoteSingleIdentifier(self::HOSTILE) . ' (id int NOT NULL, name varchar(20) NOT NULL DEFAULT \'a\', KEY '
            . $db->quoteSingleIdentifier($key) . ' (id), KEY plain (name)) ENGINE=InnoDB');
        $audit = $this->audit($db);
        $read = $audit->catalog(DatabaseTarget::Local)->table(self::HOSTILE);
        self::assertNotNull($read);

        expect($audit->alter(DatabaseTarget::Local, new TableAlter(self::HOSTILE, [
            new DropIndex($key),
            new RebuildIndex(['plain'], false, true, 'plain', ['name'], IndexAlgorithm::Btree, 'legacy'),
            new ModifyColumn(new ColumnSpec('name', self::type('varchar(30)'), true, 'x\\', false, ColumnExtra::None), 'legacy'),
        ], $read->status), $read))->toBeTrue();

        expect(self::keys($db, self::HOSTILE))->toBe(['plain']);
        expect((string) $db->fetchAllAssociative('SHOW INDEXES FROM ' . $db->quoteSingleIdentifier(self::HOSTILE))[0]['Non_unique'])->toBe('0');
        $name = $db->fetchAllAssociative('SHOW COLUMNS FROM ' . $db->quoteSingleIdentifier(self::HOSTILE))[1];
        expect([$name['Field'], $name['Type'], $name['Default']])->toBe(['name', 'varchar(30)', 'x\\']);
        expect((int) $db->fetchOne('SELECT COUNT(*) FROM settings'))->toBe(1);
        expect($this->log())->toBe('');
    } finally {
        $this->dropAll($db);
    }
});

/**
 * MariaDB renames a column to the letter case a MODIFY COLUMN spells it
 * in. The original spelled it as the audit schema did, so its repair also
 * renamed; the port spells it as the server lists it, which keeps the name.
 */
test('a modify in the live case keeps the name where the baseline case renamed it on a real maria db', function (): void {
    $db = $this->mariaDb();
    try {
        $db->executeStatement('CREATE TABLE ' . self::PROBE . " (Name varchar(20) NOT NULL DEFAULT 'a') ENGINE=InnoDB");
        $audit = $this->audit($db);
        $read = $audit->catalog(DatabaseTarget::Local)->table(self::PROBE);
        self::assertNotNull($read);

        expect($audit->alter(DatabaseTarget::Local, new TableAlter(self::PROBE, [
            new ModifyColumn(new ColumnSpec('Name', self::type('varchar(30)'), true, 'b', false, ColumnExtra::None), 'MODIFY COLUMN `name` varchar(30) NOT NULL DEFAULT \'b\''),
        ], $read->status), $read))->toBeTrue();
        $column = $db->fetchAssociative('SHOW COLUMNS FROM ' . self::PROBE);
        expect([$column['Field'] ?? null, $column['Type'] ?? null, $column['Default'] ?? null])->toBe(['Name', 'varchar(30)', 'b']);

        // The original's statement, run directly.
        $db->executeStatement('ALTER TABLE ' . self::PROBE . " MODIFY COLUMN `name` varchar(30) NOT NULL DEFAULT 'b'");
        expect($db->fetchAssociative('SHOW COLUMNS FROM ' . self::PROBE)['Field'] ?? null)->toBe('name');
    } finally {
        $this->dropAll($db);
    }
});

/**
 * widen-id-columns, then a repair against the shipped audit schema. Once
 * poller_item.local_data_id needs widening, local_data_id joins the names
 * widened in every table, rrdcheck's included, which the audit schema
 * still lists as mediumint. The original sent a MODIFY back to mediumint;
 * under a lenient SQL mode that truncated ids above 16777215 silently.
 */
test('a repair after widen id columns narrows nothing on a real maria db', function (): void {
    $db = $this->mariaDb();
    try {
        (new Filesystem())->copy(dirname(__DIR__, 2) . '/docs/audit_schema.sql', $this->root . DbalAuditBaselineStore::FILE);
        $db->executeStatement("CREATE TABLE version (cacti char(20) NOT NULL DEFAULT '') ENGINE=InnoDB");
        $db->executeStatement("INSERT INTO version VALUES ('1.3.0')");
        $db->executeStatement("CREATE TABLE poller_item (local_data_id mediumint(8) unsigned NOT NULL DEFAULT '0') ENGINE=InnoDB");
        // rrdcheck as docs/audit_schema.sql lists it.
        $db->executeStatement("CREATE TABLE rrdcheck (local_data_id mediumint(8) unsigned NOT NULL, test_date timestamp NOT NULL DEFAULT '0000-00-00 00:00:00',
            message varchar(250) DEFAULT '') ENGINE=InnoDB ROW_FORMAT=Dynamic DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $audit = $this->audit($db);
        $store = $this->store($db);
        expect(self::counts($this->auditDatabase($audit, $store)(AuditMode::Report, false, null, false), 'rrdcheck'))->toBe([0, 0]);

        (new WidenIdColumns($this->maintenanceTarget(), new DbalColumnWidening($this->connections($db)), $this->recordingAudit()))(false, null, true);
        expect(self::idType($db, 'rrdcheck'))->toBe('int(10) unsigned');
        $db->executeStatement('INSERT INTO rrdcheck (local_data_id) VALUES (16777216)');

        $report = $this->auditDatabase($audit, $store)(AuditMode::Repair, false, null, true);

        $table = array_find($report->tables, static fn(TableAudit $table): bool => $table->table === 'rrdcheck');
        expect(array_map(static fn(WidenedColumn $column): array => [$column->field, $column->type, $column->baseline], $table?->widened ?? []))->toBe([['local_data_id', 'int(10) unsigned', 'mediumint(8) unsigned']]);
        expect(self::counts($report, 'rrdcheck'))->toBe([0, 1]);
        expect(array_values(array_filter($report->alters, static fn(array $alter): bool => $alter['table'] === 'rrdcheck')))->toBe([]);
        expect(self::idType($db, 'rrdcheck'))->toBe('int(10) unsigned');
        expect((string) $db->fetchOne('SELECT local_data_id FROM rrdcheck'))->toBe('16777216');
    } finally {
        $this->dropAll($db);
    }
});

test('a failed alter is logged with the server message on a real maria db', function (): void {
    $db = $this->mariaDb();
    try {
        $db->executeStatement('CREATE TABLE ' . self::PROBE . ' (id int(10) unsigned NOT NULL) ENGINE=InnoDB');
        $audit = $this->audit($db);
        $read = $audit->catalog(DatabaseTarget::Local)->table(self::PROBE);
        self::assertNotNull($read);
        $alter = new TableAlter(self::PROBE, [new RebuildIndex([], false, false, 'missing', ['missing'], IndexAlgorithm::Btree, 'legacy')], $read->status);

        expect($audit->alter(DatabaseTarget::Local, $alter, $read))->toBeFalse();
        // At the default verbosity only the error line is written, and
        // without the SQLSTATE prefix PDO's exception message adds.
        self::assertMatchesRegularExpression("/^\\d{2}\\/\\d{2}\\/\\d{4} \\d{2}:\\d{2}:\\d{2} - DBCALL ERROR: A DB Exec Failed!, Error: Key column 'missing' doesn't exist in table\n$/", $this->log());
    } finally {
        $this->dropAll($db);
    }
});

test('reset ensures tables without discarding their rows on a real maria db', function (): void {
    $db = $this->mariaDb();
    try {
        $store = $this->store($db);
        expect($store->reset(DatabaseTarget::Local))->toBeNull();
        expect((string) ($db->fetchAssociative('SHOW CREATE TABLE table_columns')['Create Table'] ?? ''))->toContain('Holds Default Kadupul Table Definitions');
        expect((string) ($db->fetchAssociative('SHOW CREATE TABLE table_indexes')['Create Table'] ?? ''))->toContain('Holds Default Kadupul Index Definitions');
        $db->executeStatement("INSERT INTO table_columns (table_name, table_sequence, table_field) VALUES ('t', 1, 'x')");
        $db->executeStatement("INSERT INTO table_indexes (idx_table_name, idx_key_name, idx_seq_in_index, idx_column_name) VALUES ('t', 'k', 1, 'x')");

        expect($store->reset(DatabaseTarget::Local))->toBeNull();
        expect([(int) $db->fetchOne('SELECT COUNT(*) FROM table_columns'), (int) $db->fetchOne('SELECT COUNT(*) FROM table_indexes')])->toBe([1, 1]);
        $db->executeStatement('ALTER TABLE table_columns DROP COLUMN table_collation');
        expect($store->reset(DatabaseTarget::Local))->toBeNull();
        self::assertNotFalse($db->fetchOne("SHOW COLUMNS FROM table_columns LIKE 'table_collation'"));
        expect([(int) $db->fetchOne('SELECT COUNT(*) FROM table_columns'), (int) $db->fetchOne('SELECT COUNT(*) FROM table_indexes')])->toBe([1, 1]);
    } finally {
        $this->dropAll($db);
    }
});

test('replace leaves the dump definitions and bound rows on a real maria db', function (): void {
    $db = $this->mariaDb();
    $hostile = "x'); DROP TABLE settings; --\\";
    try {
        $store = $this->store($db);
        expect($store->reset(DatabaseTarget::Local))->toBeNull();

        expect($store->replace(DatabaseTarget::Local, new AuditBaseline(
            [new BaselineColumn('host', 1, 'id', 'int(10) unsigned', 'NO', 'PRI', null, 'auto_increment'), new BaselineColumn('host', 2, 'n', 'varchar(20)', 'YES', '', $hostile, '')],
            [new BaselineIndex('host', 0, 'PRIMARY', 1, 'id', 'A', 0, null, null, '', 'BTREE', '')],
        )))->toBeTrue();

        expect((string) ($db->fetchAssociative('SHOW CREATE TABLE table_columns')['Create Table'] ?? ''))->toContain("COMMENT='Holds Default Cacti Table Definitions'");
        expect(array_map(
            static fn(array $row): array => array_map(static fn(mixed $v): ?string => $v === null ? null : (string) $v, array_values($row)),
            $db->fetchAllAssociative('SELECT * FROM table_columns ORDER BY table_sequence'),
        ))->toBe([['host', '1', 'id', 'int(10) unsigned', 'NO', 'PRI', null, 'auto_increment', null], ['host', '2', 'n', 'varchar(20)', 'YES', '', $hostile, '', null]]);
        expect((int) $db->fetchOne('SELECT COUNT(*) FROM table_indexes'))->toBe(1);
        expect((int) $db->fetchOne('SELECT COUNT(*) FROM settings'))->toBe(1);

        expect($store->replace(DatabaseTarget::Local, AuditBaseline::empty()))->toBeFalse();
        expect((int) $db->fetchOne('SELECT COUNT(*) FROM table_columns'))->toBe(2);
    } finally {
        $this->dropAll($db);
    }
});

test('failed staged writes preserve both existing baseline tables', function (): void {
    $db = $this->mariaDb();
    try {
        $store = $this->store($db);
        expect($store->reset(DatabaseTarget::Local))->toBeNull();
        $column = new BaselineColumn("host", 1, "id", "int(10)", "NO", "PRI", null, "");
        $index = new BaselineIndex("host", 0, "PRIMARY", 1, "id", "A", 1, null, null, "", "BTREE", "");
        expect($store->replace(DatabaseTarget::Local, new AuditBaseline([$column], [$index])))->toBeTrue();
        $before = [$db->fetchAllAssociative("SELECT * FROM table_columns"), $db->fetchAllAssociative("SELECT * FROM table_indexes")];
        foreach ([new AuditBaseline([$column, $column], [$index]), new AuditBaseline([$column], [$index, $index])] as $invalid) {
            expect($store->replace(DatabaseTarget::Local, $invalid))->toBeFalse();
            expect([$db->fetchAllAssociative("SELECT * FROM table_columns"), $db->fetchAllAssociative("SELECT * FROM table_indexes")])->toBe($before);
            expect($db->fetchFirstColumn("SHOW TABLES LIKE ?", ["audit_%"]))->toBe([]);
        }
    } finally {
        $this->dropAll($db);
    }
});

test('import writes every table as show columns lists it on a real maria db', function (): void {
    $db = $this->mariaDb();
    try {
        $db->executeStatement('CREATE TABLE ' . self::PROBE . " (id int(10) unsigned NOT NULL, name varchar(20) DEFAULT 'a', PRIMARY KEY (id)) ENGINE=InnoDB");
        $store = $this->store($db);
        $store->reset(DatabaseTarget::Local);
        $catalog = $this->audit($db)->catalog(DatabaseTarget::Local);

        expect($store->import(DatabaseTarget::Local, $catalog))->toBeTrue();

        expect(array_map(
            static fn(array $row): array => [$row['table_name'], (int) $row['table_sequence'], $row['table_field']],
            $db->fetchAllAssociative('SELECT * FROM table_columns WHERE table_name = ? ORDER BY table_sequence', [self::PROBE]),
        ))->toBe([[self::PROBE, 1, 'id'], [self::PROBE, 2, 'name']]);
        expect($db->fetchOne('SELECT table_default FROM table_columns WHERE table_name = ? AND table_field = ?', [self::PROBE, 'name']))->toBe('a');
        expect(array_map('strval', array_values($db->fetchAssociative(
            'SELECT idx_table_name, idx_non_unique, idx_key_name, idx_seq_in_index, idx_column_name FROM table_indexes WHERE idx_table_name = ?',
            [self::PROBE],
        ) ?: [])))->toBe([self::PROBE, '0', 'PRIMARY', '1', 'id']);
        $imported = array_column($db->fetchAllAssociative('SELECT DISTINCT table_name FROM table_columns'), 'table_name');
        $listed = array_map(static fn(LiveTable $table): string => $table->name, $catalog->tables());
        sort($imported);
        sort($listed);
        expect($imported)->toBe($listed);
    } finally {
        $this->dropAll($db);
    }
});

test('export dumps from the configured server with the password only in its environment', function (): void {
    $bin = $this->fakeDump(0);
    $store = $this->store(self::noSettings(), dumpBinary: $bin . '/mariadb-dump');

    $this->withPath($bin, static function () use ($store): void {
        expect($store->export(DatabaseTarget::Local))->toBeTrue();
    });

    $argv = json_decode((string) file_get_contents($this->root . '/argv.json'), true);
    expect(json_decode((string) file_get_contents($this->root . '/binary.json'), true))->toBe(realpath($bin . '/mariadb-dump'));
    expect($argv)->toBe(['--extended-insert=FALSE', '--host=db.example', '--port=3307', '--ssl-ca=/tls/ca.pem', '--ssl-key=/tls/key.pem',
        '--user=-u-root', '--', 'cacti', 'table_columns', 'table_indexes']);
    self::assertStringNotContainsString('p w', implode(' ', $argv));
    $env = json_decode((string) file_get_contents($this->root . '/env.json'), true);
    expect($env)->toBeArray();
    $expected = ['MYSQL_PWD', 'PATH'];
    if (getenv('HOME') !== false) {
        $expected[] = 'HOME';
    }
    sort($expected);
    // macOS's CoreFoundation sets this in every PHP process it starts,
    // the fake included, even under an explicit environment.
    $names = array_values(array_diff(array_keys($env), PHP_OS_FAMILY === 'Darwin' ? ['__CF_USER_TEXT_ENCODING'] : []));
    sort($names);
    expect($names)->toBe($expected);
    expect($env['MYSQL_PWD'])->toBe('p w"\'$x');
    expect(file_get_contents($this->root . DbalAuditBaselineStore::FILE))->toBe("-- dump of " . implode(' ', $argv) . "\n");
});

test('export passes no tls files when the connection does not use tls', function (): void {
    $bin = $this->fakeDump(0, false);
    $store = $this->store(self::noSettings(), dumpBinary: $bin . '/mariadb-dump');

    $this->withPath($bin, static function () use ($store): void {
        expect($store->export(DatabaseTarget::Local))->toBeTrue();
    });

    expect(json_decode((string) file_get_contents($this->root . '/argv.json'), true))->toBe(['--extended-insert=FALSE', '--host=db.example', '--port=3307', '--user=-u-root', '--', 'cacti', 'table_columns', 'table_indexes']);
});

test('a failed export leaves the file and logs the exit code', function (): void {
    $bin = $this->fakeDump(2);
    (new Filesystem())->dumpFile($this->root . DbalAuditBaselineStore::FILE, "kept\n");
    $store = $this->store(self::noSettings(), dumpBinary: $bin . '/mariadb-dump');

    $this->withPath($bin, static function () use ($store): void {
        expect($store->export(DatabaseTarget::Local))->toBeFalse();
    });

    expect(file_get_contents($this->root . DbalAuditBaselineStore::FILE))->toBe("kept\n");
    self::assertMatchesRegularExpression("/^\\d{2}\\/\\d{2}\\/\\d{4} \\d{2}:\\d{2}:\\d{2} - DBCALL ERROR: mysqldump failed with exit code 2 for database 'cacti'\n$/", $this->log());
});

test('a timed out export leaves the file and logs the timeout', function (): void {
    $bin = $this->fakeDump(0, true, 30);
    (new Filesystem())->dumpFile($this->root . DbalAuditBaselineStore::FILE, "kept\n");
    $store = $this->store(self::noSettings(), 0.5, $bin . '/mariadb-dump');

    $this->withPath($bin, static function () use ($store): void {
        expect($store->export(DatabaseTarget::Local))->toBeFalse();
    });

    expect(file_get_contents($this->root . DbalAuditBaselineStore::FILE))->toBe("kept\n");
    // Filesystem::dumpFile() writes a temporary file beside the target first.
    expect(glob($this->root . '/docs/*.sql*'))->toBe([$this->root . DbalAuditBaselineStore::FILE]);
    self::assertMatchesRegularExpression("/^\\d{2}\\/\\d{2}\\/\\d{4} \\d{2}:\\d{2}:\\d{2} - DBCALL ERROR: mysqldump timed out after 0.5 seconds for database 'cacti'\n$/", $this->log());
});

test('an export that cannot be written returns false and logs it', function (): void {
    $bin = $this->fakeDump(0);
    // A directory where the file should be makes the final rename fail.
    mkdir($this->root . DbalAuditBaselineStore::FILE);
    $store = $this->store(self::noSettings(), dumpBinary: $bin . '/mariadb-dump');

    $this->withPath($bin, static function () use ($store): void {
        expect($store->export(DatabaseTarget::Local))->toBeFalse();
    });

    self::assertDirectoryExists($this->root . DbalAuditBaselineStore::FILE);
    self::assertMatchesRegularExpression("/ - DBCALL ERROR: could not write the audit schema dump for database 'cacti'\n$/", $this->log());
});

test('export needs the docs directory', function (): void {
    $bin = $this->fakeDump(0);
    rmdir($this->root . '/docs');
    $store = $this->store(self::noSettings());

    $this->withPath($bin, static function () use ($store): void {
        expect($store->export(DatabaseTarget::Local))->toBeFalse();
    });

    self::assertFileDoesNotExist($this->root . '/argv.json');
});
