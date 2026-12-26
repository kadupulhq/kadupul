<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\Platform\Application\Command\WidenIdColumns;
use Kadupul\Platform\Application\Port\ColumnCatalog;
use Kadupul\Platform\Application\Port\DatabaseTarget;
use Kadupul\Platform\Application\ReadModel\WideningEvent;
use Kadupul\Platform\Domain\Schema\ColumnChange;
use Kadupul\Platform\Domain\Schema\ColumnDefinition;
use Kadupul\Platform\Domain\Schema\IdColumns;
use Kadupul\Platform\Infrastructure\Legacy\LegacyOperatorLog;
use Kadupul\Platform\Infrastructure\Persistence\DbalColumnWidening;
use Kadupul\Platform\Infrastructure\Persistence\MaintenanceConnections;
use Kadupul\Tests\Fixtures\ConsoleOperatorDatabase;
use Kadupul\Tests\Fixtures\MaintenanceOperator;
use Kadupul\Tests\Fixtures\RealMariaDb;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;

abstract class ColumnWideningFixture extends TestCase
{
    use ConsoleOperatorDatabase;

    use MaintenanceOperator;

    use RealMariaDb;

    protected const string PROBE = 'kadupul_widen_probe';

    protected const string HOSTILE = 'we`ird; DROP TABLE kadupul_widen_probe; --';

    protected string $root;

    protected function setUp(): void
    {
        $this->root = $this->installationRoot('kadupul-widen-');
    }

    /** @return iterable<string, array{string, bool}> */
    public static function types(): iterable
    {
        yield 'mediumint' => ['mediumint(8) unsigned', true];
        yield 'upper-case mediumint' => ['MEDIUMINT(8) UNSIGNED', true];
        yield 'smallint' => ['smallint(5) unsigned', true];
        yield 'tinyint' => ['tinyint(4)', true];
        yield 'signed int' => ['int(11)', true];
        yield 'int unsigned' => ['int(10) unsigned', false];
        yield 'MySQL 8 int unsigned' => ['int unsigned', false];
        yield 'zerofill' => ['int(10) unsigned zerofill', false];
        yield 'bigint is never narrowed' => ['bigint(20) unsigned', false];
        yield 'text is left alone' => ['varchar(20)', false];
        yield 'a name that only starts like an integer' => ['integerish', false];
    }

    /** @return iterable<string, array{string, bool}> */
    public static function extras(): iterable
    {
        yield 'plain' => ['', true];
        yield 'auto-increment' => ['auto_increment', true];
        yield 'MariaDB virtual' => ['VIRTUAL GENERATED', false];
        yield 'MariaDB stored' => ['STORED GENERATED', false];
        yield 'MySQL 8 expression default' => ['DEFAULT_GENERATED', false];
        yield 'invisible' => ['INVISIBLE', false];
        yield 'invisible auto-increment' => ['auto_increment, INVISIBLE', false];
    }

    protected function adapter(Connection $db): DbalColumnWidening
    {
        return new DbalColumnWidening(new MaintenanceConnections($db, $db, new LegacyOperatorLog($this->root, new Filesystem(), new MockClock())));
    }

    protected function log(): string
    {
        return is_file($this->root . '/log/cacti.log') ? (string) file_get_contents($this->root . '/log/cacti.log') : '';
    }

    /** @return list<ColumnDefinition> */
    protected static function changes(ColumnCatalog $catalog, string $table): array
    {
        return $catalog->columns($table);
    }

    /** The use case over the real adapter, acting as an operator who holds realm 26. */
    protected function widenUseCase(Connection $db): WidenIdColumns
    {
        return new WidenIdColumns($this->maintenanceTarget(), $this->adapter($db), $this->recordingAudit());
    }
}

pest()->extend(ColumnWideningFixture::class);

dataset('types', ColumnWideningFixture::types(...));

dataset('extras', ColumnWideningFixture::extras(...));

test('only narrow integers need widening', function (string $type, bool $expected): void {
    expect((new ColumnDefinition('c', $type, false, null, ''))->needsWidening())->toBe($expected);
})->with('types');

test('the change keeps nullability and default', function (): void {
    expect((new ColumnDefinition('id', 'mediumint(8) unsigned', false, null, 'auto_increment'))->change())->toEqual(new ColumnChange('id', true, false, null));
    expect((new ColumnDefinition('a', 'mediumint(8) unsigned', false, '0', ''))->change())->toEqual(new ColumnChange('a', false, false, '0'));
    expect((new ColumnDefinition('b', 'int(11)', true, '5', ''))->change())->toEqual(new ColumnChange('b', false, true, '5'));
    // SHOW COLUMNS reports an empty default as ''; the original treated it as none.
    expect((new ColumnDefinition('c', 'smallint(5)', false, '', ''))->change())->toEqual(new ColumnChange('c', false, false, null));
    expect((new ColumnDefinition('id', 'mediumint(8) unsigned', false, null, 'auto_increment, INVISIBLE'))->change()->autoIncrement)->toBeTrue();
    expect((new ColumnDefinition('id', 'mediumint(8) unsigned', false, null, 'AUTO_INCREMENT'))->change()->autoIncrement)->toBeTrue();
});

test('generated and invisible columns are not changeable', function (string $extra, bool $expected): void {
    expect((new ColumnDefinition('c', 'mediumint(8) unsigned', false, null, $extra))->changeable())->toBe($expected);
})->with('extras');

test('same as compares every attribute', function (): void {
    $column = new ColumnDefinition('c', 'mediumint(8) unsigned', false, '0', '');
    expect($column->sameAs(new ColumnDefinition('c', 'mediumint(8) unsigned', false, '0', '')))->toBeTrue();
    foreach ([
        new ColumnDefinition('C', 'mediumint(8) unsigned', false, '0', ''),
        new ColumnDefinition('c', 'int(10) unsigned', false, '0', ''),
        new ColumnDefinition('c', 'mediumint(8) unsigned', true, '0', ''),
        new ColumnDefinition('c', 'mediumint(8) unsigned', false, null, ''),
        new ColumnDefinition('c', 'mediumint(8) unsigned', false, '0', 'INVISIBLE'),
    ] as $other) {
        expect($column->sameAs($other))->toBeFalse();
    }
});

test('the known list is the original one', function (): void {
    expect(IdColumns::KNOWN)->toHaveCount(24);
    expect(IdColumns::KNOWN['graph_templates_item'])->toBe(['id', 'local_graph_template_item_id', 'local_graph_id', 'task_item_id']);
    expect(IdColumns::SHARED)->toBe(['graph_id', 'data_id']);
});

test('the catalog matches names exactly', function (): void {
    $column = new ColumnDefinition('graph_id', 'mediumint(8) unsigned', false, '0', '');
    $catalog = new ColumnCatalog(['b' => [$column], 'a' => [], '123' => [$column]]);
    expect($catalog->tables())->toBe(['b', 'a', '123']);
    expect($catalog->has('b'))->toBeTrue();
    expect($catalog->has('B'))->toBeFalse();
    expect($catalog->columns('b'))->toBe([$column]);
    expect($catalog->columns('B'))->toBe([]);
});

test('statements quote names and defaults', function (): void {
    // A MariaDB platform without a server: quoting needs no connection.
    $db = DriverManager::getConnection(['driver' => 'pdo_mysql', 'serverVersion' => '11.8.0-MariaDB']);
    expect($this->adapter($db)->statement(DatabaseTarget::Local, 'we`ird', [
        new ColumnDefinition('id', 'mediumint(8) unsigned', false, null, 'auto_increment'),
        new ColumnDefinition('a', 'mediumint(8) unsigned', false, '0', ''),
        new ColumnDefinition('b', 'int(11)', true, "it's\\", ''),
        new ColumnDefinition('c', 'smallint(5)', false, null, ''),
        new ColumnDefinition('d', 'tinyint(4)', true, null, ''),
    ]))->toBe('ALTER TABLE `we``ird` MODIFY COLUMN `id` int(10) unsigned NOT NULL AUTO_INCREMENT, '
        . "MODIFY COLUMN `a` int(10) unsigned NOT NULL DEFAULT '0', "
        . "MODIFY COLUMN `b` int(10) unsigned DEFAULT 'it''s\\\\', "
        . 'MODIFY COLUMN `c` int(10) unsigned NOT NULL, '
        . 'MODIFY COLUMN `d` int(10) unsigned DEFAULT NULL');
});

test('a hostile name stays one quoted identifier', function (): void {
    $db = DriverManager::getConnection(['driver' => 'pdo_mysql', 'serverVersion' => '11.8.0-MariaDB']);
    expect($this->adapter($db)->statement(DatabaseTarget::Local, self::HOSTILE, [new ColumnDefinition('graph_id`; --', 'mediumint(8) unsigned', false, null, '')]))->toBe('ALTER TABLE `we``ird; DROP TABLE kadupul_widen_probe; --` MODIFY COLUMN `graph_id``; --` int(10) unsigned NOT NULL');
});

test('against a real maria db', function (): void {
    $db = $this->realMariaDb();
    try {
        $db->executeStatement('DROP VIEW IF EXISTS kadupul_widen_view');
        $db->executeStatement('DROP TABLE IF EXISTS ' . self::PROBE);
        $db->executeStatement('CREATE TABLE ' . self::PROBE . " (id MEDIUMINT(8) UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, graph_id MEDIUMINT(8) UNSIGNED NOT NULL DEFAULT '0', "
            . "data_id INT(11) NULL DEFAULT '5', x SMALLINT(5) NULL, y TINYINT(4) NOT NULL, z INT(11) NULL DEFAULT NULL) ENGINE=InnoDB");
        $db->executeStatement('CREATE VIEW kadupul_widen_view AS SELECT graph_id FROM ' . self::PROBE);
        $adapter = $this->adapter($db);
        $catalog = $adapter->catalog(DatabaseTarget::Local);
        // Views are not base tables and cannot be altered.
        expect($catalog->has('kadupul_widen_view'))->toBeFalse();
        expect($catalog->columns('kadupul_widen_probe_absent'))->toBe([]);
        $columns = $catalog->columns(self::PROBE);
        expect(array_map(static fn(ColumnDefinition $c): string => $c->name, $columns))->toBe(['id', 'graph_id', 'data_id', 'x', 'y', 'z']);
        // information_schema writes DEFAULT NULL as the word NULL; it is no default.
        expect(array_map(static fn(ColumnDefinition $c): ?string => $c->default, $columns))->toBe([null, '0', '5', null, null, null]);
        expect($adapter->widen(DatabaseTarget::Local, self::PROBE, self::changes($catalog, self::PROBE)))->toBeTrue();
        $after = $adapter->catalog(DatabaseTarget::Local)->columns(self::PROBE);
        expect(array_map(static fn(ColumnDefinition $c): string => $c->type, $after))->toBe(array_fill(0, 6, 'int(10) unsigned'));
        expect(array_map(static fn(ColumnDefinition $c): bool => $c->nullable, $after))->toBe([false, false, true, true, false, true]);
        expect([$after[0]->extra, $after[1]->default, $after[2]->default])->toBe(['auto_increment', '0', '5']);
        expect($this->log())->toBe('');
    } finally {
        $db->executeStatement('DROP VIEW IF EXISTS kadupul_widen_view');
        $db->executeStatement('DROP TABLE IF EXISTS ' . self::PROBE);
    }
});

test('a hostile table is widened as one identifier on a real maria db', function (): void {
    $db = $this->realMariaDb();
    $hostile = $db->quoteSingleIdentifier(self::HOSTILE);
    try {
        $db->executeStatement('DROP TABLE IF EXISTS ' . $hostile . ', ' . self::PROBE);
        $db->executeStatement('CREATE TABLE ' . self::PROBE . ' (id INT) ENGINE=InnoDB');
        $db->executeStatement('CREATE TABLE ' . $hostile . " (graph_id MEDIUMINT(8) UNSIGNED NOT NULL DEFAULT '0') ENGINE=InnoDB");
        $adapter = $this->adapter($db);
        $catalog = $adapter->catalog(DatabaseTarget::Local);
        expect($catalog->has(self::HOSTILE))->toBeTrue();
        expect($adapter->widen(DatabaseTarget::Local, self::HOSTILE, self::changes($catalog, self::HOSTILE)))->toBeTrue();
        expect($adapter->catalog(DatabaseTarget::Local)->columns(self::HOSTILE)[0]->type)->toBe('int(10) unsigned');
        expect($adapter->catalog(DatabaseTarget::Local)->has(self::PROBE))->toBeTrue();
    } finally {
        $db->executeStatement('DROP TABLE IF EXISTS ' . $hostile . ', ' . self::PROBE);
    }
});

test('a name the catalog lacks sends nothing on a real maria db', function (): void {
    $db = $this->realMariaDb();
    try {
        $db->executeStatement('DROP TABLE IF EXISTS ' . self::PROBE);
        $db->executeStatement('CREATE TABLE ' . self::PROBE . " (graph_id MEDIUMINT(8) UNSIGNED NOT NULL DEFAULT '0') ENGINE=InnoDB");
        $adapter = $this->adapter($db);
        $change = [new ColumnDefinition('graph_id', 'mediumint(8) unsigned', false, '0', '')];
        // Letter case differs, which a case-insensitive server would accept.
        expect($adapter->widen(DatabaseTarget::Local, strtoupper(self::PROBE), $change))->toBeFalse();
        expect($adapter->widen(DatabaseTarget::Local, self::PROBE, [...$change, new ColumnDefinition('GRAPH_ID', 'mediumint(8) unsigned', false, '0', '')]))->toBeFalse();
        expect($adapter->widen(DatabaseTarget::Local, 'kadupul_widen_probe_absent', $change))->toBeFalse();
        expect($adapter->catalog(DatabaseTarget::Local)->columns(self::PROBE)[0]->type)->toBe('mediumint(8) unsigned');
        // No DBCALL line: nothing reached the server to fail.
        expect($this->log())->toBe('');
    } finally {
        $db->executeStatement('DROP TABLE IF EXISTS ' . self::PROBE);
    }
});

test('a refused statement is logged and reported on a real maria db', function (): void {
    $db = $this->realMariaDb();
    try {
        $db->executeStatement('DROP TABLE IF EXISTS ' . self::PROBE);
        $db->executeStatement('CREATE TABLE ' . self::PROBE . ' (graph_id INT(11) NOT NULL) ENGINE=InnoDB');
        $db->executeStatement('INSERT INTO ' . self::PROBE . ' VALUES (-1)');
        $db->executeStatement('DROP TABLE IF EXISTS settings');
        $db->executeStatement('CREATE TABLE settings (name varchar(50) PRIMARY KEY, value varchar(1024))');
        $db->executeStatement("INSERT INTO settings VALUES ('path_cactilog', ?), ('log_verbosity', '5')", [$this->root . '/log/cacti.log']);
        // A signed column holding -1 becomes unsigned, which strict mode refuses, as it did for the original.
        $db->executeStatement("SET SESSION sql_mode = 'STRICT_ALL_TABLES'");
        expect($this->adapter($db)->widen(DatabaseTarget::Local, self::PROBE, [new ColumnDefinition('graph_id', 'int(11)', false, null, '')]))->toBeFalse();
        self::assertMatchesRegularExpression("/ - DBCALL ERROR: A DB Exec Failed!, Error: \\d+, SQL: 'ALTER TABLE `kadupul_widen_probe` MODIFY COLUMN `graph_id` int\\(10\\) unsigned NOT NULL'\n/", $this->log());
    } finally {
        $db->executeStatement('DROP TABLE IF EXISTS settings, ' . self::PROBE);
    }
});

test('a column changed since the read sends nothing on a real maria db', function (): void {
    $db = $this->realMariaDb();
    try {
        $db->executeStatement('DROP TABLE IF EXISTS ' . self::PROBE);
        $db->executeStatement('CREATE TABLE ' . self::PROBE . " (graph_id MEDIUMINT(8) UNSIGNED NOT NULL DEFAULT '0') ENGINE=InnoDB");
        $adapter = $this->adapter($db);
        $read = $adapter->catalog(DatabaseTarget::Local)->columns(self::PROBE);
        // Another session changes the column between the read and the statement.
        $db->executeStatement('ALTER TABLE ' . self::PROBE . " MODIFY graph_id MEDIUMINT(8) UNSIGNED NULL DEFAULT '7'");
        expect($adapter->widen(DatabaseTarget::Local, self::PROBE, $read))->toBeFalse();
        $now = $adapter->catalog(DatabaseTarget::Local)->columns(self::PROBE)[0];
        expect([$now->type, $now->nullable, $now->default])->toBe(['mediumint(8) unsigned', true, '7']);
        expect($this->log())->toBe('');
    } finally {
        $db->executeStatement('DROP TABLE IF EXISTS ' . self::PROBE);
    }
});

test('generated and invisible columns are read as such on a real maria db', function (): void {
    $db = $this->realMariaDb();
    try {
        $db->executeStatement('DROP TABLE IF EXISTS ' . self::PROBE);
        $db->executeStatement('CREATE TABLE ' . self::PROBE . ' (id MEDIUMINT(8) UNSIGNED NOT NULL AUTO_INCREMENT INVISIBLE PRIMARY KEY, '
            . 'c MEDIUMINT(8) NOT NULL DEFAULT 0, graph_id MEDIUMINT(8) UNSIGNED INVISIBLE DEFAULT 0, data_id MEDIUMINT(8) AS (c + 1) VIRTUAL, x MEDIUMINT(8) AS (c + 2) STORED) ENGINE=InnoDB');
        $columns = $this->adapter($db)->catalog(DatabaseTarget::Local)->columns(self::PROBE);
        expect(array_map(static fn(ColumnDefinition $c): string => $c->extra, $columns))->toBe(['auto_increment, INVISIBLE', '', 'INVISIBLE', 'VIRTUAL GENERATED', 'STORED GENERATED']);
        expect(array_map(static fn(ColumnDefinition $c): bool => $c->changeable(), $columns))->toBe([false, true, false, false, false]);
        expect($columns[0]->change()->autoIncrement)->toBeTrue();
        $report = $this->widenUseCase($db)(false, null, true);
        $probe = array_values(array_filter($report->steps, static fn(array $s): bool => $s['table'] === self::PROBE));
        expect(array_map(static fn(array $s): array => [$s['column'], $s['event']], $probe))->toBe([['graph_id', WideningEvent::Skipped], ['data_id', WideningEvent::Skipped]]);
        expect($report->tables())->toBe(0);
    } finally {
        $db->executeStatement('DROP TABLE IF EXISTS ' . self::PROBE);
    }
});

test('an expression default fails is reported and audited on a real maria db', function (): void {
    $db = $this->realMariaDb();
    try {
        $db->executeStatement('DROP TABLE IF EXISTS settings, ' . self::PROBE);
        $db->executeStatement('CREATE TABLE settings (name varchar(50) PRIMARY KEY, value varchar(1024))');
        $db->executeStatement("INSERT INTO settings VALUES ('path_cactilog', ?), ('log_verbosity', '5')", [$this->root . '/log/cacti.log']);
        $db->executeStatement('CREATE TABLE ' . self::PROBE . ' (graph_id INT(11) NOT NULL DEFAULT (1 + 1)) ENGINE=InnoDB');
        $report = $this->widenUseCase($db)(false, null, true);
        // MariaDB lists the default as "(1 + 1)"; as a quoted literal it is not an integer.
        expect($report->altered())->toBe([['table' => self::PROBE, 'column' => null, 'event' => WideningEvent::Failed,
            'statement' => 'ALTER TABLE `kadupul_widen_probe` MODIFY COLUMN `graph_id` int(10) unsigned NOT NULL DEFAULT \'(1 + 1)\'']]);
        expect([$report->tables(), $report->failed()])->toBe([1, 1]);
        expect(array_map(static fn(AuditEvent $e): array => [$e->targetId, $e->outcome], $this->events))->toBe([['local:' . self::PROBE, AuditEvent::FAILED]]);
        expect($this->log())->toContain(' - DBCALL ERROR: A DB Exec Failed!, Error: 1067, SQL: ');
        expect($this->adapter($db)->catalog(DatabaseTarget::Local)->columns(self::PROBE)[0]->type)->toBe('int(11)');
    } finally {
        $db->executeStatement('DROP TABLE IF EXISTS settings, ' . self::PROBE);
    }
});
