<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests\ApiTokenSchemaUpgrade;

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

// The 1.2.45 step on a real server: it creates the API token table as
// cacti.sql does, the audit accepts it, a rerun keeps rows, and another shape
// or a failed create stops the step before the version is written.

beforeEach(function (): void {
    if (!inIsolatedProcess()) {
        return;
    }
    $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
    if ($dsn === false || $dsn === '') {
        $this->markTestSkipped('Set KADUPUL_TEST_MYSQL_DSN to a task-owned native database; the 1.2.45 upgrade was not run.');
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
    require $root . '/install/upgrades/1_2_45.php';
    $GLOBALS['forward_schema_pdo'] = $this->db;
    $GLOBALS['forward_schema_status'] = [];
    $this->db->exec('DROP TABLE IF EXISTS user_api_token');
});

afterEach(function (): void {
    if (inIsolatedProcess() && isset($this->db)) {
        $this->db->exec('DROP TABLE IF EXISTS user_api_token');
    }
});

test('the upgrade creates what a fresh install creates and the audit accepts it', function (): void {
    isolated(function (): void {
        $root = dirname(__DIR__, 2);
        expect(preg_match('/^CREATE TABLE user_api_token \(.*?^\) [^;\n]*;/ms', (string) file_get_contents($root . '/cacti.sql'), $create))->toBe(1)
            ->and($this->db->exec(rtrim($create[0], ';')))->not->toBeFalse();
        $fresh = definition();
        $this->db->exec('DROP TABLE user_api_token');

        upgrade_to_1_2_45();

        expect($GLOBALS['forward_schema_status'])->not->toContain(DB_STATUS_ERROR)
            ->and(definition())->toBe($fresh);
        $baseline = AuditSchemaDump::parse((string) file_get_contents($root . '/docs/audit_schema.sql'));
        $audit = TableAudit::of(live(), $baseline, PluginSchemaChanges::none(), true);
        expect($audit->status)->toBe(AuditTableStatus::Audited)
            ->and([$audit->findings, $audit->errors, $audit->warnings, $audit->clauses])->toBe([[], 0, 0, []]);
    });
});

test('a rerun keeps the rows', function (): void {
    isolated(function (): void {
        upgrade_to_1_2_45();
        insertToken(str_repeat('a', 64));

        upgrade_to_1_2_45();

        expect($GLOBALS['forward_schema_status'])->not->toContain(DB_STATUS_ERROR)
            ->and((string) $this->db->query('SELECT COUNT(*) FROM user_api_token')->fetchColumn())->toBe('1');
    });
});

test('a token hash is stored once', function (): void {
    isolated(function (): void {
        upgrade_to_1_2_45();
        insertToken(str_repeat('a', 64));

        expect($this->db->exec("INSERT INTO user_api_token (user_id, name, token_hash, credential_generation, created, expires) VALUES (8, 'copy', '" . str_repeat('a', 64) . "', '" . str_repeat('b', 64) . "', 1, 2)"))->toBeFalse();
    });
});

test('an existing table of another shape stops the step without touching it', function (): void {
    isolated(function (): void {
        expect($this->db->exec('CREATE TABLE user_api_token (id int unsigned NOT NULL PRIMARY KEY, token varchar(64)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'))->not->toBeFalse()
            ->and($this->db->exec("INSERT INTO user_api_token VALUES (9, 'plain')"))->not->toBeFalse();

        expect(fn() => upgrade_to_1_2_45())->toThrow(RuntimeException::class, 'user_api_token is missing or differs');
        expect(array_map(static fn(array $row): array => array_map('strval', $row), $this->db->query('SELECT * FROM user_api_token')->fetchAll(PDO::FETCH_NUM)))->toBe([['9', 'plain']]);
    });
});

test('a table without the unique token hash stops the step', function (): void {
    isolated(function (): void {
        upgrade_to_1_2_45();
        expect($this->db->exec('ALTER TABLE user_api_token DROP INDEX token_hash'))->not->toBeFalse();

        expect(fn() => upgrade_to_1_2_45())->toThrow(RuntimeException::class, 'user_api_token is missing or differs');
    });
});

test('a failed create stops the step and a retry succeeds', function (): void {
    isolated(function (): void {
        $this->db->failCreate = true;
        expect(fn() => upgrade_to_1_2_45())->toThrow(RuntimeException::class, 'user_api_token is missing');
        expect($GLOBALS['forward_schema_status'])->toContain(DB_STATUS_ERROR);

        $this->db->failCreate = false;
        $GLOBALS['forward_schema_status'] = [];
        upgrade_to_1_2_45();
        expect($GLOBALS['forward_schema_status'])->not->toContain(DB_STATUS_ERROR)
            ->and(definition())->toContain('user_api_token');
    });
});

function insertToken(string $hash): void
{
    expect(test()->db->exec("INSERT INTO user_api_token (user_id, name, token_hash, credential_generation, created, expires) VALUES (7, 'backup', '" . $hash . "', '" . str_repeat('b', 64) . "', 1, 2)"))->toBe(1);
}

function definition(): string
{
    $statement = test()->db->query('SHOW CREATE TABLE user_api_token');
    expect($statement)->not->toBeFalse('user_api_token was not created');

    return (string) preg_replace('/ AUTO_INCREMENT=\d+/', '', (string) $statement->fetch(PDO::FETCH_NUM)[1]);
}

function live(): LiveTable
{
    $db = test()->db;
    $status = $db->query("SHOW TABLE STATUS LIKE 'user_api_token'")->fetch(PDO::FETCH_ASSOC);
    $pick = static fn(array $row, array $fields): array => array_map(static fn(string $f): ?string => $row[$f] === null ? null : (string) $row[$f], array_combine($fields, $fields));

    return new LiveTable(
        'user_api_token',
        new TableStatus($status['Engine'], $status['Collation'], $status['Row_format'], (int) $status['Rows']),
        array_map(static fn(array $row): array => $pick($row, ['Field', 'Type', 'Collation', 'Null', 'Key', 'Default', 'Extra']), $db->query('SHOW FULL COLUMNS FROM user_api_token')->fetchAll(PDO::FETCH_ASSOC)),
        array_map(static fn(array $row): array => $pick($row, ['Table', 'Non_unique', 'Key_name', 'Seq_in_index', 'Column_name', 'Collation', 'Cardinality', 'Sub_part', 'Packed', 'Null', 'Index_type', 'Comment']), $db->query('SHOW INDEXES FROM user_api_token')->fetchAll(PDO::FETCH_ASSOC)),
    );
}
