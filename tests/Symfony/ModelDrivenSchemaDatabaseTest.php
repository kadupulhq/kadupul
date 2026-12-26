<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\ModelDrivenSchemaDatabase;

use Kadupul\Platform\Domain\Schema\AuditSchemaDump;
use Kadupul\Platform\Domain\Schema\AuditTableStatus;
use Kadupul\Platform\Domain\Schema\LiveTable;
use Kadupul\Platform\Domain\Schema\PluginSchemaChanges;
use Kadupul\Platform\Domain\Schema\TableAudit;
use Kadupul\Platform\Domain\Schema\TableStatus;
use PDO;
use PDOStatement;
use RuntimeException;

use function Kadupul\Tests\inIsolatedProcess;
use function Kadupul\Tests\isolated;

// The 1.2.37 step on a real server: it creates what cacti.sql creates, the
// audit finds nothing to repair in either, and a failure stops the step so
// the runner keeps the previous version.

const TABLES = ['kadupul_metric_binding', 'kadupul_writer_ownership'];

beforeEach(function (): void {
    if (!inIsolatedProcess()) {
        return;
    }
    $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
    if ($dsn === false || $dsn === '') {
        $this->markTestSkipped('Set KADUPUL_TEST_MYSQL_DSN to a task-owned native database; the 1.2.37 upgrade was not run.');
    }
    $this->db = new class ($dsn, getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root', getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT]) extends PDO {
        public bool $failCreate = false;

        public function prepare(string $query, array $options = []): PDOStatement|false
        {
            if ($this->failCreate && str_starts_with($query, 'CREATE TABLE')) {
                $query = 'CREATE TABLE kadupul_upgrade_absent.denied (x int)';
            }

            return parent::prepare($query, $options);
        }
    };
    $root = dirname(__DIR__, 2);
    require $root . '/include/global_constants.php';
    require __DIR__ . '/Fixtures/forward_schema_repair_bridge.php';
    require $root . '/install/upgrades/1_2_37.php';
    $GLOBALS['forward_schema_pdo'] = $this->db;
    $GLOBALS['forward_schema_status'] = [];
    drop();
});

afterEach(function (): void {
    if (!inIsolatedProcess()) {
        return;
    }
    if (isset($this->db)) {
        $this->db->failCreate = false;
        drop();
    }
});

test('the upgrade creates what a fresh install creates and the audit accepts both', function (): void {
    isolated(function (): void {
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
        foreach (TABLES as $table) {
            expect(preg_match('/^CREATE TABLE ' . $table . ' \(.*?^\) [^;\n]*;/ms', $sql, $create))->toBe(1);
            execute(rtrim($create[0], ';'));
        }
        $fresh = definitions();
        drop();

        upgrade_to_1_2_37();

        expect($GLOBALS['forward_schema_status'])->not->toContain(DB_STATUS_ERROR)
            ->and(definitions())->toBe($fresh);
        $baseline = AuditSchemaDump::parse((string) file_get_contents(dirname(__DIR__, 2) . '/docs/audit_schema.sql'));
        foreach (TABLES as $table) {
            $audit = TableAudit::of(live($table), $baseline, PluginSchemaChanges::none(), true);
            expect($audit->status)->toBe(AuditTableStatus::Audited)
                ->and([$audit->findings, $audit->errors, $audit->warnings, $audit->clauses])->toBe([[], 0, 0, []], $table);
        }
    });
});

test('a rerun keeps the tables and their rows', function (): void {
    isolated(function (): void {
        upgrade_to_1_2_37();
        execute("INSERT INTO kadupul_writer_ownership VALUES (9, 'traffic_in', 'model_driven', '2026-10-23 00:00:00')");

        upgrade_to_1_2_37();

        expect($GLOBALS['forward_schema_status'])->not->toContain(DB_STATUS_ERROR)
            ->and((string) $this->db->query('SELECT COUNT(*) FROM kadupul_writer_ownership')->fetchColumn())->toBe('1');
    });
});

test('an existing table of another shape stops the step without touching it', function (): void {
    isolated(function (): void {
        execute('CREATE TABLE kadupul_writer_ownership (local_data_id int unsigned NOT NULL PRIMARY KEY, writer varchar(32) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        execute("INSERT INTO kadupul_writer_ownership VALUES (9, 'operator')");

        expect(fn() => upgrade_to_1_2_37())->toThrow(function (RuntimeException $e): void {
            expect($e->getMessage())->toContain('kadupul_writer_ownership is missing or differs');
        }, message: 'The step accepted a table it did not define.');
        expect(array_map(static fn(array $row): array => array_map('strval', $row), $this->db->query('SELECT * FROM kadupul_writer_ownership')->fetchAll(PDO::FETCH_NUM)))->toBe([['9', 'operator']]);
    });
});

test('a failed create stops the step and a retry succeeds', function (): void {
    isolated(function (): void {
        $this->db->failCreate = true;
        expect(fn() => upgrade_to_1_2_37())->toThrow(function (RuntimeException $e): void {
            expect($e->getMessage())->toContain('kadupul_metric_binding is missing');
        }, message: 'The step continued after its CREATE TABLE failed.');
        expect($GLOBALS['forward_schema_status'])->toContain(DB_STATUS_ERROR)
            ->and($this->db->query("SHOW TABLES LIKE 'kadupul\\_%'")->fetchColumn())->toBeFalse();

        $this->db->failCreate = false;
        $GLOBALS['forward_schema_status'] = [];
        upgrade_to_1_2_37();
        expect($GLOBALS['forward_schema_status'])->not->toContain(DB_STATUS_ERROR)
            ->and(definitions())->toHaveCount(2);
    });
});

/** @return array<string, string> SHOW CREATE TABLE by table */
function definitions(): array
{
    $found = [];
    foreach (TABLES as $table) {
        $statement = test()->db->query('SHOW CREATE TABLE ' . $table);
        expect($statement)->not->toBeFalse($table . ' was not created');
        $found[$table] = (string) $statement->fetch(PDO::FETCH_NUM)[1];
    }

    return $found;
}

function live(string $table): LiveTable
{
    $status = test()->db->query("SHOW TABLE STATUS LIKE '" . $table . "'")->fetch(PDO::FETCH_ASSOC);
    $pick = static fn(array $row, array $fields): array => array_map(static fn(string $f): ?string => $row[$f] === null ? null : (string) $row[$f], array_combine($fields, $fields));

    return new LiveTable(
        $table,
        new TableStatus($status['Engine'], $status['Collation'], $status['Row_format'], (int) $status['Rows']),
        array_map(static fn(array $row): array => $pick($row, ['Field', 'Type', 'Collation', 'Null', 'Key', 'Default', 'Extra']), test()->db->query('SHOW FULL COLUMNS FROM ' . $table)->fetchAll(PDO::FETCH_ASSOC)),
        array_map(static fn(array $row): array => $pick($row, ['Table', 'Non_unique', 'Key_name', 'Seq_in_index', 'Column_name', 'Collation', 'Cardinality', 'Sub_part', 'Packed', 'Null', 'Index_type', 'Comment']), test()->db->query('SHOW INDEXES FROM ' . $table)->fetchAll(PDO::FETCH_ASSOC)),
    );
}

function execute(string $sql): void
{
    expect(test()->db->exec($sql))->not->toBeFalse('Fixture SQL failed: ' . $sql);
}

function drop(): void
{
    foreach (TABLES as $table) {
        test()->db->exec('DROP TABLE IF EXISTS ' . $table);
    }
}
