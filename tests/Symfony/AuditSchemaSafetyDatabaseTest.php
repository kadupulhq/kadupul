<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Doctrine\DBAL\Connection;
use Kadupul\Platform\Application\Port\DatabaseTarget;
use Kadupul\Platform\Domain\Schema\AuditBaseline;
use Kadupul\Platform\Domain\Schema\BaselineColumn;
use Kadupul\Platform\Domain\Schema\IndexAlgorithm;
use Kadupul\Platform\Domain\Schema\PluginSchemaChanges;
use Kadupul\Platform\Domain\Schema\RebuildIndex;
use Kadupul\Platform\Domain\Schema\TableAlter;
use Kadupul\Platform\Domain\Schema\TableAudit;
use Kadupul\Platform\Infrastructure\Legacy\InstallationVersion;
use Kadupul\Platform\Infrastructure\Legacy\LegacyOperatorLog;
use Kadupul\Platform\Infrastructure\Persistence\DbalSchemaAudit;
use Kadupul\Platform\Infrastructure\Persistence\MaintenanceConnections;
use Kadupul\Tests\Fixtures\RealMariaDb;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;

abstract class AuditSchemaSafetyDatabaseFixture extends TestCase
{
    use RealMariaDb;

    protected const string TABLE = 'kadupul_schema_safety_probe';

    protected function adapter(Connection $db): DbalSchemaAudit
    {
        $filesystem = new Filesystem();
        $clock = new MockClock();
        return new DbalSchemaAudit(new MaintenanceConnections($db, $db, new LegacyOperatorLog(__DIR__, $filesystem, $clock)), new InstallationVersion(__DIR__, $db, $filesystem, $clock));
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function signedValues(): iterable
    {
        yield 'negative values' => ['int', 'int unsigned', '-1'];
        yield 'unsigned upper boundary' => ['int unsigned', 'int', '4294967295'];
    }

    /** @return iterable<string, array{bool, bool}> */
    public static function indexOutcomes(): iterable
    {
        yield 'stored index confirmed' => [false, false];
        yield 'index disappears before readback' => [true, false];
        yield 'actual metadata fetch fails after committed DDL' => [false, true];
    }
}

pest()->extend(AuditSchemaSafetyDatabaseFixture::class);

dataset('signed values', AuditSchemaSafetyDatabaseFixture::signedValues(...));

dataset('index outcomes', AuditSchemaSafetyDatabaseFixture::indexOutcomes(...));

test('actual repair preserves local text and collation while restoring default and missing column', function (): void {
    $db = $this->realMariaDb();
    $table = self::TABLE;
    $db->executeStatement("CREATE TABLE $table (x varchar(20) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL DEFAULT 'old') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    try {
        $db->executeStatement("INSERT INTO $table VALUES (?)", ['Égal']);
        $adapter = $this->adapter($db);
        $before = $adapter->catalog(DatabaseTarget::Local)->table($table);
        self::assertNotNull($before);
        $baseline = new AuditBaseline([
            new BaselineColumn($table, 1, 'x', 'varchar(20)', 'NO', '', 'new', '', 'utf8mb4_unicode_ci'),
            new BaselineColumn($table, 2, 'missing', 'int(10)', 'NO', '', '0', ''),
        ], []);
        $audit = TableAudit::of($before, $baseline, PluginSchemaChanges::none(), true);
        expect($audit->warnings)->toBe(1);
        expect($audit->alter($before->status)->buildable())->toBeTrue();
        expect($adapter->alter(DatabaseTarget::Local, $audit->alter($before->status), $before))->toBeTrue();
        $stored = $db->fetchAllAssociative("SHOW FULL COLUMNS FROM $table");
        expect($stored[0]['Collation'])->toBe('utf8mb4_bin');
        expect(\Kadupul\Platform\Infrastructure\Persistence\ColumnDdl::defaultValue($stored[0]['Default']))->toBe('new');
        expect($stored[1]['Field'])->toBe('missing');
        expect($db->fetchAllAssociative("SELECT x, missing FROM $table"))->toBe([['x' => 'Égal', 'missing' => 0]]);
        $after = $adapter->catalog(DatabaseTarget::Local)->table($table);
        $remaining = TableAudit::of($after, $baseline, PluginSchemaChanges::none(), true);
        expect($remaining->errors)->toBe(0);
        expect($remaining->warnings)->toBe(1);
        expect($remaining->clauses)->toBe([]);
    } finally {
        $db->executeStatement("DROP TABLE $table");
        $db->close();
    }
});

test('actual signedness refusal preserves stored type and out of range values', function (string $live, string $target, string $value): void {
    $db = $this->realMariaDb();
    $table = self::TABLE;
    $db->executeStatement("CREATE TABLE $table (x $live NOT NULL DEFAULT 0) ENGINE=InnoDB");
    try {
        $db->executeStatement("INSERT INTO $table VALUES (?)", [$value]);
        $adapter = $this->adapter($db);
        $before = $adapter->catalog(DatabaseTarget::Local)->table($table);
        $audit = TableAudit::of($before, new AuditBaseline([new BaselineColumn($table, 1, 'x', $target, 'NO', '', '0', '')], []), PluginSchemaChanges::none(), true);
        expect($audit->errors)->toBe(1);
        expect($audit->widened)->toBe([]);
        expect($audit->alter($before->status)->buildable())->toBeFalse();
        expect($adapter->catalog(DatabaseTarget::Local)->table($table)->columns)->toBe($before->columns);
        expect((string) $db->fetchOne("SELECT x FROM $table"))->toBe($value);
    } finally {
        $db->executeStatement("DROP TABLE $table");
        $db->close();
    }
})->with('signed values');

test('actual inno db refuses hash before dropping the primary key', function (): void {
    $db = $this->realMariaDb();
    $table = self::TABLE;
    $db->executeStatement("CREATE TABLE $table (x int NOT NULL PRIMARY KEY) ENGINE=InnoDB");
    try {
        $db->executeStatement("INSERT INTO $table VALUES (7)");
        $adapter = $this->adapter($db);
        $before = $adapter->catalog(DatabaseTarget::Local)->table($table);
        $alter = new TableAlter($table, [new RebuildIndex([null], true, true, 'PRIMARY', ['x'], IndexAlgorithm::Hash, 'legacy')], $before->status);
        expect($adapter->alter(DatabaseTarget::Local, $alter, $before))->toBeFalse();
        expect($adapter->catalog(DatabaseTarget::Local)->table($table)->indexes)->toBe($before->indexes);
        expect((int) $db->fetchOne("SELECT x FROM $table"))->toBe(7);
    } finally {
        $db->executeStatement("DROP TABLE $table");
        $db->close();
    }
});

test('actual memory hash index is admitted and confirmed', function (): void {
    $db = $this->realMariaDb();
    $table = self::TABLE;
    $db->executeStatement("CREATE TABLE $table (x int NOT NULL) ENGINE=MEMORY DEFAULT CHARSET=utf8mb4");
    try {
        $db->executeStatement("INSERT INTO $table VALUES (7)");
        $adapter = $this->adapter($db);
        $before = $adapter->catalog(DatabaseTarget::Local)->table($table);
        $alter = new TableAlter($table, [new RebuildIndex([], false, true, 'confirmed', ['x'], IndexAlgorithm::Hash, 'legacy')], $before->status);
        expect($adapter->alter(DatabaseTarget::Local, $alter, $before))->toBeTrue();
        $stored = $db->fetchAllAssociative("SHOW INDEXES FROM $table");
        expect($stored)->toHaveCount(1);
        expect($stored[0]['Index_type'])->toBe('HASH');
        expect((string) $stored[0]['Non_unique'])->toBe('0');
        expect((int) $db->fetchOne("SELECT x FROM $table"))->toBe(7);
    } finally {
        $db->executeStatement("DROP TABLE $table");
        $db->close();
    }
});

test('actual missing text column uses explicit collation and literal default', function (): void {
    $db = $this->realMariaDb();
    $table = self::TABLE;
    $db->executeStatement("CREATE TABLE $table (x int NOT NULL DEFAULT 0) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    try {
        $db->executeStatement("INSERT INTO $table VALUES (7)");
        $adapter = $this->adapter($db);
        $before = $adapter->catalog(DatabaseTarget::Local)->table($table);
        $baseline = new AuditBaseline([
            new BaselineColumn($table, 1, 'x', 'int(11)', 'NO', '', '0', ''),
            new BaselineColumn($table, 2, 'missing', 'varchar(20)', 'NO', '', "l'été", '', 'utf8mb4_bin'),
        ], []);
        $audit = TableAudit::of($before, $baseline, PluginSchemaChanges::none(), true);
        expect($adapter->alter(DatabaseTarget::Local, $audit->alter($before->status), $before))->toBeTrue();
        $stored = $db->fetchAllAssociative("SHOW FULL COLUMNS FROM $table");
        expect($stored[1]['Collation'])->toBe('utf8mb4_bin');
        expect(\Kadupul\Platform\Infrastructure\Persistence\ColumnDdl::defaultValue($stored[1]['Default']))->toBe("l'été");
        expect($db->fetchOne("SELECT missing FROM $table"))->toBe("l'été");
    } finally {
        $db->executeStatement("DROP TABLE $table");
        $db->close();
    }
});

test('actual index write must survive the readback before success', function (bool $removeAfterWrite, bool $failReadback): void {
    $original = $this->realMariaDb();
    $db = new class ($original->getParams(), $original->getDriver(), $original->getConfiguration()) extends Connection {
        public bool $removeAfterWrite = false;
        public bool $failReadback = false;
        private bool $altered = false;
        public function executeStatement(string $sql, array $params = [], array $types = []): int|string
        {
            $result = parent::executeStatement($sql, $params, $types);
            $this->altered = $this->altered || str_starts_with($sql, 'ALTER TABLE');
            if ($this->removeAfterWrite && str_starts_with($sql, 'ALTER TABLE')) {
                $this->removeAfterWrite = false;
                parent::executeStatement('ALTER TABLE kadupul_schema_safety_probe DROP INDEX confirmed');
            }
            return $result;
        }
        public function fetchAllAssociative(string $query, array $params = [], array $types = []): array
        {
            if ($this->failReadback && $this->altered && str_starts_with($query, 'SHOW INDEXES')) {
                $this->failReadback = false;
                // A genuine driver metadata error at the new late-read
                // phase, with the actual newly stored index still intact.
                return parent::fetchAllAssociative('SHOW INDEXES FROM kadupul_schema_safety_absent');
            }
            return parent::fetchAllAssociative($query, $params, $types);
        }
    };
    $original->close();
    $table = self::TABLE;
    $db->executeStatement("CREATE TABLE $table (x int NOT NULL) ENGINE=InnoDB");
    try {
        $db->executeStatement("INSERT INTO $table VALUES (7)");
        $adapter = $this->adapter($db);
        $before = $adapter->catalog(DatabaseTarget::Local)->table($table);
        $alter = new TableAlter($table, [new RebuildIndex([], false, false, 'confirmed', ['x'], IndexAlgorithm::Btree, 'legacy')], $before->status);
        $db->removeAfterWrite = $removeAfterWrite;
        $db->failReadback = $failReadback;
        expect($adapter->alter(DatabaseTarget::Local, $alter, $before))->toBe(!$removeAfterWrite && !$failReadback);
        $stored = $db->fetchAllAssociative("SHOW INDEXES FROM $table");
        expect($stored)->toHaveCount($removeAfterWrite ? 0 : 1);
        if (!$removeAfterWrite) {
            expect($stored[0]['Key_name'])->toBe('confirmed');
            expect($stored[0]['Column_name'])->toBe('x');
            expect($stored[0]['Index_type'])->toBe('BTREE');
        }
        expect((int) $db->fetchOne("SELECT x FROM $table"))->toBe(7);
    } finally {
        $db->executeStatement("DROP TABLE $table");
        $db->close();
    }
})->with('index outcomes');
